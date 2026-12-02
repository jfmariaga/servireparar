<?php

namespace Tests\Feature\OrdenesTrabajo;

use App\Enums\RolPrioridad;
use App\Models\Cliente;
use App\Models\DetalleOt;
use App\Models\Inventario;
use App\Models\OrdenTrabajo;
use App\Models\Prioridad;
use App\Models\SolicitudInsumoOt;
use App\Models\Tecnico;
use App\Services\OrdenTrabajo\AtencionInsumoOtService;
use App\Services\OrdenTrabajo\OrdenTrabajoService;
use App\Services\OrdenTrabajo\SolicitudInsumoService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Volt\Volt;
use Tests\TestCase;

/**
 * Una tarea en curso puede pedir insumos adicionales a Bodega según la
 * necesidad del día, sin tocar lo ya entregado.
 */
class InsumosTareaEnCursoTest extends TestCase
{
    use OtScenario, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedOtCatalogos();
    }

    private function itemConStock(float $stock = 20): Inventario
    {
        $item = Inventario::factory()->create(['tipo' => 'consumible', 'stock_actual' => $stock, 'costo_unitario' => 10]);
        $item->movimientos()->create(['tipo_mov' => 'entrada', 'cantidad' => $stock, 'cantidad_disponible' => $stock, 'costo_unitario' => 10, 'fecha' => now(), 'usuario_id' => $this->jefeDeTaller()->id, 'origen' => 'entrada_proveedor']);

        return $item;
    }

    /** OT con una tarea que pidió 2 del ítem, Bodega lo entregó y la tarea ya está en curso. */
    private function tareaEnCursoConInsumoEntregado(Inventario $item): DetalleOt
    {
        $ot = app(OrdenTrabajoService::class)->crear($this->jefeDeTaller(), [
            'cliente_id' => Cliente::factory()->create()->id,
            'prioridad_id' => Prioridad::where('nombre', 'Media')->value('id'),
            'descripcion' => 'OT insumos en curso',
            'tiempo_estimado_dias' => 3,
        ], [[
            'descripcion' => 'Cambiar rodamiento',
            'tecnico_id' => Tecnico::factory()->conSueldo()->create()->id,
            'insumos' => [['inventario_id' => $item->id, 'cantidad' => 2]],
        ]]);

        app(AtencionInsumoOtService::class)->entregar(
            SolicitudInsumoOt::where('ot_id', $ot->id)->firstOrFail(),
            $this->usuarioConRol(RolPrioridad::Almacenista->value),
        );

        $tarea = $ot->tareas()->firstOrFail();
        $tarea->update(['estado_tarea' => 'en_curso', 'fecha_inicio' => now()]);

        return $tarea->fresh();
    }

    public function test_pedir_mas_de_un_insumo_ya_entregado_crea_una_solicitud_nueva(): void
    {
        $item = $this->itemConStock();
        $tarea = $this->tareaEnCursoConInsumoEntregado($item);

        app(SolicitudInsumoService::class)->agregarInsumosEnCurso($tarea, [
            ['inventario_id' => $item->id, 'cantidad' => 3],
        ], $this->jefeDeTaller());

        $solicitudes = SolicitudInsumoOt::where('detalle_ot_id', $tarea->id)->orderBy('id')->get();
        $this->assertCount(2, $solicitudes);
        $this->assertSame('entregada', $solicitudes[0]->estado);
        $this->assertEquals(2, $solicitudes[0]->cantidad);
        $this->assertSame('pendiente', $solicitudes[1]->estado);
        $this->assertEquals(3, $solicitudes[1]->cantidad);
        $this->assertSame($tarea->tecnico_id, $solicitudes[1]->entregado_a_tecnico_id);
        $this->assertSame(2, $tarea->insumos()->count());
    }

    public function test_si_ya_hay_una_linea_sin_entregar_del_mismo_insumo_se_suma(): void
    {
        $item = $this->itemConStock();
        $otro = $this->itemConStock();
        $tarea = $this->tareaEnCursoConInsumoEntregado($item);
        $svc = app(SolicitudInsumoService::class);

        $svc->agregarInsumosEnCurso($tarea, [['inventario_id' => $otro->id, 'cantidad' => 1]], $this->jefeDeTaller());
        $svc->agregarInsumosEnCurso($tarea->fresh(), [['inventario_id' => $otro->id, 'cantidad' => 2]], $this->jefeDeTaller());

        $pendientes = SolicitudInsumoOt::where('detalle_ot_id', $tarea->id)->where('inventario_id', $otro->id)->get();
        $this->assertCount(1, $pendientes);
        $this->assertEquals(3, $pendientes->first()->cantidad);
    }

    public function test_respeta_el_stock_disponible(): void
    {
        $item = $this->itemConStock(5);
        $tarea = $this->tareaEnCursoConInsumoEntregado($item);

        $this->expectException(ValidationException::class);
        app(SolicitudInsumoService::class)->agregarInsumosEnCurso($tarea, [
            ['inventario_id' => $item->id, 'cantidad' => 50],
        ], $this->jefeDeTaller());
    }

    public function test_solo_aplica_a_tareas_en_curso(): void
    {
        $ot = $this->crearOt();
        $tarea = $ot->tareas()->firstOrFail();
        $item = $this->itemConStock();

        $this->expectException(ValidationException::class);
        app(SolicitudInsumoService::class)->agregarInsumosEnCurso($tarea, [
            ['inventario_id' => $item->id, 'cantidad' => 1],
        ], $this->jefeDeTaller());
    }

    public function test_el_jefe_de_taller_lo_solicita_desde_el_detalle_de_la_ot(): void
    {
        $item = $this->itemConStock();
        $tarea = $this->tareaEnCursoConInsumoEntregado($item);
        $ot = OrdenTrabajo::findOrFail($tarea->ot_id);

        Volt::actingAs($this->jefeDeTaller())
            ->test('ordenes-trabajo.detalle', ['ordenTrabajo' => $ot])
            ->assertSee('+ Solicitar insumo')
            ->call('abrirPedidoInsumo', $tarea->id)
            ->set('insumosEnCurso.0.inventario_id', $item->id)
            ->set('insumosEnCurso.0.cantidad', '1')
            ->call('guardarPedidoInsumo')
            ->assertHasNoErrors()
            ->assertSet('pidiendoInsumoTareaId', null);

        $this->assertSame(1, SolicitudInsumoOt::where('detalle_ot_id', $tarea->id)->where('estado', 'pendiente')->count());
    }
}
