<?php

namespace Tests\Feature\Cotizaciones;

use App\Enums\RolPrioridad;
use App\Models\Cotizacion;
use App\Models\SedeCotizacion;
use App\Models\User;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Volt\Volt;
use Tests\TestCase;

class SedesCotizacionTest extends TestCase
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

    public function test_las_cinco_sedes_iniciales_vienen_de_la_migracion(): void
    {
        $this->assertSame(['CTG', 'BAQ', 'SMR', 'MTR', 'RCH'], array_keys(SedeCotizacion::opciones()));
    }

    public function test_agregar_una_ciudad_la_guarda_y_queda_disponible_para_la_siguiente_cotizacion(): void
    {
        $cotizacion = Cotizacion::factory()->create(['numero' => 'BAQ-0001', 'sede' => 'BAQ']);

        Volt::test('cotizaciones.gestionar', ['cotizacion' => $cotizacion])
            ->set('nuevaSedeNombre', 'Valledupar')
            ->set('nuevaSedeCodigo', 'val')
            ->call('agregarSede')
            ->assertHasNoErrors()
            ->assertSet('sede', 'VAL')
            ->call('guardarCabecera')
            ->assertHasNoErrors();

        $this->assertSame('VAL-0001', $cotizacion->fresh()->numero);

        $otra = Cotizacion::factory()->create(['numero' => 'BAQ-0002', 'sede' => 'BAQ']);
        Volt::test('cotizaciones.gestionar', ['cotizacion' => $otra])
            ->assertSee('Valledupar (VAL)');
    }

    public function test_no_permite_sigla_repetida_ni_invalida(): void
    {
        $cotizacion = Cotizacion::factory()->create(['numero' => 'BAQ-0001', 'sede' => 'BAQ']);

        Volt::test('cotizaciones.gestionar', ['cotizacion' => $cotizacion])
            ->set('nuevaSedeNombre', 'Otra Barranquilla')
            ->set('nuevaSedeCodigo', 'BAQ')
            ->call('agregarSede')
            ->assertHasErrors(['nuevaSedeCodigo' => 'unique'])
            ->set('nuevaSedeCodigo', 'V4L')
            ->call('agregarSede')
            ->assertHasErrors(['nuevaSedeCodigo' => 'regex']);

        $this->assertSame(5, SedeCotizacion::count());
    }

    public function test_no_se_valida_una_sede_inexistente(): void
    {
        $cotizacion = Cotizacion::factory()->create(['numero' => 'BAQ-0001', 'sede' => 'BAQ']);

        Volt::test('cotizaciones.gestionar', ['cotizacion' => $cotizacion])
            ->set('sede', 'XYZ')
            ->call('guardarCabecera')
            ->assertHasErrors(['sede']);
    }
}
