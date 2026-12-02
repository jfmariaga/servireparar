<?php

namespace App\Services\Cotizaciones;

use App\Contracts\ProveedorCorreoSaliente;
use App\Models\Cliente;
use App\Models\Cotizacion;
use App\Models\DetalleCotizacion;
use App\Models\Inventario;
use App\Models\Servicio;
use App\Models\SolicitudDespacho;
use App\Models\User;
use App\Services\Inventario\DespachoService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Construcción, guardado y envío de una Cotización (spec 006, US2). Los
 * ítems pueden ser de la maestra `servicios` o de `inventario` (spec 003),
 * nunca ambos en la misma línea.
 */
class CotizacionService
{
    public function __construct(private readonly ProveedorCorreoSaliente $correoSaliente) {}

    /**
     * Crea una Cotización en blanco desde la UI (sin correo entrante de por
     * medio). Queda en `en_revision`, sin cliente ni ítems, para completarse
     * en la pantalla de gestión igual que un caso recibido por correo.
     */
    public function crear(User $actor): Cotizacion
    {
        return DB::transaction(function () use ($actor) {
            $sede = config('cotizaciones.sede_por_defecto');

            $cotizacion = Cotizacion::create([
                'numero' => (new ConsecutivoCotizacionService())->siguiente($sede),
                'sede' => $sede,
                'iva_porcentaje' => config('cotizaciones.iva_porcentaje'),
                'estado' => 'en_revision',
            ]);

            $this->registrarEventoSistema($cotizacion, 'Cotización creada manualmente por '.$actor->name.'.');

            return $cotizacion;
        });
    }

    /**
     * Servicios: texto libre (`nombre`) con su precio (`costo_unitario`)
     * escritos en la propia cotización. Por compatibilidad, si una línea trae
     * `servicio_id` de la antigua maestra y no trae nombre/precio, se toman de
     * ahí.
     *
     * Insumos: salen de `inventario`; si la línea trae `costo_unitario` es un
     * ajuste manual que solo afecta esta cotización (nunca el costo maestro).
     * `origen` decide si sale del almacén (descuenta stock al generar el
     * despacho) o es compra externa (no descuenta nada).
     *
     * @param  array<int, array{tipo_item: string, nombre?: string|null, servicio_id?: int|null, inventario_id?: int|null, origen?: string|null, descripcion?: string|null, costo_unitario?: float|string|null, cantidad: float}>  $items
     */
    public function guardarItems(Cotizacion $cotizacion, array $items): Cotizacion
    {
        DB::transaction(function () use ($cotizacion, $items) {
            $cotizacion->detalles()->delete();

            foreach ($items as $item) {
                $esInsumo = $item['tipo_item'] === 'insumo';
                $costoManual = isset($item['costo_unitario']) && $item['costo_unitario'] !== '' && $item['costo_unitario'] !== null;

                if ($esInsumo) {
                    $catalogo = Inventario::findOrFail($item['inventario_id']);
                    $nombre = null;
                    $costoUnitario = $costoManual ? (float) $item['costo_unitario'] : (float) $catalogo->costo_unitario;
                } else {
                    $legado = ! empty($item['servicio_id']) ? Servicio::find($item['servicio_id']) : null;
                    $nombre = filled($item['nombre'] ?? null) ? trim($item['nombre']) : $legado?->nombre;
                    $costoUnitario = $costoManual ? (float) $item['costo_unitario'] : (float) ($legado?->costo_unitario ?? 0);

                    if (blank($nombre)) {
                        throw ValidationException::withMessages(['items' => 'Cada servicio necesita un nombre.']);
                    }
                }

                DetalleCotizacion::create([
                    'cotizacion_id' => $cotizacion->id,
                    'tipo_item' => $item['tipo_item'],
                    'servicio_id' => $esInsumo ? null : ($legado?->id),
                    'inventario_id' => $esInsumo ? $item['inventario_id'] : null,
                    'nombre' => $nombre,
                    'origen' => $esInsumo ? ($item['origen'] ?? 'inventario') : null,
                    'descripcion' => filled($item['descripcion'] ?? null) ? trim($item['descripcion']) : null,
                    'cantidad' => $item['cantidad'],
                    'costo_unitario' => $costoUnitario,
                    'valor_total' => round($item['cantidad'] * $costoUnitario, 2),
                ]);
            }

            $cotizacion->recalcularTotal();
        });

        return $cotizacion->fresh(['detalles']);
    }

    /**
     * La fecha prometida de entrega ya no se captura aquí (se fija al aceptar
     * la cotización con fijarFechaPromesa()); solo se actualiza si la clave
     * viene explícitamente, para no borrarla al reabrir y volver a guardar.
     *
     * @param  array{sede: string, descuento_porcentaje: float|string, ticket?: string|null, observacion?: string|null, fecha_promesa_entrega?: string|null, direccion_entrega?: string|null}  $datos
     */
    public function guardarCabecera(Cotizacion $cotizacion, array $datos): Cotizacion
    {
        $this->exigirEstado($cotizacion, ['en_revision'], 'Solo una cotización en revisión puede cambiar de sede o descuento.');

        DB::transaction(function () use ($cotizacion, $datos) {
            if ($datos['sede'] !== $cotizacion->sede) {
                $cotizacion->update([
                    'sede' => $datos['sede'],
                    'numero' => (new ConsecutivoCotizacionService())->siguiente($datos['sede']),
                ]);
            }

            $cambios = [
                'descuento_porcentaje' => $datos['descuento_porcentaje'],
                'ticket' => filled($datos['ticket'] ?? null) ? trim($datos['ticket']) : null,
                'observacion' => filled($datos['observacion'] ?? null) ? trim($datos['observacion']) : null,
                'direccion_entrega' => filled($datos['direccion_entrega'] ?? null) ? trim($datos['direccion_entrega']) : null,
            ];

            if (array_key_exists('fecha_promesa_entrega', $datos)) {
                $cambios['fecha_promesa_entrega'] = $datos['fecha_promesa_entrega'] ?: null;
            }

            $cotizacion->update($cambios);
            $cotizacion->refresh()->recalcularTotal();
        });

        return $cotizacion->fresh();
    }

    /**
     * Fecha prometida de entrega: se registra una vez el cliente acepta (es
     * cuando se conoce el compromiso real) y es requisito para solicitar el
     * despacho, así toda entrega queda medible en el OTIF. No se puede
     * cambiar después de generar el despacho, que ya copió la fecha.
     */
    public function fijarFechaPromesa(Cotizacion $cotizacion, string $fecha): Cotizacion
    {
        $this->exigirEstado($cotizacion, ['aceptada'], 'La fecha prometida de entrega se registra cuando la cotización está aceptada.');

        if ($cotizacion->solicitudDespacho()->exists()) {
            throw ValidationException::withMessages(['fechaPromesaEntrega' => 'El despacho ya fue solicitado con la fecha prometida; no se puede cambiar.']);
        }

        $cotizacion->update(['fecha_promesa_entrega' => $fecha]);

        return $cotizacion->fresh();
    }

    /**
     * Marca manualmente la aceptación cuando el cliente confirmó por un
     * canal distinto al hilo de correo (en persona, teléfono, cotización
     * impresa) — la detección automática (ProcesarCorreoEntranteService)
     * cubre solo las respuestas por correo dentro del hilo.
     */
    public function aceptar(Cotizacion $cotizacion, User $actor): Cotizacion
    {
        $this->exigirEstado($cotizacion, ['cotizada'], 'Solo una cotización enviada puede marcarse como aceptada.');

        DB::transaction(function () use ($cotizacion, $actor) {
            $cotizacion->update(['estado' => 'aceptada']);
            $this->registrarEventoSistema($cotizacion, 'Cotización marcada como aceptada por '.$actor->name.'.');
        });

        return $cotizacion->fresh();
    }

    public function rechazar(Cotizacion $cotizacion, User $actor): Cotizacion
    {
        $this->exigirEstado($cotizacion, ['cotizada'], 'Solo una cotización enviada puede marcarse como rechazada.');

        DB::transaction(function () use ($cotizacion, $actor) {
            $cotizacion->update(['estado' => 'rechazada']);
            $this->registrarEventoSistema($cotizacion, 'Cotización marcada como rechazada por '.$actor->name.'.');
        });

        return $cotizacion->fresh();
    }

    public function reabrir(Cotizacion $cotizacion, User $actor): Cotizacion
    {
        $this->exigirEstado($cotizacion, ['cotizada', 'rechazada'], 'Solo una cotización enviada o rechazada puede reabrirse para editarla.');

        DB::transaction(function () use ($cotizacion, $actor) {
            $cotizacion->update(['estado' => 'en_revision']);
            $this->registrarEventoSistema($cotizacion, 'Cotización reabierta para edición por '.$actor->name.'.');
        });

        return $cotizacion->fresh();
    }

    public function enviar(Cotizacion $cotizacion, User $actor): Cotizacion
    {
        $this->exigirEstado($cotizacion, ['en_revision'], 'Solo una cotización en revisión puede enviarse.');

        $cotizacion->loadMissing('cliente', 'detalles');

        if ($cotizacion->detalles->isEmpty()) {
            throw ValidationException::withMessages(['items' => 'Agrega al menos un ítem antes de enviar la cotización.']);
        }

        $destinatarios = $cotizacion->cliente?->correosArray() ?? [];

        if (empty($destinatarios)) {
            throw ValidationException::withMessages(['cliente' => 'Asigna un cliente con correo antes de enviar la cotización.']);
        }

        $messageId = $this->correoSaliente->enviar($cotizacion, $destinatarios);

        DB::transaction(function () use ($cotizacion, $actor, $messageId) {
            $cotizacion->update(['estado' => 'cotizada']);

            $cotizacion->mensajes()->create([
                'autor_tipo' => 'administrador',
                'autor_id' => $actor->id,
                'contenido' => 'Cotización enviada al cliente.',
                'message_id_correo' => $messageId,
            ]);
        });

        return $cotizacion->fresh();
    }

    /**
     * Avanza una cotización de `en_revision` a `cotizada` sin enviarla por
     * correo, para cuando se entrega impresa en mano. No exige correo del
     * cliente (a diferencia de enviar()), pero sí un cliente asignado y al
     * menos un ítem, para mantener la trazabilidad de a quién se le cotizó.
     */
    public function marcarCotizadaSinEnvio(Cotizacion $cotizacion, User $actor): Cotizacion
    {
        $this->exigirEstado($cotizacion, ['en_revision'], 'Solo una cotización en revisión puede marcarse como cotizada.');

        $cotizacion->loadMissing('cliente', 'detalles');

        if ($cotizacion->detalles->isEmpty()) {
            throw ValidationException::withMessages(['items' => 'Agrega al menos un ítem antes de marcarla como cotizada.']);
        }

        if (! $cotizacion->cliente_id) {
            throw ValidationException::withMessages(['cliente' => 'Asigna un cliente antes de marcarla como cotizada.']);
        }

        DB::transaction(function () use ($cotizacion, $actor) {
            $cotizacion->update(['estado' => 'cotizada']);
            $this->registrarEventoSistema($cotizacion, 'Cotización marcada como cotizada (entregada impresa, sin correo) por '.$actor->name.'.');
        });

        return $cotizacion->fresh();
    }

    /**
     * Asigna manualmente el cliente cuando el remitente no matcheó
     * automáticamente al recibir el correo (spec 006, edge case de match por
     * correo exacto).
     */
    public function asignarCliente(Cotizacion $cotizacion, Cliente $cliente): Cotizacion
    {
        $cotizacion->update(['cliente_id' => $cliente->id]);

        return $cotizacion->fresh();
    }

    public function marcarEntregada(Cotizacion $cotizacion): Cotizacion
    {
        if ($cotizacion->estado !== 'aceptada') {
            throw ValidationException::withMessages(['estado' => 'Solo una cotización aceptada puede marcarse como entregada.']);
        }

        $cotizacion->update(['estado' => 'entregada']);
        $this->registrarEventoSistema($cotizacion, 'Cotización marcada como entregada.');

        return $cotizacion->fresh();
    }

    /**
     * Sincroniza la cotización cuando el despacho que generó (solicitarDespacho)
     * queda `entregada` (DespachoService::confirmarEntrega/confirmarFirmaFisica):
     * al usuario que cotizó solo le queda marcarla como facturada. Silenciosa si
     * la cotización ya no está en `aceptada` (p. ej. ya la habían marcado
     * entregada a mano) — nunca lanza error para no tumbar la confirmación de
     * entrega del despacho, que ya quedó comprometida en su propia transacción.
     */
    public function sincronizarEntregaDesdeDespacho(Cotizacion $cotizacion): void
    {
        if ($cotizacion->estado !== 'aceptada') {
            return;
        }

        $cotizacion->update(['estado' => 'entregada']);
        $this->registrarEventoSistema($cotizacion, 'Cotización marcada como entregada automáticamente: el despacho que generó ya fue entregado al cliente.');
    }

    public function marcarFacturada(Cotizacion $cotizacion): Cotizacion
    {
        if ($cotizacion->estado !== 'entregada') {
            throw ValidationException::withMessages(['estado' => 'Solo una cotización entregada puede marcarse como facturada.']);
        }

        $cotizacion->update(['estado' => 'facturada']);
        $this->registrarEventoSistema($cotizacion, 'Cotización marcada como facturada.');

        return $cotizacion->fresh();
    }

    /**
     * Genera la SolicitudDespacho del canal de mostrador (spec 003) a partir
     * de una cotización aceptada, llevando ya cliente y sede: las líneas de
     * insumo "sale del almacén" quedan como línea de inventario (descuentan
     * stock al confirmarse la entrega del despacho, igual que cualquier
     * otro despacho); las de "compra externa" quedan como línea de compra
     * externa (no tocan inventario). Una sola solicitud por cotización.
     */
    public function solicitarDespacho(Cotizacion $cotizacion, User $actor, DespachoService $despachos): SolicitudDespacho
    {
        $this->exigirEstado($cotizacion, ['aceptada'], 'Solo una cotización aceptada puede generar un despacho.');

        $cotizacion->loadMissing('detalles', 'solicitudDespacho');

        if ($cotizacion->solicitudDespacho) {
            throw ValidationException::withMessages(['despacho' => 'Esta cotización ya tiene una solicitud de despacho: '.$cotizacion->solicitudDespacho->numero.'.']);
        }

        if (! $cotizacion->cliente_id) {
            throw ValidationException::withMessages(['cliente' => 'Asigna un cliente antes de solicitar el despacho.']);
        }

        if (! $cotizacion->fecha_promesa_entrega) {
            throw ValidationException::withMessages(['fechaPromesaEntrega' => 'Registra la fecha prometida de entrega antes de solicitar el despacho (necesaria para el OTIF).']);
        }

        $lineasInsumo = $cotizacion->detalles->where('tipo_item', 'insumo');

        if ($lineasInsumo->isEmpty()) {
            throw ValidationException::withMessages(['despacho' => 'Esta cotización no tiene insumos para despachar.']);
        }

        $lineas = $lineasInsumo->map(function (DetalleCotizacion $d) use ($cotizacion) {
            if ($d->esCompraExterna()) {
                return [
                    'origen' => 'compra_externa',
                    'descripcion' => $d->nombreItem(),
                    'cantidad' => (float) $d->cantidad,
                    'proveedor_externo' => 'Por definir — ver cotización '.$cotizacion->numero,
                    'costo_compra_externa' => (float) $d->costo_unitario,
                ];
            }

            return [
                'origen' => 'inventario',
                'inventario_id' => $d->inventario_id,
                'cantidad' => (float) $d->cantidad,
            ];
        })->values()->all();

        $sedesDespacho = array_keys(config('despachos.sedes', []));
        $sede = in_array($cotizacion->sede, $sedesDespacho, true) ? $cotizacion->sede : null;

        return DB::transaction(function () use ($cotizacion, $actor, $despachos, $lineas, $sede) {
            $solicitud = $despachos->crear(
                $actor,
                $cotizacion->cliente_id,
                'Generado desde cotización '.$cotizacion->numero.'.',
                $lineas,
                $sede,
            );

            $solicitud->update([
                'cotizacion_id' => $cotizacion->id,
                'fecha_promesa_entrega' => $cotizacion->fecha_promesa_entrega,
            ]);

            $this->registrarEventoSistema($cotizacion, 'Solicitud de despacho '.$solicitud->numero.' generada por '.$actor->name.'.');

            return $solicitud;
        });
    }

    /**
     * @param  array<int, string>  $estados
     */
    private function exigirEstado(Cotizacion $cotizacion, array $estados, string $mensaje): void
    {
        if (! in_array($cotizacion->estado, $estados, true)) {
            throw ValidationException::withMessages(['estado' => $mensaje]);
        }
    }

    private function registrarEventoSistema(Cotizacion $cotizacion, string $contenido): void
    {
        $cotizacion->mensajes()->create([
            'autor_tipo' => 'sistema',
            'contenido' => $contenido,
        ]);
    }
}
