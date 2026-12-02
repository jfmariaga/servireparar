<?php

namespace Tests\Feature\Cotizaciones;

use App\Enums\RolPrioridad;
use App\Models\Cotizacion;
use App\Models\Inventario;
use App\Models\User;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Volt\Volt;
use Tests\TestCase;

class ItemsFormularioTablaTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesSeeder::class);
        $admin = User::factory()->create(['estado' => 'activo']);
        $admin->assignRole(RolPrioridad::Administrador->value);
        $this->actingAs($admin);
    }

    public function test_agregar_editar_y_eliminar_items_se_guarda_de_inmediato(): void
    {
        $cotizacion = Cotizacion::factory()->create(['numero' => 'BAQ-0001', 'sede' => 'BAQ']);
        $insumo = Inventario::factory()->create(['costo_unitario' => 500]);

        $comp = Volt::test('cotizaciones.gestionar', ['cotizacion' => $cotizacion])
            ->set('nuevo.nombre', 'Cambio de aceite')
            ->set('nuevo.costo_unitario', 1000)
            ->set('nuevo.cantidad', 2)
            ->call('confirmarItem')
            ->assertHasNoErrors()
            ->set('nuevo.tipo_item', 'insumo')
            ->set('nuevo.inventario_id', $insumo->id)
            ->assertSet('nuevo.costo_unitario', 500.0)
            ->call('confirmarItem')
            ->assertHasNoErrors()
            ->assertCount('items', 2)
            ->assertSet('nuevo.nombre', '');

        $this->assertSame(2, $cotizacion->detalles()->count());

        // Editar la primera línea: se carga en el formulario y se reemplaza.
        $comp->call('editarItem', 0)
            ->assertSet('editando', 0)
            ->assertSet('nuevo.nombre', 'Cambio de aceite')
            ->set('nuevo.cantidad', 5)
            ->call('confirmarItem')
            ->assertSet('editando', null)
            ->assertCount('items', 2);

        $this->assertEquals(5, $cotizacion->detalles()->where('nombre', 'Cambio de aceite')->value('cantidad'));

        $comp->call('eliminarItem', 1)->assertCount('items', 1);
        $this->assertSame(1, $cotizacion->detalles()->count());
        $this->assertEquals(5000, $cotizacion->fresh()->subtotal);
    }

    public function test_exige_elegir_el_servicio_o_insumo(): void
    {
        $cotizacion = Cotizacion::factory()->create(['numero' => 'BAQ-0001', 'sede' => 'BAQ']);

        Volt::test('cotizaciones.gestionar', ['cotizacion' => $cotizacion])
            ->call('confirmarItem')
            ->assertHasErrors(['nuevo.nombre', 'nuevo.costo_unitario'])
            ->set('nuevo.tipo_item', 'insumo')
            ->call('confirmarItem')
            ->assertHasErrors(['nuevo.inventario_id']);

        $this->assertSame(0, $cotizacion->detalles()->count());
    }

    public function test_el_servicio_es_texto_libre_y_se_sugiere_en_la_siguiente_cotizacion(): void
    {
        $cotizacion = Cotizacion::factory()->create(['numero' => 'BAQ-0001', 'sede' => 'BAQ']);

        Volt::test('cotizaciones.gestionar', ['cotizacion' => $cotizacion])
            ->set('nuevo.nombre', '  Rebobinado de motor 5HP ')
            ->set('nuevo.costo_unitario', 250000)
            ->call('confirmarItem')
            ->assertHasNoErrors();

        $detalle = $cotizacion->detalles()->first();
        $this->assertSame('Rebobinado de motor 5HP', $detalle->nombre);
        $this->assertSame('Rebobinado de motor 5HP', $detalle->nombreItem());
        $this->assertNull($detalle->servicio_id);

        $otra = Cotizacion::factory()->create(['numero' => 'BAQ-0002', 'sede' => 'BAQ']);
        Volt::test('cotizaciones.gestionar', ['cotizacion' => $otra])
            ->assertSeeHtml('<option value="Rebobinado de motor 5HP">');
    }
}
