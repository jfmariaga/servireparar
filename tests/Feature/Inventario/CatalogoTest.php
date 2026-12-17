<?php

namespace Tests\Feature\Inventario;

use App\Enums\RolPrioridad;
use App\Models\CategoriaInventario;
use App\Models\Inventario;
use App\Models\MovimientoInventario;
use App\Models\Proveedor;
use App\Services\Inventario\MovimientoService;
use App\Models\User;
use Database\Seeders\CategoriasInventarioSeeder;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Volt\Volt;
use Tests\TestCase;

class CatalogoTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesSeeder::class);
        $this->seed(CategoriasInventarioSeeder::class);
    }

    private function almacenista(): User
    {
        $user = User::factory()->create(['estado' => 'activo']);
        $user->assignRole(RolPrioridad::Almacenista->value);

        return $user;
    }

    public function test_registra_item_con_codigo_autogenerado_y_ubicacion_valida(): void
    {
        $categoria = CategoriaInventario::where('nombre', 'Repuestos')->firstOrFail();

        Volt::actingAs($this->almacenista())
            ->test('inventario.catalogo')
            ->call('nuevo')
            ->set('categoriaId', $categoria->id)
            ->set('nombre', 'Rodamiento 6205')
            ->set('tipo', 'consumible')
            ->set('ubicacion', 'A-01-01')
            ->set('stockMinimo', '5')
            ->call('guardar')
            ->assertHasNoErrors()
            ->assertSet('mostrarForm', false);

        $item = Inventario::where('nombre', 'Rodamiento 6205')->firstOrFail();
        $this->assertSame('REP-00001', $item->codigo);
        $this->assertSame($item->codigo, $item->codigo_barras);
        $this->assertSame('A-01-01', $item->ubicacion);
    }

    public function test_acepta_ubicacion_descriptiva_y_rechaza_la_demasiado_larga(): void
    {
        $categoria = CategoriaInventario::first();

        Volt::actingAs($this->almacenista())
            ->test('inventario.catalogo')
            ->call('nuevo')
            ->set('categoriaId', $categoria->id)
            ->set('nombre', 'Ítem en mesa')
            ->set('ubicacion', 'MESA NEGRA NIVEL #1')
            ->call('guardar')
            ->assertHasNoErrors();

        $this->assertSame('MESA NEGRA NIVEL #1', Inventario::where('nombre', 'Ítem en mesa')->value('ubicacion'));

        Volt::actingAs($this->almacenista())
            ->test('inventario.catalogo')
            ->call('nuevo')
            ->set('categoriaId', $categoria->id)
            ->set('nombre', 'Ítem con ubicación eterna')
            ->set('ubicacion', str_repeat('X', 101))
            ->call('guardar')
            ->assertHasErrors(['ubicacion']);
    }

    public function test_advierte_sin_bloquear_colision_de_ubicacion(): void
    {
        $categoria = CategoriaInventario::first();
        Inventario::factory()->create(['categoria_id' => $categoria->id, 'ubicacion' => 'B-02-02']);

        $component = Volt::actingAs($this->almacenista())
            ->test('inventario.catalogo')
            ->call('nuevo')
            ->set('categoriaId', $categoria->id)
            ->set('nombre', 'Otro ítem')
            ->set('ubicacion', 'B-02-02')
            ->set('ubicacion', 'B-02-02') // dispara wire:blur equivalente
            ->call('verificarUbicacion');

        $component->assertSet('advertenciaUbicacion', 'Ya hay otro ítem registrado en la ubicación B-02-02.');

        // La advertencia no bloquea el guardado.
        $component->call('guardar')->assertHasNoErrors();
    }

    public function test_el_almacenista_pone_el_costo_y_se_aplica_a_los_lotes_sin_costo(): void
    {
        $almacenista = $this->almacenista();
        $item = Inventario::factory()->create(['tipo' => 'consumible', 'stock_actual' => 0, 'costo_unitario' => null]);
        $servicio = new MovimientoService();
        $sinCosto = $servicio->entrada($item, 4, $almacenista, origen: 'inventario_inicial');
        $comprado = $servicio->entrada($item->fresh(), 2, $almacenista, Proveedor::factory()->create(), 9000);

        Volt::actingAs($almacenista)
            ->test('inventario.catalogo')
            ->call('editar', $item->id)
            ->assertSet('costoUnitario', '9000')
            ->set('costoUnitario', '12500')
            ->call('guardar')
            ->assertHasNoErrors();

        $this->assertEquals(12500, (float) $item->fresh()->costo_unitario);
        $this->assertEquals(12500, (float) MovimientoInventario::find($sinCosto->id)->costo_unitario);
        $this->assertEquals(9000, (float) MovimientoInventario::find($comprado->id)->costo_unitario);
        $this->assertEquals(4 * 12500 + 2 * 9000, $item->fresh()->valorTotal());
    }

    public function test_editar_sin_costo_no_borra_el_costo_existente(): void
    {
        $item = Inventario::factory()->create(['costo_unitario' => 5000]);

        Volt::actingAs($this->almacenista())
            ->test('inventario.catalogo')
            ->call('editar', $item->id)
            ->set('costoUnitario', '')
            ->call('guardar')
            ->assertHasNoErrors();

        $this->assertEquals(5000, (float) $item->fresh()->costo_unitario);
    }
}
