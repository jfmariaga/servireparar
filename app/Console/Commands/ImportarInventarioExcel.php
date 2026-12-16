<?php

namespace App\Console\Commands;

use App\Models\CategoriaInventario;
use App\Models\Inventario;
use App\Models\UnidadMedida;
use App\Models\User;
use App\Services\Inventario\CodigoInternoService;
use App\Services\Inventario\MovimientoService;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Reader\Csv as CsvReader;
use RuntimeException;

/**
 * Carga el inventario REAL del taller desde el archivo de revisión
 * (`docs/INVENTARIO-REVISION.xlsx`, hoja INVENTARIO): una fila por ítem, ya
 * consolidada y revisada por el almacenista a partir del Excel original
 * "INVENTARIO SERVIREPARAR" (que tenía ítems repetidos entre hojas).
 *
 * - Valida TODO el archivo antes de escribir; si hay un solo error no carga nada.
 * - Cada ítem se crea con stock 0 y su saldo entra como lote vía
 *   `MovimientoService::entrada()` con origen `inventario_inicial` — así el
 *   costeo FIFO y el valor del inventario parten del costo informado.
 * - Todo corre en una transacción: `--simular` la revierte al final.
 * - Sin `--fresco` es idempotente: un ítem con el mismo nombre y categoría ya
 *   existente se omite.
 * - Tolerante con lo que se puede corregir luego desde la aplicación (se
 *   listan como avisos): UNIDAD vacía → «Unidad»; STOCK vacío → 0; filas sin
 *   NOMBRE se ignoran; filas repetidas (misma categoría + nombre) se unen en un
 *   solo ítem sumando el stock.
 * - Acepta .xlsx (hoja INVENTARIO) o .csv, y números en formato colombiano
 *   ("1.234,5") o estadounidense ("$1,400,000", "1,000.").
 */
class ImportarInventarioExcel extends Command
{
    protected $signature = 'inventario:importar-excel
        {ruta? : Archivo de revisión .xlsx o .csv (por defecto docs/INVENTARIO-REVISION.xlsx)}
        {--fresco : Borra TODO el inventario actual (ítems, movimientos y sus referencias en OT, préstamos, despachos y auditorías) antes de cargar}
        {--simular : Valida y muestra el resumen sin guardar nada}
        {--usuario= : NickUser o id de quien registra la carga (por defecto, el primer Administrador)}
        {--force : No pedir confirmación al usar --fresco}';

    protected $description = 'Carga el inventario real del taller desde el archivo de revisión consolidado';

    private const HOJA = 'INVENTARIO';

    /** Encabezado normalizado → clave interna. */
    private const COLUMNAS = [
        'IMPORTAR' => 'importar',
        'CATEGORIA' => 'categoria',
        'TIPO' => 'tipo',
        'NOMBRE' => 'nombre',
        'MARCA' => 'marca',
        'REFERENCIA / OBSERVACION' => 'referencia',
        'UBICACION' => 'ubicacion',
        'UNIDAD' => 'unidad',
        'STOCK ACTUAL' => 'stock',
        'STOCK MINIMO' => 'minimo',
        'COSTO UNITARIO' => 'costo',
        'ORIGEN (HOJA:FILA)' => 'origen',
    ];

    private const OBLIGATORIAS = ['categoria', 'tipo', 'nombre', 'unidad', 'stock'];

    private const UNIDAD_POR_DEFECTO = 'Unidad';

    /** @var list<string> Ajustes automáticos que conviene revisar luego en la aplicación. */
    private array $avisos = [];

    private int $sinUnidad = 0;

    public function handle(CodigoInternoService $codigos, MovimientoService $movimientos): int
    {
        $ruta = $this->argument('ruta') ?? base_path('docs/INVENTARIO-REVISION.xlsx');

        if (! is_file($ruta)) {
            $this->error("No se encontró el archivo: {$ruta}");

            return self::FAILURE;
        }

        $usuario = $this->resolverUsuario();
        if (! $usuario) {
            return self::FAILURE;
        }

        try {
            [$filas, $omitidasNo] = $this->leerFilas($ruta);
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $errores = $this->validar($filas);
        if ($errores === []) {
            $filas = $this->unirRepetidos($filas);
        }
        if ($errores !== []) {
            $this->error('El archivo tiene errores; no se cargó nada. Corríjalos y vuelva a ejecutar:');
            foreach ($errores as $error) {
                $this->line("  • {$error}");
            }

            return self::FAILURE;
        }

        if ($this->option('fresco') && ! $this->option('simular') && ! $this->option('force')) {
            $this->warn('--fresco borrará TODO el inventario actual: '.Inventario::count().' ítems y '
                .DB::table('movimientos_inventario')->count().' movimientos, más sus referencias en OT, préstamos, despachos y auditorías.');
            if (! $this->confirm('¿Continuar?')) {
                $this->info('Cancelado.');

                return self::FAILURE;
            }
        }

        $resumen = ['creados' => 0, 'existentes' => 0, 'con_stock' => 0, 'valor' => 0.0];
        $porCategoria = [];

        DB::beginTransaction();

        try {
            if ($this->option('fresco')) {
                $this->borrarInventarioActual();
            }

            foreach ($filas as $fila) {
                $nombre = $fila['nombre_completo'];

                if (Inventario::where('categoria_id', $fila['categoria']->id)->where('nombre', $nombre)->exists()) {
                    $resumen['existentes']++;

                    continue;
                }

                $codigo = $codigos->generar($fila['categoria']);

                $item = Inventario::create([
                    'codigo' => $codigo,
                    'nombre' => $nombre,
                    'tipo' => $fila['tipo'],
                    'categoria_id' => $fila['categoria']->id,
                    'ubicacion' => $fila['ubicacion'],
                    'codigo_barras' => $codigo,
                    'unidad_medida_id' => $fila['unidad']->id,
                    'stock_actual' => 0,
                    'stock_minimo' => $fila['minimo'],
                    'costo_unitario' => $fila['costo'],
                    'estado_herramienta' => $fila['tipo'] === 'herramienta' ? 'disponible' : null,
                    'activo' => true,
                ]);

                if ($fila['stock'] > 0) {
                    $movimientos->entrada(
                        $item,
                        $fila['stock'],
                        $usuario,
                        costoUnitario: $fila['costo'],
                        motivo: 'Inventario inicial (carga desde Excel)',
                        referencia: 'INVENTARIO-INICIAL',
                        origen: 'inventario_inicial',
                    );
                    $resumen['con_stock']++;
                    $resumen['valor'] += $fila['stock'] * ($fila['costo'] ?? 0);
                }

                $resumen['creados']++;
                $porCategoria[$fila['categoria']->nombre] = ($porCategoria[$fila['categoria']->nombre] ?? 0) + 1;
            }

            if ($this->option('simular')) {
                DB::rollBack();
            } else {
                DB::commit();
            }
        } catch (\Throwable $e) {
            DB::rollBack();
            $this->error('Error al cargar; no se guardó nada: '.$e->getMessage());

            return self::FAILURE;
        }

        $this->mostrarResumen($resumen, $porCategoria, $omitidasNo);
        $this->mostrarAvisos();

        return self::SUCCESS;
    }

    private function resolverUsuario(): ?User
    {
        $opcion = $this->option('usuario');

        $usuario = $opcion
            ? User::where('nickuser', $opcion)->orWhere('id', $opcion)->first()
            : User::role('Administrador')->orderBy('id')->first();

        if (! $usuario) {
            $this->error($opcion ? "No existe el usuario «{$opcion}»." : 'No hay ningún Administrador para registrar la carga; use --usuario=.');
        }

        return $usuario;
    }

    /**
     * @return array{0: list<array<string, mixed>>, 1: int}
     */
    private function leerFilas(string $ruta): array
    {
        if (Str::lower(pathinfo($ruta, PATHINFO_EXTENSION)) === 'csv') {
            $lector = new CsvReader();
            $lector->setInputEncoding('UTF-8');
            $hoja = $lector->load($ruta)->getActiveSheet();
        } else {
            $libro = IOFactory::load($ruta);

            if (! $libro->sheetNameExists(self::HOJA)) {
                throw new RuntimeException('El archivo no tiene la hoja «'.self::HOJA.'». ¿Es el archivo de revisión?');
            }

            $hoja = $libro->getSheetByName(self::HOJA);
        }

        $datos = $hoja->toArray(null, true, false, false);

        $mapa = [];
        foreach ($datos[0] ?? [] as $i => $titulo) {
            $clave = self::COLUMNAS[$this->normalizar((string) $titulo)] ?? null;
            if ($clave) {
                $mapa[$clave] = $i;
            }
        }

        $faltantes = array_diff(self::OBLIGATORIAS, array_keys($mapa));
        if ($faltantes !== []) {
            throw new RuntimeException('Faltan columnas en la hoja '.self::HOJA.': '.implode(', ', $faltantes).'.');
        }

        $categorias = CategoriaInventario::all()->keyBy(fn ($c) => $this->normalizar($c->nombre));
        $unidades = UnidadMedida::all();

        $filas = [];
        $omitidasNo = 0;

        foreach (array_slice($datos, 1, preserve_keys: true) as $i => $valores) {
            $celda = fn (string $k) => isset($mapa[$k]) ? trim((string) ($valores[$mapa[$k]] ?? '')) : '';

            if ($celda('nombre') === '' && $celda('categoria') === '' && $celda('stock') === '') {
                continue;
            }
            if ($this->normalizar($celda('importar')) === 'NO') {
                $omitidasNo++;

                continue;
            }

            $numFila = $i + 1;
            $nombre = $celda('nombre');
            $origen = $celda('origen') !== '' ? " ({$celda('origen')})" : '';

            if ($nombre === '') {
                $this->avisos[] = "Fila {$numFila}{$origen}: sin NOMBRE, se ignoró.";

                continue;
            }

            $unidadOriginal = $celda('unidad');
            if ($unidadOriginal === '') {
                $unidadOriginal = self::UNIDAD_POR_DEFECTO;
                $this->sinUnidad++;
            }

            $stockTexto = $celda('stock');
            if ($stockTexto === '') {
                $stockTexto = '0';
                $this->avisos[] = "Fila {$numFila}{$origen} «{$nombre}»: sin STOCK ACTUAL, se cargó en 0.";
            }

            $marca = $celda('marca');
            $referencia = $celda('referencia');
            $completo = $nombre.($marca !== '' ? " ({$marca})" : '').($referencia !== '' ? " - {$referencia}" : '');
            $unidadTexto = $this->normalizar($unidadOriginal);

            $filas[] = [
                'fila' => $numFila,
                'origen' => $origen,
                'nombre' => $nombre,
                'nombre_completo' => $completo,
                'categoria_texto' => $celda('categoria'),
                'categoria' => $categorias->get($this->normalizar($celda('categoria'))),
                'tipo' => Str::lower($celda('tipo')),
                'ubicacion' => $celda('ubicacion') !== '' ? $celda('ubicacion') : null,
                'unidad_texto' => $unidadOriginal,
                'unidad' => $unidades->first(fn ($u) => $this->normalizar($u->nombre) === $unidadTexto
                    || $this->normalizar((string) $u->abreviatura) === $unidadTexto),
                'stock_texto' => $stockTexto,
                'stock' => $this->numero($stockTexto),
                'minimo_texto' => $celda('minimo'),
                'minimo' => $celda('minimo') === '' ? 0.0 : $this->numero($celda('minimo')),
                'costo_texto' => $celda('costo'),
                'costo' => $celda('costo') === '' ? null : $this->numero($celda('costo')),
            ];
        }

        return [$filas, $omitidasNo];
    }

    /**
     * @param  list<array<string, mixed>>  $filas
     * @return list<string>
     */
    private function validar(array $filas): array
    {
        $errores = [];

        foreach ($filas as $f) {
            $n = "Fila {$f['fila']}";

            if ($f['nombre'] === '') {
                $errores[] = "{$n}: falta el NOMBRE.";
            }
            if (Str::length($f['nombre_completo']) > 150) {
                $errores[] = "{$n}: NOMBRE + MARCA + REFERENCIA suman ".Str::length($f['nombre_completo']).' caracteres (máx. 150). Acórtelo o divida la fila.';
            }
            if (! $f['categoria']) {
                $errores[] = "{$n}: la categoría «{$f['categoria_texto']}» no existe. Válidas: ".CategoriaInventario::orderBy('nombre')->pluck('nombre')->implode(', ').'.';
            }
            if (! in_array($f['tipo'], ['consumible', 'herramienta'], true)) {
                $errores[] = "{$n}: TIPO debe ser «consumible» o «herramienta».";
            }
            if (! $f['unidad']) {
                $errores[] = "{$n}: la unidad «{$f['unidad_texto']}» no existe en el sistema.";
            }
            if ($f['stock'] === null || $f['stock'] < 0) {
                $errores[] = "{$n}: STOCK ACTUAL inválido («{$f['stock_texto']}»).";
            }
            if ($f['minimo'] === null || $f['minimo'] < 0) {
                $errores[] = "{$n}: STOCK MINIMO inválido («{$f['minimo_texto']}»).";
            }
            if ($f['costo_texto'] !== '' && ($f['costo'] === null || $f['costo'] < 0)) {
                $errores[] = "{$n}: COSTO UNITARIO inválido («{$f['costo_texto']}»).";
            }
            if ($f['ubicacion'] !== null && Str::length($f['ubicacion']) > 100) {
                $errores[] = "{$n}: UBICACION supera 100 caracteres.";
            }
        }

        return $errores;
    }

    /**
     * Une las filas con la misma categoría y nombre completo en una sola: suma
     * el stock, toma el mayor stock mínimo y el primer costo informado.
     *
     * @param  list<array<string, mixed>>  $filas
     * @return list<array<string, mixed>>
     */
    private function unirRepetidos(array $filas): array
    {
        $unidas = [];

        foreach ($filas as $f) {
            $clave = Str::lower($f['categoria']->id.'|'.$f['nombre_completo']);

            if (! isset($unidas[$clave])) {
                $unidas[$clave] = $f;

                continue;
            }

            $base = &$unidas[$clave];
            $this->avisos[] = "Fila {$f['fila']}{$f['origen']}: «{$f['nombre_completo']}» repetido (también en la fila {$base['fila']}); "
                ."se unió en un solo ítem sumando el stock ({$base['stock']} + {$f['stock']}).";
            $base['stock'] += $f['stock'];
            $base['minimo'] = max($base['minimo'], $f['minimo']);
            $base['costo'] ??= $f['costo'];
            $base['ubicacion'] ??= $f['ubicacion'];
            unset($base);
        }

        return array_values($unidas);
    }

    /**
     * Elimina el inventario actual y todo lo que lo referencia: solicitudes de
     * insumo y líneas de insumo de OT, préstamos de herramientas y auditorías se
     * borran; en cotizaciones y despachos solo se suelta el vínculo (la línea
     * conserva su nombre/cantidad como histórico).
     */
    private function borrarInventarioActual(): void
    {
        DB::table('solicitudes_insumo_ot')->delete();
        DB::table('detalle_ot_insumos')->delete();
        DB::table('ot_herramientas')->delete();
        DB::table('ajustes_auditoria')->delete();
        DB::table('auditorias_inventario')->delete();
        DB::table('detalle_cotizacion')->whereNotNull('inventario_id')->update(['inventario_id' => null]);
        DB::table('detalle_solicitud_despacho')
            ->where(fn ($q) => $q->whereNotNull('inventario_id')->orWhereNotNull('movimiento_id'))
            ->update(['inventario_id' => null, 'movimiento_id' => null]);
        DB::table('movimientos_inventario')->delete();
        DB::table('inventario')->delete();
    }

    /**
     * @param  array<string, int|float>  $resumen
     * @param  array<string, int>  $porCategoria
     */
    private function mostrarResumen(array $resumen, array $porCategoria, int $omitidasNo): void
    {
        $this->newLine();
        if ($this->option('simular')) {
            $this->warn('SIMULACIÓN: no se guardó nada.');
        }
        if ($this->option('fresco')) {
            $this->info('Inventario anterior '.($this->option('simular') ? 'se borraría' : 'borrado').' (--fresco).');
        }

        ksort($porCategoria);
        $this->table(['Categoría', 'Ítems creados'], collect($porCategoria)->map(fn ($n, $c) => [$c, $n])->values()->all());

        $this->info("Ítems creados: {$resumen['creados']} ({$resumen['con_stock']} con existencias).");
        $this->info('Valor del inventario cargado: $ '.number_format($resumen['valor'], 0, ',', '.'));
        if ($resumen['existentes'] > 0) {
            $this->info("Omitidos por existir ya (mismo nombre y categoría): {$resumen['existentes']}");
        }
        if ($omitidasNo > 0) {
            $this->info("Filas marcadas IMPORTAR = NO: {$omitidasNo}");
        }
    }

    private function mostrarAvisos(): void
    {
        if ($this->sinUnidad > 0) {
            array_unshift($this->avisos, "{$this->sinUnidad} filas sin UNIDAD: se usó «".self::UNIDAD_POR_DEFECTO.'».');
        }
        if ($this->avisos === []) {
            return;
        }

        $this->newLine();
        $this->warn(count($this->avisos).' ajustes automáticos (revíselos y corríjalos desde la aplicación si hace falta):');
        foreach ($this->avisos as $aviso) {
            $this->line("  • {$aviso}");
        }
    }

    private function normalizar(string $texto): string
    {
        return Str::upper(trim(Str::ascii($texto)));
    }

    /**
     * Acepta números de Excel o texto en formato colombiano ("1.234,5",
     * "$ 1.400.000") o estadounidense ("$1,400,000", "1,000.", "25,000").
     * Con ambos separadores, el último es el decimal; con solo comas, grupos
     * exactos de 3 dígitos son miles ("25,000") y si no es decimal ("4,50").
     */
    private function numero(string $valor): ?float
    {
        $v = str_replace(['$', ' ', "\u{00A0}"], '', $valor);
        if ($v === '') {
            return null;
        }

        $coma = strrpos($v, ',');
        $punto = strrpos($v, '.');

        if ($coma !== false && $punto !== false) {
            $v = $coma > $punto
                ? str_replace(['.', ','], ['', '.'], $v)
                : str_replace(',', '', $v);
        } elseif ($coma !== false) {
            $v = preg_match('/^-?\d{1,3}(,\d{3})+$/', $v) ? str_replace(',', '', $v) : str_replace(',', '.', $v);
        } elseif (preg_match('/^-?\d{1,3}(\.\d{3}){2,}$/', $v)) {
            $v = str_replace('.', '', $v);
        }

        return is_numeric($v) ? (float) $v : null;
    }
}
