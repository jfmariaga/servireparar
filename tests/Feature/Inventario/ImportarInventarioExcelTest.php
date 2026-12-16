<?php

namespace Tests\Feature\Inventario;

use App\Models\Inventario;
use App\Models\MovimientoInventario;
use App\Models\User;
use Database\Seeders\CategoriasInventarioSeeder;
use Database\Seeders\RolesSeeder;
use Database\Seeders\UnidadesMedidaSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

class ImportarInventarioExcelTest extends TestCase
{
    use RefreshDatabase;

    private const CABECERA = ['IMPORTAR', 'CATEGORIA', 'TIPO', 'NOMBRE', 'MARCA', 'REFERENCIA / OBSERVACION',
        'UBICACION', 'UNIDAD', 'STOCK ACTUAL', 'STOCK MINIMO', 'COSTO UNITARIO', 'ORIGEN (hoja:fila)', 'REVISAR'];

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesSeeder::class);
        $this->seed(CategoriasInventarioSeeder::class);
        $this->seed(UnidadesMedidaSeeder::class);

        User::factory()->create()->assignRole('Administrador');
    }

    /** @param list<list<mixed>> $filas */
    private function archivo(array $filas): string
    {
        $libro = new Spreadsheet();
        $hoja = $libro->getActiveSheet();
        $hoja->setTitle('INVENTARIO');
        $hoja->fromArray([self::CABECERA, ...$filas], null, 'A1', true);

        $ruta = tempnam(sys_get_temp_dir(), 'inv').'.xlsx';
        (new Xlsx($libro))->save($ruta);

        return $ruta;
    }

    public function test_carga_items_con_su_saldo_como_lote_de_inventario_inicial(): void
    {
        $ruta = $this->archivo([
            ['SI', 'Insumos', 'consumible', 'BUJES', '', '', 'MESA NEGRA', 'Unidad', 9, 5, 78000],
            ['SI', 'Químicos y Filtros', 'consumible', 'FILTRO DE ACEITE', 'DONALDSON', 'P550428', 'ESTANTE #2 NIVEL 3', 'Unidad', 4, 1, null],
            ['SI', 'Herramientas', 'herramienta', 'MOTOSIERRA', 'WURTH', '', 'ESTANTE NEGRO', 'Unidad', 1, 1, null],
            ['SI', 'Pinturas', 'consumible', 'POLIURETANO ROJO', 'KOUT', '', 'ESTANTE DE PINTURA NEGRO', 'Galón', 0.75, 0.25, 252280],
            ['SI', 'Insumos', 'consumible', 'CUBREPOLVO VIEJO', '', '', '', 'Unidad', 0, 0, null],
            ['NO', 'Insumos', 'consumible', 'ITEM DESCARTADO', '', '', '', 'Unidad', 3, 0, null],
        ]);

        $this->artisan('inventario:importar-excel', ['ruta' => $ruta])->assertSuccessful();

        $this->assertSame(5, Inventario::count());
        $this->assertFalse(Inventario::where('nombre', 'ITEM DESCARTADO')->exists());

        $bujes = Inventario::where('nombre', 'BUJES')->firstOrFail();
        $this->assertEquals(9, $bujes->stock_actual);
        $this->assertSame('MESA NEGRA', $bujes->ubicacion);
        $this->assertSame(9 * 78000.0, $bujes->valorTotal());

        $lote = MovimientoInventario::where('inventario_id', $bujes->id)->sole();
        $this->assertSame('inventario_inicial', $lote->origen);
        $this->assertEquals(9, $lote->cantidad_disponible);

        $filtro = Inventario::where('nombre', 'FILTRO DE ACEITE (DONALDSON) - P550428')->firstOrFail();
        $this->assertSame('Químicos y Filtros', $filtro->categoria->nombre);

        $motosierra = Inventario::where('nombre', 'MOTOSIERRA (WURTH)')->firstOrFail();
        $this->assertSame('herramienta', $motosierra->tipo);
        $this->assertSame('disponible', $motosierra->estado_herramienta);
        $this->assertStringStartsWith('HER-', $motosierra->codigo);

        $this->assertEquals(0.75, Inventario::where('nombre', 'POLIURETANO ROJO (KOUT)')->value('stock_actual'));

        // Sin saldo: se crea el ítem pero sin lote.
        $this->assertSame(0, Inventario::where('nombre', 'CUBREPOLVO VIEJO')->firstOrFail()->movimientos()->count());

        // Re-ejecutar sin --fresco no duplica.
        $this->artisan('inventario:importar-excel', ['ruta' => $ruta])->assertSuccessful();
        $this->assertSame(5, Inventario::count());
    }

    public function test_si_hay_un_error_no_carga_nada(): void
    {
        $ruta = $this->archivo([
            ['SI', 'Insumos', 'consumible', 'BUJES', '', '', '', 'Unidad', 9, 5, null],
            ['SI', 'Categoria Inventada', 'consumible', 'OTRO', '', '', '', 'Unidad', 1, 0, null],
            ['SI', 'Insumos', 'consumible', 'NEGATIVO', '', '', '', 'Unidad', -1, 0, null],
            ['SI', 'Insumos', 'consumible', 'CAJA RARA', '', '', '', 'Bulto', 1, 0, null],
        ]);

        $this->artisan('inventario:importar-excel', ['ruta' => $ruta])
            ->expectsOutputToContain('Fila 3: la categoría «Categoria Inventada» no existe')
            ->expectsOutputToContain('Fila 4: STOCK ACTUAL inválido')
            ->expectsOutputToContain('Fila 5: la unidad «Bulto» no existe')
            ->assertFailed();

        $this->assertSame(0, Inventario::count());
    }

    public function test_ajusta_lo_corregible_y_avisa_unidad_vacia_stock_vacio_sin_nombre_y_repetidos(): void
    {
        $ruta = $this->archivo([
            ['SI', 'Herramientas', 'herramienta', 'LLAVE 10', '', '', 'ALMACEN', '', 1, 1, null],
            ['SI', 'Insumos', 'consumible', 'BENDIX', '', '', '', 'Unidad', '', 1, null],
            ['SI', 'Insumos', 'consumible', '', '', '', '', '', '', '', null],
            ['SI', 'Llantas', 'consumible', '18x7-8', '', '', 'OFICINA', 'Unidad', 4, 1, 90000],
            ['SI', 'Llantas', 'consumible', '18x7-8', '', '', 'OFICINA', 'Unidad', 3, 2, null],
        ]);

        $this->artisan('inventario:importar-excel', ['ruta' => $ruta])
            ->expectsOutputToContain('1 filas sin UNIDAD')
            ->expectsOutputToContain('«BENDIX»: sin STOCK ACTUAL, se cargó en 0')
            ->expectsOutputToContain('Fila 4: sin NOMBRE, se ignoró')
            ->expectsOutputToContain('«18x7-8» repetido (también en la fila 5)')
            ->assertSuccessful();

        $this->assertSame(3, Inventario::count());
        $this->assertSame('Unidad', Inventario::where('nombre', 'LLAVE 10')->firstOrFail()->unidadMedida->nombre);
        $this->assertEquals(0, Inventario::where('nombre', 'BENDIX')->value('stock_actual'));

        $llanta = Inventario::where('nombre', '18x7-8')->sole();
        $this->assertEquals(7, $llanta->stock_actual);
        $this->assertEquals(2, $llanta->stock_minimo);
        $this->assertSame(7 * 90000.0, $llanta->valorTotal());
    }

    public function test_lee_csv_con_numeros_en_formato_estadounidense_y_colombiano(): void
    {
        $ruta = tempnam(sys_get_temp_dir(), 'inv').'.csv';
        $fh = fopen($ruta, 'w');
        fputcsv($fh, self::CABECERA);
        fputcsv($fh, ['SI', 'Insumos', 'consumible', 'TUERCAS', '', '', '', 'Unidad', '3.', '3.', '$25,000']);
        fputcsv($fh, ['SI', 'Insumos', 'consumible', 'PUNTA DE EJE', '', '', '', 'Unidad', '2', '1', '$1,400,000']);
        fputcsv($fh, ['SI', 'Insumos', 'consumible', 'TERMINALES', '', '', '', 'Unidad', '1,000.', '1', '1,900,000.']);
        fputcsv($fh, ['SI', 'Insumos', 'consumible', 'POLIURETANO', '', '', '', 'Galón', '0,75', '0', '$ 1.252.280']);
        fputcsv($fh, ['SI', 'Insumos', 'consumible', 'ACEITE', '', '', '', 'Galón', '1.5', '0', '45.500,50']);
        fclose($fh);

        $this->artisan('inventario:importar-excel', ['ruta' => $ruta])->assertSuccessful();

        $valor = fn (string $nombre) => Inventario::where('nombre', $nombre)->firstOrFail();
        $this->assertEquals(25000, $valor('TUERCAS')->costo_unitario);
        $this->assertEquals(3, $valor('TUERCAS')->stock_actual);
        $this->assertEquals(1400000, $valor('PUNTA DE EJE')->costo_unitario);
        $this->assertEquals(1000, $valor('TERMINALES')->stock_actual);
        $this->assertEquals(1900000, $valor('TERMINALES')->costo_unitario);
        $this->assertEquals(0.75, $valor('POLIURETANO')->stock_actual);
        $this->assertEquals(1252280, $valor('POLIURETANO')->costo_unitario);
        $this->assertEquals(1.5, $valor('ACEITE')->stock_actual);
        $this->assertEquals(45500.5, $valor('ACEITE')->costo_unitario);
    }

    public function test_simular_no_guarda_y_fresco_reemplaza_el_inventario_anterior(): void
    {
        $demo = Inventario::factory()->create(['nombre' => 'Ítem demo']);
        $ruta = $this->archivo([
            ['SI', 'Insumos', 'consumible', 'BUJES', '', '', '', 'Unidad', 9, 5, null],
        ]);

        $this->artisan('inventario:importar-excel', ['ruta' => $ruta, '--fresco' => true, '--simular' => true])->assertSuccessful();
        $this->assertSame(['Ítem demo'], Inventario::pluck('nombre')->all());

        $this->artisan('inventario:importar-excel', ['ruta' => $ruta, '--fresco' => true, '--force' => true])->assertSuccessful();
        $this->assertSame(['BUJES'], Inventario::pluck('nombre')->all());
        $this->assertNull(Inventario::find($demo->id));
    }
}
