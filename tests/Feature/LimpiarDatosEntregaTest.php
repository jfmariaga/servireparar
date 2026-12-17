<?php

namespace Tests\Feature;

use App\Models\Cliente;
use App\Models\Inventario;
use App\Models\User;
use App\Services\Inventario\MovimientoService;
use Database\Seeders\CategoriasInventarioSeeder;
use Database\Seeders\RolesSeeder;
use Database\Seeders\UnidadesMedidaSeeder;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * DatabaseMigrations (no RefreshDatabase): el comando usa TRUNCATE, que en MySQL
 * hace commit implícito y rompería la transacción de RefreshDatabase.
 */
class LimpiarDatosEntregaTest extends TestCase
{
    use DatabaseMigrations;

    public function test_deja_solo_inventario_catalogos_y_el_administrador(): void
    {
        $this->seed(RolesSeeder::class);
        $this->seed(CategoriasInventarioSeeder::class);
        $this->seed(UnidadesMedidaSeeder::class);

        $admin = User::factory()->create(['nickuser' => 'admin']);
        $admin->assignRole('Administrador');
        $tecnico = User::factory()->create(['nickuser' => 'tec']);
        $tecnico->assignRole('Técnico');
        $cliente = Cliente::factory()->create();

        $servicio = app(MovimientoService::class);
        $item = Inventario::factory()->create(['tipo' => 'consumible', 'stock_actual' => 0, 'costo_unitario' => 1000]);
        $servicio->entrada($item, 5, $tecnico, costoUnitario: 1000, origen: 'inventario_inicial');
        $servicio->entrada($item->fresh(), 3, $tecnico, costoUnitario: 1200, origen: 'inventario_inicial');
        $servicio->salida($item->fresh(), 6, $tecnico, 'despacho', $cliente);
        $servicio->salida($item->fresh(), 1, $tecnico, 'manual');

        $herramienta = Inventario::factory()->create(['tipo' => 'herramienta', 'estado_herramienta' => 'disponible']);
        $servicio->salida($herramienta, 1, $tecnico, 'prestamo');

        $this->artisan('entrega:limpiar-datos', ['--force' => true])->assertSuccessful();

        $this->assertSame([$admin->id], User::pluck('id')->all());
        $this->assertSame(0, DB::table('clientes')->count());
        $this->assertSame(1, DB::table('model_has_roles')->count());

        // Se revierte la salida del despacho (6) y se conserva la manual (1).
        $item->refresh();
        $this->assertEquals(7, (float) $item->stock_actual);
        $lotes = DB::table('movimientos_inventario')->where('inventario_id', $item->id)->where('tipo_mov', 'entrada')->orderBy('id')->pluck('cantidad_disponible')->map(fn ($v) => (float) $v)->all();
        // Lo revertido vuelve primero a los lotes más antiguos: los lotes cuadran con el stock.
        $this->assertEquals([5, 2], $lotes);
        $this->assertSame(0, DB::table('movimientos_inventario')->whereIn('origen', ['despacho', 'prestamo'])->count());
        $this->assertSame(0, DB::table('movimientos_inventario')->where('usuario_id', '!=', $admin->id)->count());

        $this->assertSame('disponible', $herramienta->fresh()->estado_herramienta);
    }
}
