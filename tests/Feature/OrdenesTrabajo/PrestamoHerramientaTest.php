<?php

namespace Tests\Feature\OrdenesTrabajo;

use App\Enums\RolPrioridad;
use App\Models\Inventario;
use App\Models\PrestamoHerramienta;
use App\Models\Tecnico;
use App\Models\User;
use App\Services\OrdenTrabajo\EstadoOtService;
use App\Services\OrdenTrabajo\PrestamoHerramientaService;
use App\Services\OrdenTrabajo\SalidaEquipoService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Volt\Volt;
use Tests\TestCase;

/**
 * Phase 12 · Fase 12.5 — herramientas como préstamo por técnico (D15-D16 / H29):
 * el técnico solicita, el Almacenista entrega/rechaza y registra la devolución;
 * el préstamo no bloquea el ciclo de la OT; el Jefe de Taller no interviene.
 */
class PrestamoHerramientaTest extends TestCase
{
    use OtScenario, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedOtCatalogos();
    }

    private function almacenista(): User
    {
        return $this->usuarioConRol(RolPrioridad::Almacenista->value);
    }

    private function herramienta(string $estado = 'disponible'): Inventario
    {
        return Inventario::factory()->herramienta()->create(['estado_herramienta' => $estado, 'nombre' => 'Torquímetro']);
    }

    public function test_el_tecnico_solicita_y_el_almacenista_entrega(): void
    {
        $tec = Tecnico::factory()->conSueldo()->create();
        $tool = $this->herramienta();

        $prestamo = app(PrestamoHerramientaService::class)->solicitar($tec, $tool);
        $this->assertSame('solicitada', $prestamo->estado);

        app(PrestamoHerramientaService::class)->entregar($prestamo->fresh(), $this->almacenista());

        $prestamo->refresh();
        $this->assertSame('entregada', $prestamo->estado);
        $this->assertSame('en_uso', $tool->fresh()->estado_herramienta);
        $this->assertDatabaseHas('movimientos_inventario', ['inventario_id' => $tool->id, 'tipo_mov' => 'salida', 'origen' => 'prestamo']);
    }

    public function test_el_almacenista_presta_directamente_sin_solicitud_previa(): void
    {
        $tecUser = User::factory()->create();
        $tec = Tecnico::factory()->conSueldo()->create(['usuario_id' => $tecUser->id]);
        $tool = $this->herramienta();
        $almacenista = $this->almacenista();

        $prestamo = app(PrestamoHerramientaService::class)->prestar($tec, $tool, $almacenista);

        $this->assertSame('entregada', $prestamo->estado);
        $this->assertSame($almacenista->id, $prestamo->entregada_por);
        $this->assertSame('en_uso', $tool->fresh()->estado_herramienta);
        $this->assertDatabaseHas('movimientos_inventario', ['inventario_id' => $tool->id, 'tipo_mov' => 'salida', 'origen' => 'prestamo']);
        $this->assertTrue($tecUser->fresh()->notifications()->where('data->titulo', 'Herramienta entregada')->exists());

        // Trazabilidad completa: quien entrega (al prestar) y quien recibe (al devolver) quedan registrados.
        app(PrestamoHerramientaService::class)->registrarDevolucion($prestamo->fresh(), $almacenista, 'disponible');
        $prestamo->refresh();
        $this->assertSame('devuelta', $prestamo->estado);
        $this->assertSame($almacenista->id, $prestamo->recibida_por);
    }

    public function test_no_se_presta_una_herramienta_no_disponible(): void
    {
        $tec = Tecnico::factory()->conSueldo()->create();

        $this->expectException(ValidationException::class);
        app(PrestamoHerramientaService::class)->prestar($tec, $this->herramienta('en_mantenimiento'), $this->almacenista());
    }

    public function test_no_se_entrega_una_herramienta_no_disponible(): void
    {
        $tec = Tecnico::factory()->conSueldo()->create();
        $tool = $this->herramienta();
        $prestamo = app(PrestamoHerramientaService::class)->solicitar($tec, $tool);
        $tool->update(['estado_herramienta' => 'en_mantenimiento']); // se dañó antes de entregarla

        $this->expectException(ValidationException::class);
        app(PrestamoHerramientaService::class)->entregar($prestamo->fresh(), $this->almacenista());
    }

    public function test_el_almacenista_rechaza_con_motivo(): void
    {
        $tecUser = User::factory()->create();
        $tec = Tecnico::factory()->conSueldo()->create(['usuario_id' => $tecUser->id]);
        $prestamo = app(PrestamoHerramientaService::class)->solicitar($tec, $this->herramienta());

        app(PrestamoHerramientaService::class)->rechazar($prestamo->fresh(), $this->almacenista(), 'En uso por otro técnico');

        $prestamo->refresh();
        $this->assertSame('rechazada', $prestamo->estado);
        $this->assertSame('En uso por otro técnico', $prestamo->motivo_rechazo);
        $this->assertTrue($tecUser->fresh()->notifications()->where('data->titulo', 'Préstamo de herramienta rechazado')->exists());
    }

    public function test_la_devolucion_la_registra_el_almacenista(): void
    {
        $tec = Tecnico::factory()->conSueldo()->create();
        $tool = $this->herramienta();
        $svc = app(PrestamoHerramientaService::class);
        $prestamo = $svc->entregar($svc->solicitar($tec, $tool), $this->almacenista());

        $almacen = $this->almacenista();
        $svc->registrarDevolucion($prestamo->fresh(), $almacen, 'dañada');

        $prestamo->refresh();
        $this->assertSame('devuelta', $prestamo->estado);
        $this->assertSame('dañada', $prestamo->estado_devolucion);
        $this->assertSame($almacen->id, $prestamo->recibida_por);
        $this->assertSame('dañada', $tool->fresh()->estado_herramienta);
        $this->assertDatabaseHas('movimientos_inventario', ['inventario_id' => $tool->id, 'tipo_mov' => 'devolucion']);
    }

    public function test_la_ot_finaliza_y_se_entrega_con_prestamos_sin_devolver(): void
    {
        $ot = $this->crearOt(tareas: 1, datos: ['valor_proyecto' => 500_000]);
        $tecnico = $ot->tareas()->first()->tecnico;
        $svc = app(PrestamoHerramientaService::class);
        $svc->entregar($svc->solicitar($tecnico, $this->herramienta(), $ot->tareas()->first()), $this->almacenista());

        $this->finalizarTodasLasTareas($ot);
        $this->completarChecklist($ot);
        app(EstadoOtService::class)->recalcular($ot->fresh());

        $salida = app(SalidaEquipoService::class);
        $salida->solicitar($ot->fresh(['estado']), $this->jefeDeTaller());
        $salida->aprobar($ot->fresh(['estado']), $this->administrador());
        $salida->confirmarEntrega($ot->fresh(['estado']), $this->jefeDeTaller(), 'Firma');

        $this->assertSame('entregada', $ot->fresh()->estado->slug);
        $this->assertSame('entregada', PrestamoHerramienta::first()->estado, 'El préstamo no se toca al cerrar la OT.');
    }

    public function test_solicitar_avisa_a_bodega(): void
    {
        $almacen = $this->almacenista();
        $tec = Tecnico::factory()->conSueldo()->create();

        app(PrestamoHerramientaService::class)->solicitar($tec, $this->herramienta());

        $this->assertTrue($almacen->fresh()->notifications()->where('data->titulo', 'Préstamo de herramienta por atender')->exists());
    }

    public function test_solo_se_pide_en_prestamo_un_item_de_tipo_herramienta(): void
    {
        $tec = Tecnico::factory()->conSueldo()->create();
        $consumible = Inventario::factory()->create(['tipo' => 'consumible']);

        $this->expectException(ValidationException::class);
        app(PrestamoHerramientaService::class)->solicitar($tec, $consumible);
    }

    private function tecnicoConUsuario(): Tecnico
    {
        $user = $this->usuarioConRol(RolPrioridad::Tecnico->value);

        return Tecnico::factory()->conSueldo()->create(['usuario_id' => $user->id]);
    }

    public function test_el_tecnico_solicita_desde_la_pantalla_y_bodega_es_avisada(): void
    {
        $tec = $this->tecnicoConUsuario();
        $tool = $this->herramienta();
        $almacenista = $this->almacenista();

        Volt::actingAs($tec->usuario)
            ->test('inventario.prestamos-herramienta')
            ->assertSee('Solicitar herramienta')
            ->set('solicitarHerramientaId', $tool->id)
            ->call('solicitar')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('ot_herramientas', ['tecnico_id' => $tec->id, 'inventario_id' => $tool->id, 'estado' => 'solicitada']);
        $this->assertTrue($almacenista->fresh()->notifications()->exists());
    }

    public function test_el_tecnico_no_repite_una_solicitud_pendiente_ni_pide_una_herramienta_danada(): void
    {
        $tec = $this->tecnicoConUsuario();
        $tool = $this->herramienta();
        $svc = app(PrestamoHerramientaService::class);
        $svc->solicitar($tec, $tool);

        try {
            $svc->solicitar($tec, $tool->fresh());
            $this->fail('Debió bloquear la solicitud repetida.');
        } catch (ValidationException) {
        }

        $this->expectException(ValidationException::class);
        $svc->solicitar($tec, $this->herramienta('dañada'));
    }

    public function test_el_tecnico_solo_asocia_el_prestamo_a_una_tarea_suya(): void
    {
        $ot = $this->crearOt();
        $otro = $this->tecnicoConUsuario();

        $this->expectException(ValidationException::class);
        app(PrestamoHerramientaService::class)->solicitar($otro, $this->herramienta(), $ot->tareas()->first());
    }

    public function test_bodega_vuelve_a_disponible_una_herramienta_danada(): void
    {
        $tool = $this->herramienta('dañada');
        $almacenista = $this->almacenista();

        Volt::actingAs($almacenista)
            ->test('inventario.prestamos-herramienta')
            ->assertSee('Herramientas fuera de servicio')
            ->set('cambiandoHerramientaId', $tool->id)
            ->set('nuevoEstadoHerramienta', 'disponible')
            ->set('notaEstadoHerramienta', 'Reparada')
            ->call('cambiarEstadoHerramienta')
            ->assertHasNoErrors();

        $this->assertSame('disponible', $tool->fresh()->estado_herramienta);
        $this->assertDatabaseHas('movimientos_inventario', ['inventario_id' => $tool->id, 'tipo_mov' => 'devolucion', 'usuario_id' => $almacenista->id]);

        // Ya se puede prestar de nuevo.
        $prestamo = app(PrestamoHerramientaService::class)->prestar($this->tecnicoConUsuario(), $tool->fresh(), $almacenista);
        $this->assertSame('entregada', $prestamo->estado);
    }

    public function test_no_se_cambia_por_aqui_una_herramienta_en_uso_o_disponible(): void
    {
        $this->expectException(ValidationException::class);
        app(PrestamoHerramientaService::class)->cambiarEstadoHerramienta($this->herramienta('en_uso'), $this->almacenista(), 'disponible');
    }

    public function test_el_tecnico_no_puede_cambiar_el_estado_de_una_herramienta(): void
    {
        $tool = $this->herramienta('en_mantenimiento');

        Volt::actingAs($this->tecnicoConUsuario()->usuario)
            ->test('inventario.prestamos-herramienta')
            ->assertDontSee('Herramientas fuera de servicio')
            ->set('cambiandoHerramientaId', $tool->id)
            ->call('cambiarEstadoHerramienta')
            ->assertForbidden();

        $this->assertSame('en_mantenimiento', $tool->fresh()->estado_herramienta);
    }
}
