<?php

namespace Tests\Feature\Cotizaciones;

use App\Enums\RolPrioridad;
use App\Models\Cliente;
use App\Models\Cotizacion;
use App\Models\User;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Volt\Volt;
use Tests\TestCase;

class DescripcionYDireccionEntregaTest extends TestCase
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

    public function test_guarda_la_descripcion_de_cada_item_y_la_muestra_en_el_pdf(): void
    {
        $cliente = Cliente::factory()->create();
        $cotizacion = Cotizacion::factory()->create(['cliente_id' => $cliente->id, 'numero' => 'BAQ-0001', 'sede' => 'BAQ']);

        Volt::test('cotizaciones.gestionar', ['cotizacion' => $cotizacion])
            ->set('nuevo.nombre', 'Mantenimiento motor')
            ->set('nuevo.costo_unitario', 1000)
            ->set('nuevo.descripcion', 'Incluye cambio de rodamientos')
            ->call('confirmarItem')
            ->assertHasNoErrors()
            ->assertSet('items.0.descripcion', 'Incluye cambio de rodamientos');

        $this->assertSame('Incluye cambio de rodamientos', $cotizacion->detalles()->first()->descripcion);

        $html = view('pdf.cotizacion', ['cotizacion' => $cotizacion->fresh(['cliente', 'detalles.servicio', 'detalles.inventario'])])->render();
        $this->assertStringContainsString('Incluye cambio de rodamientos', $html);
    }

    public function test_guarda_la_direccion_de_entrega_y_la_muestra_en_el_pdf(): void
    {
        $cliente = Cliente::factory()->create(['direccion' => 'Calle 1 # 2-3']);
        $cotizacion = Cotizacion::factory()->create(['cliente_id' => $cliente->id, 'numero' => 'BAQ-0001', 'sede' => 'BAQ']);

        Volt::test('cotizaciones.gestionar', ['cotizacion' => $cotizacion])
            ->set('direccionEntrega', '  Bodega 4, Zona Franca  ')
            ->call('guardarCabecera')
            ->assertHasNoErrors();

        $cotizacion->refresh();
        $this->assertSame('Bodega 4, Zona Franca', $cotizacion->direccion_entrega);

        $html = view('pdf.cotizacion', ['cotizacion' => $cotizacion->load(['cliente', 'detalles'])])->render();
        $this->assertStringContainsString('Dir. entrega:', $html);
        $this->assertStringContainsString('Bodega 4, Zona Franca', $html);
        $this->assertStringContainsString('Calle 1 # 2-3', $html);
    }

    public function test_sin_direccion_de_entrega_el_pdf_no_muestra_la_fila(): void
    {
        $cotizacion = Cotizacion::factory()->create(['numero' => 'BAQ-0001', 'sede' => 'BAQ']);

        $html = view('pdf.cotizacion', ['cotizacion' => $cotizacion->load(['cliente', 'detalles'])])->render();
        $this->assertStringNotContainsString('Dir. entrega:', $html);
    }

    public function test_guarda_ticket_y_observacion_y_salen_en_el_pdf(): void
    {
        $cotizacion = Cotizacion::factory()->create(['numero' => 'BAQ-0001', 'sede' => 'BAQ']);

        Volt::test('cotizaciones.gestionar', ['cotizacion' => $cotizacion])
            ->assertDontSee('Fecha prometida de entrega')
            ->set('ticket', 'TK-998')
            ->set('observacion', 'Se entrega 5 días después de la OC')
            ->call('guardarCabecera')
            ->assertHasNoErrors();

        $cotizacion->refresh();
        $this->assertSame('TK-998', $cotizacion->ticket);
        $this->assertSame('Se entrega 5 días después de la OC', $cotizacion->observacion);

        $html = view('pdf.cotizacion', ['cotizacion' => $cotizacion->load(['cliente', 'detalles'])])->render();
        $this->assertStringContainsString('Ticket: TK-998', $html);
        $this->assertStringContainsString('Se entrega 5 días después de la OC', $html);
    }

    public function test_la_fecha_prometida_aparece_y_se_guarda_con_la_cotizacion_aceptada(): void
    {
        $cotizacion = Cotizacion::factory()->create(['numero' => 'BAQ-0001', 'sede' => 'BAQ', 'estado' => 'aceptada']);

        Volt::test('cotizaciones.gestionar', ['cotizacion' => $cotizacion])
            ->assertSee('Fecha prometida de entrega')
            ->call('guardarFechaPromesa')
            ->assertHasErrors(['fechaPromesaEntrega' => 'required'])
            ->set('fechaPromesaEntrega', '2026-12-18')
            ->call('guardarFechaPromesa')
            ->assertHasNoErrors();

        $this->assertSame('2026-12-18', $cotizacion->fresh()->fecha_promesa_entrega->format('Y-m-d'));
    }
}
