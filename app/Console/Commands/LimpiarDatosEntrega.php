<?php

namespace App\Console\Commands;

use App\Enums\RolPrioridad;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

/**
 * Deja la base lista para la entrega al cliente: conserva el inventario real
 * (ítems, lotes de entrada, auditorías), los catálogos de configuración
 * (roles, permisos, categorías, unidades, estados, prioridades, especialidades,
 * sedes, configuraciones) y un único usuario Administrador. Todo lo demás
 * (OT, cotizaciones, despachos, clientes, técnicos, equipos, notificaciones,
 * usuarios de prueba...) se vacía y los contadores vuelven a 1.
 *
 * Las salidas de inventario hechas por OT, despachos o préstamos de prueba se
 * revierten: el stock vuelve a los lotes (del más antiguo al más nuevo, el
 * mismo orden en que FIFO los consumió).
 *
 * Hacer SIEMPRE un respaldo (mysqldump) antes de correrlo sin --simular.
 */
class LimpiarDatosEntrega extends Command
{
    protected $signature = 'entrega:limpiar-datos
        {--usuario=admin : nickuser del Administrador que se conserva}
        {--simular : Solo muestra lo que se haría, sin tocar nada}
        {--force : No pedir confirmación}';

    protected $description = 'Vacía la BD dejando solo inventario, catálogos de configuración y el usuario Administrador';

    /** Tablas que se conservan completas (o filtradas abajo). */
    private const CONSERVAR = [
        'migrations',
        'users',
        'roles',
        'permissions',
        'role_has_permissions',
        'model_has_roles',
        'model_has_permissions',
        'configuraciones',
        'categorias_inventario',
        'unidades_medida',
        'prioridades',
        'estados_ot',
        'especialidades',
        'sedes_cotizacion',
        'inventario',
        'movimientos_inventario',
        'auditorias_inventario',
        'ajustes_auditoria',
    ];

    /** Movimientos de la operación de prueba que se revierten y borran. */
    private const ORIGENES_OPERACION = ['ot', 'despacho', 'prestamo', 'devolucion'];

    /** Carpetas de storage/app/public con archivos subidos por la operación. */
    private const CARPETAS_ARCHIVOS = ['evidencias-ot', 'remisiones'];

    public function handle(): int
    {
        $simular = (bool) $this->option('simular');

        $admin = User::where('nickuser', $this->option('usuario'))->first();
        if (! $admin || ! $admin->hasRole(RolPrioridad::Administrador->value)) {
            $this->error("No existe un Administrador con nickuser «{$this->option('usuario')}».");

            return self::FAILURE;
        }

        $tablas = collect(Schema::getTableListing())
            ->map(fn ($t) => str_contains($t, '.') ? substr($t, strrpos($t, '.') + 1) : $t)
            ->values();
        $vaciar = $tablas->diff(self::CONSERVAR)->sort()->values();

        $this->mostrarDiagnostico($admin, $vaciar);

        if ($simular) {
            $this->warn('SIMULACIÓN: no se tocó nada.');

            return self::SUCCESS;
        }

        if (! $this->option('force') && ! $this->confirm('¿Seguro? Esto borra todo menos inventario, catálogos y el usuario '.$admin->nickuser.'. ¿Ya hiciste el respaldo?')) {
            $this->info('Cancelado.');

            return self::SUCCESS;
        }

        DB::transaction(function () use ($admin) {
            $this->revertirSalidasDeOperacion();

            // Lo que se conserva y apunta a usuarios/clientes/proveedores que se van.
            DB::table('movimientos_inventario')->update([
                'usuario_id' => $admin->id,
                'cliente_id' => null,
                'proveedor_id' => null,
            ]);
            DB::table('auditorias_inventario')->update(['iniciada_por' => $admin->id]);
            DB::table('ajustes_auditoria')->whereNotNull('aprobado_por')->update(['aprobado_por' => $admin->id]);

            // Sin préstamos, ninguna herramienta puede seguir "en uso".
            DB::table('inventario')->where('estado_herramienta', 'en_uso')->update(['estado_herramienta' => 'disponible']);
        });

        // TRUNCATE hace commit implícito en MySQL: va fuera de la transacción.
        Schema::disableForeignKeyConstraints();
        try {
            foreach ($vaciar as $tabla) {
                DB::table($tabla)->truncate();
            }

            $userType = $admin->getMorphClass();
            DB::table('model_has_roles')->where(fn ($q) => $q->where('model_type', '!=', $userType)->orWhere('model_id', '!=', $admin->id))->delete();
            DB::table('model_has_permissions')->where(fn ($q) => $q->where('model_type', '!=', $userType)->orWhere('model_id', '!=', $admin->id))->delete();
            DB::table('users')->where('id', '!=', $admin->id)->delete();
        } finally {
            Schema::enableForeignKeyConstraints();
        }

        foreach (self::CARPETAS_ARCHIVOS as $carpeta) {
            Storage::disk('public')->deleteDirectory($carpeta);
        }
        Storage::disk('local')->deleteDirectory('livewire-tmp');

        $this->newLine();
        $this->info('Listo. Quedan: '.DB::table('users')->count().' usuario, '
            .DB::table('inventario')->count().' ítems de inventario, '
            .DB::table('movimientos_inventario')->count().' movimientos.');
        $this->info('Valor del inventario: $ '.number_format($this->valorInventario(), 0, ',', '.'));

        return self::SUCCESS;
    }

    /**
     * Devuelve a los lotes de entrada lo que consumieron las salidas de prueba
     * y borra esos movimientos.
     */
    private function revertirSalidasDeOperacion(): void
    {
        $salidas = DB::table('movimientos_inventario as m')
            ->join('inventario as i', 'i.id', '=', 'm.inventario_id')
            ->whereIn('m.origen', self::ORIGENES_OPERACION)
            ->where('m.tipo_mov', 'salida')
            ->where('i.tipo', 'consumible')
            ->groupBy('m.inventario_id')
            ->selectRaw('m.inventario_id, SUM(m.cantidad) as cantidad')
            ->get();

        foreach ($salidas as $salida) {
            $restante = (float) $salida->cantidad;

            DB::table('inventario')->where('id', $salida->inventario_id)->increment('stock_actual', $restante);

            $lotes = DB::table('movimientos_inventario')
                ->where('inventario_id', $salida->inventario_id)
                ->where('tipo_mov', 'entrada')
                ->whereColumn('cantidad_disponible', '<', 'cantidad')
                ->orderBy('fecha')->orderBy('id')
                ->get(['id', 'cantidad', 'cantidad_disponible']);

            foreach ($lotes as $lote) {
                if ($restante <= 0) {
                    break;
                }
                $devolver = min((float) $lote->cantidad - (float) $lote->cantidad_disponible, $restante);
                DB::table('movimientos_inventario')->where('id', $lote->id)->increment('cantidad_disponible', $devolver);
                $restante -= $devolver;
            }
        }

        DB::table('movimientos_inventario')->whereIn('origen', self::ORIGENES_OPERACION)->delete();
    }

    private function mostrarDiagnostico(User $admin, $vaciar): void
    {
        $this->info("Se conserva el usuario: {$admin->name} ({$admin->nickuser}).");
        $this->info('Usuarios que se borran: '.DB::table('users')->where('id', '!=', $admin->id)->count());
        $this->info('Inventario: '.DB::table('inventario')->count().' ítems, valor actual $ '.number_format($this->valorInventario(), 0, ',', '.'));

        $this->newLine();
        $this->line('Movimientos de inventario por origen ('.implode(', ', self::ORIGENES_OPERACION).' se revierten y borran; el resto se conserva):');
        $this->table(
            ['Origen', 'Tipo', 'Movimientos', 'Cantidad'],
            DB::table('movimientos_inventario')
                ->groupBy('origen', 'tipo_mov')->orderBy('origen')
                ->selectRaw('origen, tipo_mov, COUNT(*) as n, SUM(cantidad) as cantidad')
                ->get()
                ->map(fn ($r) => [$r->origen, $r->tipo_mov, $r->n, $r->cantidad])
                ->all()
        );

        $this->line('Tablas que se vacían:');
        $this->table(
            ['Tabla', 'Registros'],
            $vaciar->map(fn ($t) => [$t, DB::table($t)->count()])->all()
        );

        $this->line('Se conservan: '.implode(', ', self::CONSERVAR).'.');
        $this->line('Archivos que se borran: storage/app/public/{'.implode(',', self::CARPETAS_ARCHIVOS).'} y livewire-tmp.');
        $this->newLine();
    }

    private function valorInventario(): float
    {
        return (float) DB::table('inventario')->selectRaw('COALESCE(SUM(stock_actual * COALESCE(costo_unitario, 0)), 0) as v')->value('v');
    }
}
