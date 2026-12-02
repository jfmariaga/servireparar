<?php

namespace App\Services\OrdenTrabajo;

use App\Models\DetalleOt;
use App\Models\DetalleOtInsumo;
use App\Models\EstadoOt;
use App\Models\Inventario;
use App\Models\SolicitudInsumoOt;
use App\Models\User;
use App\Services\Notificaciones\NotificadorOt;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Punto de integración OT → Bodega (spec 002, FR-003; spec 003 US1). Sincroniza
 * las líneas de insumo de una tarea (`detalle_ot_insumos`) con sus solicitudes
 * hacia Bodega. Una tarea puede tener N líneas de insumo (Phase 11 / D6).
 *
 * NO descuenta stock: eso ocurre cuando el Almacenista entrega la solicitud
 * (spec 003). Nunca borra una solicitud en silencio: al quitar una línea, la
 * solicitud pendiente pasa a `cancelada` y queda el evento en `ot_eventos` (H11).
 */
class SolicitudInsumoService
{
    public function __construct(
        private readonly NotificadorOt $notificador = new NotificadorOt(),
    ) {}

    /**
     * Deja las líneas de insumo de la tarea (y sus solicitudes) igual a
     * `$lineasDeseadas` (lista de `['inventario_id' => int, 'cantidad' => float]`,
     * sin ítems repetidos). Devuelve la tarea recargada.
     *
     * @param  array<int, array{inventario_id: int, cantidad: float}>  $lineasDeseadas
     */
    public function aplicarLineasInsumo(DetalleOt $tarea, array $lineasDeseadas, ?User $actor = null): DetalleOt
    {
        $tarea = DB::transaction(function () use ($tarea, $lineasDeseadas, $actor, &$creadas, &$reactivadas) {
            $creadas = 0;
            $reactivadas = [];
            $tarea->loadMissing('insumos', 'solicitudesInsumo', 'ordenTrabajo');

            $deseadas = collect($lineasDeseadas)
                ->filter(fn ($l) => (int) ($l['inventario_id'] ?? 0) > 0 && (float) ($l['cantidad'] ?? 0) > 0)
                ->keyBy(fn ($l) => (int) $l['inventario_id']);

            $solicitudPorLinea = $tarea->solicitudesInsumo->keyBy('detalle_ot_insumo_id');

            // 1. Quitar líneas que ya no se piden.
            foreach ($tarea->insumos as $linea) {
                if ($deseadas->has((int) $linea->inventario_id)) {
                    continue;
                }

                $solicitud = $solicitudPorLinea->get($linea->id);
                $this->asegurarNoProcesada($solicitud, $linea, 'quitar');
                $this->cancelarSolicitud($solicitud, $linea, $actor);
                $linea->delete();
            }

            // 2. Crear / actualizar las líneas pedidas y sincronizar su solicitud.
            foreach ($deseadas as $invId => $l) {
                $cantidad = round((float) $l['cantidad'], 2);

                $linea = $tarea->insumos->firstWhere('inventario_id', $invId)
                    ?? new DetalleOtInsumo(['detalle_ot_id' => $tarea->id, 'inventario_id' => $invId]);

                $solicitud = $linea->exists ? $solicitudPorLinea->get($linea->id) : null;

                if ($linea->exists && round((float) $linea->cantidad, 2) !== $cantidad) {
                    $this->asegurarNoProcesada($solicitud, $linea, 'cambiar la cantidad de');
                }

                $this->asegurarStockDisponible($invId, $cantidad, $solicitud);

                $linea->cantidad = $cantidad;
                $linea->detalle_ot_id = $tarea->id;
                $linea->inventario_id = $invId;
                $linea->save();

                $resultado = $this->sincronizarSolicitud($tarea, $linea, $solicitud, $actor);
                if ($resultado === 'nueva') {
                    $creadas++;
                } elseif ($resultado === 'reactivada') {
                    $reactivadas[] = $linea->id;
                }
            }

            return $tarea->fresh(['insumos.inventario.unidadMedida', 'solicitudesInsumo', 'ordenTrabajo.cliente']);
        });

        // Phase 12 / D13: las solicitudes se crean y reservan stock siempre, pero
        // Bodega solo se entera cuando la OT ya fue liberada (estado != en_revision).
        // Al liberar, EstadoOtService avisa de las que quedaran pendientes.
        $ot = $tarea->ordenTrabajo;
        $otLiberada = $ot && ! $ot->estaEnEstado(EstadoOt::EN_REVISION);

        if (($creadas ?? 0) > 0 && $otLiberada) {
            $this->notificador->solicitudInsumoCreada($ot, $creadas);
        }

        // Una solicitud rechazada que vuelve a pedirse siempre avisa a Bodega,
        // haya cambiado o no la cantidad/ítem — antes quedaba en "pendiente" en
        // silencio, sin notificación ni rastro si se reenviaba igual.
        if ($otLiberada && ! empty($reactivadas)) {
            $tarea->loadMissing('solicitudesInsumo.inventario', 'solicitudesInsumo.tarea');
            foreach ($tarea->solicitudesInsumo->whereIn('detalle_ot_insumo_id', $reactivadas) as $solicitudReactivada) {
                $this->notificador->solicitudInsumoReactivada($solicitudReactivada);
            }
        }

        return $tarea;
    }

    /**
     * Pide insumos adicionales para una tarea que ya está EN CURSO (en el día a
     * día el técnico pide material según lo va necesitando). Solo agrega: nunca
     * quita ni toca lo que Bodega ya entregó.
     *
     * - Si el ítem ya tiene una línea sin entregar (pendiente/rechazada), se le
     *   suma la cantidad y su solicitud se actualiza (o se reactiva).
     * - Si no, se crea una línea y solicitud nuevas, aunque ese ítem ya se haya
     *   entregado antes en la misma tarea.
     *
     * @param  array<int, array{inventario_id: int, cantidad: float|string}>  $lineas
     */
    public function agregarInsumosEnCurso(DetalleOt $tarea, array $lineas, ?User $actor = null): DetalleOt
    {
        if ($tarea->estado_tarea !== 'en_curso') {
            throw ValidationException::withMessages(['tarea' => 'Solo se pueden pedir insumos adicionales a una tarea en curso.']);
        }

        $pedidas = collect($lineas)
            ->filter(fn ($l) => (int) ($l['inventario_id'] ?? 0) > 0 && (float) ($l['cantidad'] ?? 0) > 0)
            ->groupBy(fn ($l) => (int) $l['inventario_id'])
            ->map(fn ($grupo) => round($grupo->sum(fn ($l) => (float) $l['cantidad']), 2));

        if ($pedidas->isEmpty()) {
            throw ValidationException::withMessages(['tarea' => 'Indica al menos un insumo con su cantidad.']);
        }

        $tarea = DB::transaction(function () use ($tarea, $pedidas, $actor, &$avisar, &$reactivadas) {
            $avisar = 0;
            $reactivadas = [];
            $tarea->load('insumos.solicitud', 'ordenTrabajo');

            foreach ($pedidas as $invId => $cantidad) {
                // Línea del mismo ítem que Bodega aún no entrega: se amplía.
                $linea = $tarea->insumos->first(fn (DetalleOtInsumo $l) => (int) $l->inventario_id === $invId
                    && in_array($l->solicitud?->estado, [null, 'pendiente', 'rechazada'], true));
                $solicitud = $linea?->solicitud;

                if ($linea) {
                    $nuevaCantidad = round((float) $linea->cantidad + $cantidad, 2);
                } else {
                    $linea = new DetalleOtInsumo(['detalle_ot_id' => $tarea->id, 'inventario_id' => $invId]);
                    $nuevaCantidad = $cantidad;
                }

                $this->asegurarStockDisponible($invId, $nuevaCantidad, $solicitud);

                $linea->cantidad = $nuevaCantidad;
                $linea->save();
                $linea->load('inventario.unidadMedida');

                $resultado = $this->sincronizarSolicitud($tarea, $linea, $solicitud, $actor);

                if ($resultado === 'reactivada') {
                    $reactivadas[] = $linea->id;
                } else {
                    $avisar++;
                }
            }

            return $tarea->fresh(['insumos.inventario.unidadMedida', 'solicitudesInsumo', 'ordenTrabajo.cliente']);
        });

        $ot = $tarea->ordenTrabajo;
        if ($ot && ! $ot->estaEnEstado(EstadoOt::EN_REVISION)) {
            if ($avisar > 0) {
                $this->notificador->solicitudInsumoCreada($ot, $avisar);
            }

            $tarea->loadMissing('solicitudesInsumo.inventario', 'solicitudesInsumo.tarea');
            foreach ($tarea->solicitudesInsumo->whereIn('detalle_ot_insumo_id', $reactivadas) as $solicitudReactivada) {
                $this->notificador->solicitudInsumoReactivada($solicitudReactivada);
            }
        }

        return $tarea;
    }

    /**
     * Bloqueo duro de stock (Phase 11 / D1, H1/H2): una línea de insumo consumible
     * no puede pedir más de lo que hay realmente disponible = `stock_actual` menos
     * lo ya comprometido por otras solicitudes sin despachar. No se bloquea mantener
     * o reducir una reserva existente, solo crearla o aumentarla por encima del
     * disponible (evita atascar el guardado si el ítem ya venía sobre-comprometido).
     */
    private function asegurarStockDisponible(int $inventarioId, float $cantidad, ?SolicitudInsumoOt $solicitudActual): void
    {
        // lockForUpdate: serializa el chequeo entre OT que reservan el mismo ítem
        // a la vez (estamos dentro de la transacción de aplicarLineasInsumo).
        $item = Inventario::whereKey($inventarioId)->with('unidadMedida')->lockForUpdate()->first();

        if (! $item || $item->tipo !== 'consumible') {
            return;
        }

        $reservadoPorEstaLinea = $solicitudActual && $solicitudActual->estado === 'pendiente'
            ? (float) $solicitudActual->cantidad
            : 0.0;

        // No empeora la situación: mantener o reducir siempre se permite.
        if ($cantidad <= $reservadoPorEstaLinea) {
            return;
        }

        $comprometidoPorOtras = (float) SolicitudInsumoOt::pendientesDe($inventarioId)
            ->when($solicitudActual?->id, fn ($q) => $q->whereKeyNot($solicitudActual->id))
            ->sum('cantidad');

        $disponible = (float) $item->stock_actual - $comprometidoPorOtras;

        if ($cantidad > $disponible) {
            throw ValidationException::withMessages([
                'tarea' => sprintf(
                    'Solo hay %s %s disponibles de «%s» (%s %s ya comprometidas en otras solicitudes). No se puede reservar %s %s.',
                    $this->nfmt(max($disponible, 0)),
                    $this->unidadAbrev($item),
                    $item->nombre,
                    $this->nfmt($comprometidoPorOtras),
                    $this->unidadAbrev($item),
                    $this->nfmt($cantidad),
                    $this->unidadAbrev($item),
                ),
            ]);
        }
    }

    /**
     * Una línea cuya solicitud Bodega ya aprobó o entregó no se puede quitar ni
     * re-cantidad desde la OT: el material ya salió del almacén. Si sobra, se
     * registra una devolución en Inventario (H11 — no se desincroniza en silencio).
     */
    private function asegurarNoProcesada(?SolicitudInsumoOt $solicitud, DetalleOtInsumo $linea, string $accion): void
    {
        if (! $solicitud || $solicitud->estado !== 'entregada') {
            return;
        }

        $linea->loadMissing('inventario');

        throw ValidationException::withMessages([
            'tarea' => sprintf(
                'No se puede %s el insumo «%s»: Bodega ya lo entregó. Si sobra, regístralo como devolución en Inventario.',
                $accion,
                $linea->inventario?->nombre ?? 'ítem #'.$linea->inventario_id,
            ),
        ]);
    }

    private function cancelarSolicitud(?SolicitudInsumoOt $solicitud, DetalleOtInsumo $linea, ?User $actor): void
    {
        if (! $solicitud || $solicitud->estado !== 'pendiente') {
            return;
        }

        $solicitud->update(['estado' => 'cancelada']);

        $linea->loadMissing('inventario.unidadMedida');
        $solicitud->ordenTrabajo?->registrarEvento(
            'insumo_cancelado',
            sprintf(
                'Se retiró el insumo «%s» (%s %s) de la tarea «%s».',
                $linea->inventario?->nombre ?? 'ítem #'.$linea->inventario_id,
                $this->nfmt($linea->cantidad),
                $this->unidadAbrev($linea->inventario),
                str((string) $linea->tarea?->descripcion)->limit(40),
            ),
            $actor,
        );
    }

    /**
     * Sincroniza la solicitud de esta línea y devuelve 'nueva' si creó una
     * solicitud, 'reactivada' si una que estaba rechazada vuelve a quedar
     * pendiente, o null si no hubo nada que avisar a Bodega.
     */
    private function sincronizarSolicitud(DetalleOt $tarea, DetalleOtInsumo $linea, ?SolicitudInsumoOt $solicitud, ?User $actor): ?string
    {
        // Bodega ya la entregó: no se toca.
        if ($solicitud && $solicitud->estado === 'entregada') {
            return null;
        }

        if ($solicitud) {
            $cambioCantidad = round((float) $solicitud->cantidad, 2) !== round((float) $linea->cantidad, 2);
            $cambioItem = (int) $solicitud->inventario_id !== (int) $linea->inventario_id;
            $eraRechazada = $solicitud->estado === 'rechazada';

            $solicitud->update([
                'inventario_id' => $linea->inventario_id,
                // D14: mientras la solicitud siga pendiente, el destinatario se
                // recalcula al técnico encargado actual de la tarea.
                'entregado_a_tecnico_id' => $tarea->tecnico_id,
                'cantidad' => $linea->cantidad,
                'estado' => 'pendiente',
                'motivo_rechazo' => null,
            ]);

            if ($eraRechazada) {
                // Siempre deja rastro y avisa a Bodega al reactivar, aunque se
                // reenvíe con la misma cantidad/ítem que tenía al rechazarse.
                $tarea->ordenTrabajo?->registrarEvento(
                    'insumo_reactivado',
                    sprintf(
                        'Se volvió a solicitar el insumo «%s» (%s %s) para la tarea «%s»; Bodega lo había rechazado.',
                        $linea->inventario?->nombre ?? 'ítem #'.$linea->inventario_id,
                        $this->nfmt($linea->cantidad),
                        $this->unidadAbrev($linea->inventario),
                        str($tarea->descripcion)->limit(40),
                    ),
                    $actor,
                );

                return 'reactivada';
            }

            if ($cambioCantidad || $cambioItem) {
                $tarea->ordenTrabajo?->registrarEvento(
                    'insumo_modificado',
                    sprintf(
                        'Se ajustó el insumo de la tarea «%s»: %s %s de %s.',
                        str($tarea->descripcion)->limit(40),
                        $this->nfmt($linea->cantidad),
                        $this->unidadAbrev($linea->inventario),
                        $linea->inventario?->nombre ?? 'ítem #'.$linea->inventario_id,
                    ),
                    $actor,
                );
            }

            return null;
        }

        $nueva = SolicitudInsumoOt::create([
            'ot_id' => $tarea->ot_id,
            'detalle_ot_id' => $tarea->id,
            'detalle_ot_insumo_id' => $linea->id,
            'inventario_id' => $linea->inventario_id,
            'entregado_a_tecnico_id' => $tarea->tecnico_id,
            'cantidad' => $linea->cantidad,
            'estado' => 'pendiente',
            'solicitada_por' => $actor?->id ?? auth()->id(),
        ]);

        $linea->loadMissing('inventario.unidadMedida');
        $tarea->ordenTrabajo?->registrarEvento(
            'insumo_solicitado',
            sprintf(
                'Solicitud de insumo generada para la tarea «%s»: %s %s de %s.',
                str($tarea->descripcion)->limit(40),
                $this->nfmt($nueva->cantidad),
                $this->unidadAbrev($linea->inventario),
                $linea->inventario?->nombre ?? 'ítem #'.$linea->inventario_id,
            ),
            $actor,
        );

        return 'nueva';
    }

    private function nfmt(float|string|null $v): string
    {
        return rtrim(rtrim(number_format((float) $v, 2), '0'), '.');
    }

    private function unidadAbrev(?Inventario $item): string
    {
        return $item?->unidadMedida?->abreviatura ?: 'uds.';
    }
}
