<?php

use App\Livewire\Concerns\Notifies;
use App\Models\Cliente;
use App\Models\Cotizacion;
use App\Models\DetalleCotizacion;
use App\Models\Inventario;
use App\Models\SedeCotizacion;
use App\Models\SolicitudDespacho;
use App\Services\Cotizaciones\CotizacionService;
use App\Services\Inventario\DespachoService;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Volt\Component;

new #[Layout('components.layout', ['title' => 'Cotización'])] class extends Component
{
    use Notifies;

    public Cotizacion $cotizacion;

    public ?int $clienteIdAsignar = null;

    /** @var array<int, array{uid: string, tipo_item: string, servicio_id: ?int, inventario_id: ?int, origen: ?string, descripcion: string, costo_unitario: float|string|null, cantidad: float}> */
    public array $items = [];

    public string $comentario = '';

    /**
     * Formulario único de ítem (arriba de la tabla). Al confirmarlo se agrega
     * a $items —o reemplaza la línea en edición— y se guarda de inmediato.
     *
     * @var array{tipo_item: string, servicio_id: ?int, inventario_id: ?int, origen: string, descripcion: string, costo_unitario: float|string|null, cantidad: float|string}
     */
    public array $nuevo = [];

    /** Índice en $items de la línea que se está editando; null = agregando. */
    public ?int $editando = null;

    /** Cambia cada vez que se limpia/carga el formulario para remontar los Tom Select. */
    public int $formKey = 0;

    public string $sede = '';

    public string $descuentoPorcentaje = '0';

    public bool $mostrarNuevaSede = false;

    public string $nuevaSedeNombre = '';

    public string $nuevaSedeCodigo = '';

    public string $fechaPromesaEntrega = '';

    public string $direccionEntrega = '';

    public string $ticket = '';

    public string $observacion = '';

    public function mount(Cotizacion $cotizacion): void
    {
        Gate::authorize('view', $cotizacion);
        $this->cotizacion = $cotizacion;
        $this->sede = (string) $cotizacion->sede;
        $this->descuentoPorcentaje = (string) (float) $cotizacion->descuento_porcentaje;
        $this->fechaPromesaEntrega = $cotizacion->fecha_promesa_entrega?->format('Y-m-d') ?? '';
        $this->direccionEntrega = (string) $cotizacion->direccion_entrega;
        $this->ticket = (string) $cotizacion->ticket;
        $this->observacion = (string) $cotizacion->observacion;
        $this->cargarItemsDesdeDetalle();
        $this->limpiarFormularioItem();
    }

    public function with(): array
    {
        $this->cotizacion->load(['cliente', 'detalles.servicio', 'detalles.inventario', 'mensajes.autor', 'solicitudDespacho']);

        return [
            'clientes' => Cliente::activos()->orderBy('nombre')->get(),
            // Sugerencias para el campo de servicio (texto libre): lo ya cotizado antes.
            'serviciosUsados' => DetalleCotizacion::where('tipo_item', 'servicio')
                ->whereNotNull('nombre')->distinct()->orderBy('nombre')->limit(300)->pluck('nombre'),
            'insumos' => Inventario::where('activo', true)->orderBy('nombre')->get(),
            'sedes' => SedeCotizacion::opciones(),
            'puedeEditar' => $this->cotizacion->estado === 'en_revision',
            'puedeReabrir' => in_array($this->cotizacion->estado, ['cotizada', 'rechazada'], true),
            'puedeSolicitarDespacho' => $this->cotizacion->estado === 'aceptada'
                && ! $this->cotizacion->solicitudDespacho
                && $this->cotizacion->detalles->contains('tipo_item', 'insumo'),
        ];
    }

    public function guardarCabecera(): void
    {
        $datos = $this->validate([
            'sede' => 'required|exists:sedes_cotizacion,codigo,activo,1',
            'descuentoPorcentaje' => 'required|numeric|min:0|max:100',
            'ticket' => 'nullable|string|max:100',
            'observacion' => 'nullable|string|max:2000',
            'direccionEntrega' => 'nullable|string|max:255',
        ], [], ['sede' => 'sede', 'descuentoPorcentaje' => 'descuento', 'ticket' => 'ticket', 'observacion' => 'observación', 'direccionEntrega' => 'dirección de entrega']);

        $this->cotizacion = app(CotizacionService::class)->guardarCabecera($this->cotizacion, [
            'sede' => $datos['sede'],
            'descuento_porcentaje' => $datos['descuentoPorcentaje'],
            'ticket' => $datos['ticket'] ?? null,
            'observacion' => $datos['observacion'] ?? null,
            'direccion_entrega' => $datos['direccionEntrega'] ?? null,
        ]);
        $this->notifySuccess('Datos de la cotización actualizados. Número: '.$this->cotizacion->numero);
    }

    /** Registra la fecha prometida de entrega de una cotización aceptada (requisito del despacho). */
    public function guardarFechaPromesa(): void
    {
        $datos = $this->validate(
            ['fechaPromesaEntrega' => 'required|date'],
            ['fechaPromesaEntrega.required' => 'Indica la fecha prometida de entrega.'],
            ['fechaPromesaEntrega' => 'fecha prometida de entrega'],
        );

        $this->cotizacion = app(CotizacionService::class)->fijarFechaPromesa($this->cotizacion, $datos['fechaPromesaEntrega']);
        $this->notifySuccess('Fecha prometida de entrega guardada: '.$this->cotizacion->fecha_promesa_entrega->format('d/m/Y'));
    }

    /**
     * Agrega una ciudad nueva al catálogo de sedes (queda disponible para
     * todas las cotizaciones siguientes) y la deja elegida en esta. El cambio
     * de número se aplica al pulsar "Guardar datos", igual que con cualquier sede.
     */
    public function agregarSede(): void
    {
        abort_unless($this->cotizacion->estado === 'en_revision', 403);

        $this->nuevaSedeCodigo = mb_strtoupper(trim($this->nuevaSedeCodigo));
        $this->nuevaSedeNombre = trim($this->nuevaSedeNombre);

        $datos = $this->validate([
            'nuevaSedeNombre' => 'required|string|max:60|unique:sedes_cotizacion,nombre',
            'nuevaSedeCodigo' => ['required', 'regex:/^[A-Z]{2,5}$/', 'unique:sedes_cotizacion,codigo'],
        ], [
            'nuevaSedeCodigo.regex' => 'La sigla debe tener de 2 a 5 letras, sin números ni espacios (ej. VAL).',
        ], ['nuevaSedeNombre' => 'ciudad', 'nuevaSedeCodigo' => 'sigla']);

        $sede = SedeCotizacion::create([
            'codigo' => $datos['nuevaSedeCodigo'],
            'nombre' => $datos['nuevaSedeNombre'],
        ]);

        $this->sede = $sede->codigo;
        $this->reset('nuevaSedeNombre', 'nuevaSedeCodigo', 'mostrarNuevaSede');
        $this->notifySuccess("Ciudad {$sede->nombre} ({$sede->codigo}) agregada. Pulsa \"Guardar datos\" para asignarla a esta cotización.");
    }

    public function aceptar(): void
    {
        $this->cotizacion = app(CotizacionService::class)->aceptar($this->cotizacion, auth()->user());
        $this->notifySuccess('Cotización marcada como aceptada.');
    }

    public function rechazar(): void
    {
        $this->cotizacion = app(CotizacionService::class)->rechazar($this->cotizacion, auth()->user());
        $this->notifySuccess('Cotización marcada como rechazada.');
    }

    public function reabrir(): void
    {
        $this->cotizacion = app(CotizacionService::class)->reabrir($this->cotizacion, auth()->user());
        $this->cargarItemsDesdeDetalle();
        $this->notifySuccess('Cotización reabierta. Edita los ítems y vuelve a enviarla.');
    }

    private function cargarItemsDesdeDetalle(): void
    {
        $this->items = $this->cotizacion->detalles->map(fn ($d) => [
            'uid' => (string) Str::uuid(),
            'tipo_item' => $d->tipo_item,
            'nombre' => $d->tipo_item === 'servicio' ? $d->nombreItem() : null,
            'inventario_id' => $d->inventario_id,
            'origen' => $d->origen ?? 'inventario',
            'descripcion' => (string) $d->descripcion,
            'costo_unitario' => (float) $d->costo_unitario,
            'cantidad' => (float) $d->cantidad,
        ])->all();
    }

    private function limpiarFormularioItem(): void
    {
        $this->nuevo = [
            'tipo_item' => 'servicio',
            'nombre' => '',
            'inventario_id' => null,
            'origen' => 'inventario',
            'descripcion' => '',
            'costo_unitario' => null,
            'cantidad' => 1,
        ];
        $this->editando = null;
        $this->formKey++;
        $this->resetValidation();
    }

    /**
     * Agrega el ítem del formulario a la lista (o reemplaza el que se está
     * editando) y guarda la lista completa en la cotización.
     */
    public function confirmarItem(): void
    {
        abort_unless($this->cotizacion->estado === 'en_revision', 403);

        $datos = $this->validate([
            'nuevo.tipo_item' => 'required|in:servicio,insumo',
            'nuevo.nombre' => 'required_if:nuevo.tipo_item,servicio|nullable|string|max:255',
            'nuevo.inventario_id' => 'required_if:nuevo.tipo_item,insumo|nullable|exists:inventario,id',
            'nuevo.origen' => 'nullable|in:inventario,compra_externa',
            'nuevo.descripcion' => 'nullable|string|max:1000',
            'nuevo.costo_unitario' => 'required_if:nuevo.tipo_item,servicio|nullable|numeric|min:0',
            'nuevo.cantidad' => 'required|numeric|min:0.01',
        ], [
            'nuevo.nombre.required_if' => 'Escribe el servicio.',
            'nuevo.costo_unitario.required_if' => 'Indica el precio del servicio.',
            'nuevo.inventario_id.required_if' => 'Elige el insumo.',
        ], ['nuevo.cantidad' => 'cantidad', 'nuevo.costo_unitario' => 'precio', 'nuevo.descripcion' => 'descripción'])['nuevo'];

        $items = $this->items;
        $linea = array_merge($datos, ['uid' => (string) Str::uuid()]);

        if ($this->editando !== null && isset($items[$this->editando])) {
            $items[$this->editando] = $linea;
            $mensaje = 'Ítem actualizado.';
        } else {
            $items[] = $linea;
            $mensaje = 'Ítem agregado.';
        }

        $this->persistirItems($items);
        $this->limpiarFormularioItem();
        $this->notifySuccess($mensaje.' Total: '.\App\Support\Moneda::cop($this->cotizacion->total));
    }

    /** Carga una línea de la tabla en el formulario para modificarla. */
    public function editarItem(int $i): void
    {
        if (! isset($this->items[$i])) {
            return;
        }

        $item = $this->items[$i];
        $this->nuevo = [
            'tipo_item' => $item['tipo_item'],
            'nombre' => (string) ($item['nombre'] ?? ''),
            'inventario_id' => $item['inventario_id'],
            'origen' => $item['origen'] ?? 'inventario',
            'descripcion' => (string) ($item['descripcion'] ?? ''),
            'costo_unitario' => $item['costo_unitario'],
            'cantidad' => $item['cantidad'],
        ];
        $this->editando = $i;
        $this->formKey++;
        $this->resetValidation();
    }

    public function cancelarEdicion(): void
    {
        $this->limpiarFormularioItem();
    }

    public function eliminarItem(int $i): void
    {
        abort_unless($this->cotizacion->estado === 'en_revision', 403);

        if (! isset($this->items[$i])) {
            return;
        }

        $items = $this->items;
        unset($items[$i]);
        $this->persistirItems(array_values($items));

        if ($this->editando !== null) {
            $this->limpiarFormularioItem();
        }

        $this->notifySuccess('Ítem eliminado. Total: '.\App\Support\Moneda::cop($this->cotizacion->total));
    }

    /** @param  array<int, array<string, mixed>>  $items */
    private function persistirItems(array $items): void
    {
        app(CotizacionService::class)->guardarItems($this->cotizacion, $items);
        $this->cotizacion->refresh();
        $this->cargarItemsDesdeDetalle();
    }

    /**
     * Al elegir un insumo, prellena su precio de catálogo en el formulario —
     * sigue siendo editable después, solo afecta esta cotización.
     */
    public function updated(string $name, mixed $value): void
    {
        if ($name === 'nuevo.tipo_item') {
            $this->nuevo['costo_unitario'] = null;
        }

        if ($name === 'nuevo.inventario_id' && $value !== '' && $value !== null) {
            $this->nuevo['costo_unitario'] = (float) Inventario::find($value)?->costo_unitario;
        }
    }

    /**
     * Sugiere, en el hilo de comunicación, un comentario de control interno
     * para una línea de compra externa. El usuario lo completa y lo envía
     * desde el panel del hilo — nunca se refleja en la cotización.
     */
    public function sugerirComentarioControl(int $i): void
    {
        $item = $this->items[$i] ?? null;

        if (! $item) {
            return;
        }

        $nombre = $item['inventario_id'] ? Inventario::find($item['inventario_id'])?->nombre : null;

        $this->comentario = 'Compra externa — '.($nombre ?? 'insumo').' (cant. '.($item['cantidad'] ?: 0).'): ';
    }

    public function solicitarDespacho(): void
    {
        Gate::authorize('create', SolicitudDespacho::class);

        try {
            $solicitud = app(CotizacionService::class)->solicitarDespacho($this->cotizacion, auth()->user(), app(DespachoService::class));
        } catch (ValidationException $e) {
            $this->notifyError(collect($e->errors())->flatten()->first());

            throw $e;
        }

        $this->cotizacion->refresh();
        $this->notifySuccess('Solicitud de despacho '.$solicitud->numero.' generada.');
    }

    public function asignarCliente(): void
    {
        $this->validate(['clienteIdAsignar' => 'required|exists:clientes,id']);

        app(CotizacionService::class)->asignarCliente($this->cotizacion, Cliente::findOrFail($this->clienteIdAsignar));
        $this->cotizacion->refresh();
        $this->notifySuccess('Cliente asignado a la cotización.');
    }

    public function enviar(): void
    {
        try {
            app(CotizacionService::class)->enviar($this->cotizacion, auth()->user());
        } catch (\Symfony\Component\Mailer\Exception\TransportExceptionInterface $e) {
            report($e);
            $this->notifyError('No se pudo enviar el correo al cliente. La cotización sigue en revisión: intente de nuevo más tarde.');

            return;
        }
        $this->cotizacion->refresh();
        $this->notifySuccess('Cotización enviada al cliente.');
    }

    public function marcarCotizadaSinEnvio(): void
    {
        app(CotizacionService::class)->marcarCotizadaSinEnvio($this->cotizacion, auth()->user());
        $this->cotizacion->refresh();
        $this->notifySuccess('Cotización marcada como cotizada. Descárgala desde "Ver / descargar PDF" para imprimirla.');
    }

    public function marcarEntregada(): void
    {
        app(CotizacionService::class)->marcarEntregada($this->cotizacion);
        $this->cotizacion->refresh();
        $this->notifySuccess('Cotización marcada como entregada.');
    }

    public function marcarFacturada(): void
    {
        app(CotizacionService::class)->marcarFacturada($this->cotizacion);
        $this->cotizacion->refresh();
        $this->notifySuccess('Cotización marcada como facturada.');
    }

    public function agregarComentario(): void
    {
        $this->validate(['comentario' => 'required|string|max:1000']);

        $this->cotizacion->mensajes()->create([
            'autor_tipo' => 'administrador',
            'autor_id' => auth()->id(),
            'contenido' => $this->comentario,
        ]);

        $this->comentario = '';
        $this->notifySuccess('Comentario agregado.');
    }
}; ?>

<div class="flex flex-col gap-6">
    <x-breadcrumbs :items="[['label' => 'Cotizaciones', 'route' => 'cotizaciones.tablero'], ['label' => $cotizacion->numero]]" />

    <div class="bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-800 rounded-2xl p-6 flex flex-wrap items-center justify-between gap-4">
        <div>
            <p class="text-[11px] font-bold uppercase tracking-wide text-slate-400">Cotización</p>
            <p class="text-xl font-bold">{{ $cotizacion->numero }}</p>
            <p class="text-sm text-slate-500 dark:text-slate-400">{{ $cotizacion->cliente?->nombre ?? 'Sin cliente identificado' }}</p>
        </div>
        <div class="text-right">
            <span class="inline-block px-3 py-1.5 rounded-full text-xs font-semibold bg-brand-blue-tint text-brand-blue dark:bg-brand-navy-active dark:text-white">
                {{ ucfirst(str_replace('_', ' ', $cotizacion->estado)) }}
            </span>
            <p class="text-lg font-bold mt-1">{{ \App\Support\Moneda::cop($cotizacion->total) }}</p>
        </div>
    </div>

    <div class="grid grid-cols-1 lg:grid-cols-3 gap-6 items-start">
        <div class="lg:col-span-2 flex flex-col gap-6">
    <div class="bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-800 rounded-2xl p-6 flex flex-col gap-4">
        <div class="flex items-center justify-between">
            <h2 class="font-bold text-sm">Ítems cotizados</h2>
            <span class="text-xs text-slate-400">{{ count($items) }} {{ count($items) === 1 ? 'ítem' : 'ítems' }}</span>
        </div>

        @if ($puedeEditar)
            {{-- Formulario único: agrega un ítem nuevo o modifica el que se eligió en la tabla --}}
            <div wire:key="form-item-{{ $formKey }}"
                 class="border rounded-xl p-4 flex flex-col gap-3 text-sm {{ $editando !== null ? 'border-brand-blue bg-blue-50/40 dark:bg-blue-900/10' : 'border-slate-200 dark:border-slate-800' }}">
                <div class="flex items-center gap-4">
                    <span class="text-xs font-semibold {{ $editando !== null ? 'text-brand-blue' : 'text-slate-500' }}">
                        {{ $editando !== null ? 'Editando ítem #'.($editando + 1) : 'Nuevo ítem' }}
                    </span>
                    <label class="flex items-center gap-1.5">
                        <input type="radio" value="servicio" wire:model.live="nuevo.tipo_item"> Servicio
                    </label>
                    <label class="flex items-center gap-1.5">
                        <input type="radio" value="insumo" wire:model.live="nuevo.tipo_item"> Insumo
                    </label>
                </div>

                <div class="grid grid-cols-1 sm:grid-cols-6 gap-3">
                    <div class="sm:col-span-3">
                        <label class="block text-xs text-slate-400 mb-1">{{ ($nuevo['tipo_item'] ?? 'servicio') === 'servicio' ? 'Servicio' : 'Insumo' }}</label>
                        @if (($nuevo['tipo_item'] ?? 'servicio') === 'servicio')
                            <input type="text" wire:model="nuevo.nombre" list="servicios-usados" maxlength="255" autocomplete="off"
                                   placeholder="Escribe el servicio, ej. Mantenimiento preventivo motor"
                                   class="w-full border border-slate-200 dark:border-slate-700 dark:bg-slate-800 rounded-lg px-3 py-2 text-sm outline-none focus:border-brand-blue">
                            <datalist id="servicios-usados">
                                @foreach ($serviciosUsados as $nombreUsado)
                                    <option value="{{ $nombreUsado }}"></option>
                                @endforeach
                            </datalist>
                            @error('nuevo.nombre') <span class="text-brand-red text-xs">{{ $message }}</span> @enderror
                        @else
                            <x-select wire:model.live="nuevo.inventario_id" :reset-key="'inv-'.$formKey">
                                @foreach ($insumos as $ins)
                                    <option value="{{ $ins->id }}">{{ $ins->nombre }} — {{ \App\Support\Moneda::cop($ins->costo_unitario) }}</option>
                                @endforeach
                            </x-select>
                            @error('nuevo.inventario_id') <span class="text-brand-red text-xs">{{ $message }}</span> @enderror
                        @endif
                    </div>
                    <div class="sm:col-span-1">
                        <label class="block text-xs text-slate-400 mb-1">Cantidad</label>
                        <input type="number" step="0.01" min="0.01" wire:model="nuevo.cantidad"
                               class="w-full border border-slate-200 dark:border-slate-700 dark:bg-slate-800 rounded-lg px-3 py-2 text-sm outline-none focus:border-brand-blue">
                        @error('nuevo.cantidad') <span class="text-brand-red text-xs">{{ $message }}</span> @enderror
                    </div>
                    <div class="sm:col-span-2">
                        <label class="block text-xs text-slate-400 mb-1">{{ ($nuevo['tipo_item'] ?? 'servicio') === 'insumo' ? 'Precio (solo esta cotización)' : 'Precio unitario' }}</label>
                        <x-input-money wire-model="nuevo.costo_unitario" />
                        @error('nuevo.costo_unitario') <span class="text-brand-red text-xs">{{ $message }}</span> @enderror
                    </div>
                </div>

                @if (($nuevo['tipo_item'] ?? 'servicio') === 'insumo')
                    <div class="flex flex-wrap items-center gap-4">
                        <label class="flex items-center gap-1.5">
                            <input type="radio" value="inventario" wire:model.live="nuevo.origen"> Sale del almacén
                        </label>
                        <label class="flex items-center gap-1.5">
                            <input type="radio" value="compra_externa" wire:model.live="nuevo.origen"> Compra externa
                        </label>
                        @if (($nuevo['origen'] ?? 'inventario') === 'compra_externa')
                            <span class="text-xs text-amber-700 dark:text-amber-300">No se descuenta del inventario.</span>
                        @endif
                    </div>
                @endif

                <div>
                    <label class="block text-xs text-slate-400 mb-1">Descripción (opcional, sale en el PDF)</label>
                    <textarea wire:model="nuevo.descripcion" rows="2" maxlength="1000" placeholder="Detalle del trabajo o del insumo: medidas, marca, alcance..."
                              class="w-full border border-slate-200 dark:border-slate-700 dark:bg-slate-800 rounded-lg px-3 py-2 text-sm outline-none focus:border-brand-blue"></textarea>
                    @error('nuevo.descripcion') <span class="text-brand-red text-xs">{{ $message }}</span> @enderror
                </div>

                <div class="flex justify-end gap-2">
                    @if ($editando !== null)
                        <button wire:click="cancelarEdicion" type="button" class="text-[13px] font-semibold text-slate-500 px-3 py-2">Cancelar</button>
                    @endif
                    <button wire:click="confirmarItem" wire:loading.attr="disabled" type="button"
                            class="bg-brand-blue hover:bg-brand-blue-dark text-white text-[13px] font-semibold px-4 py-2 rounded-lg transition">
                        {{ $editando !== null ? 'Actualizar ítem' : '+ Agregar ítem' }}
                    </button>
                </div>
            </div>
        @endif

        {{-- Ítems ya confirmados: cada agregar/editar/eliminar se guarda de inmediato --}}
        @if (count($items))
            <div class="overflow-x-auto">
                <table class="w-full text-sm">
                    <thead>
                        <tr class="text-left text-[11px] uppercase tracking-wide text-slate-400 border-b border-slate-200 dark:border-slate-800">
                            <th class="py-2 pr-2 w-8">#</th>
                            <th class="py-2 pr-2">Ítem</th>
                            <th class="py-2 px-2 text-right">Cant.</th>
                            <th class="py-2 px-2 text-right">Precio unit.</th>
                            <th class="py-2 px-2 text-right">Total</th>
                            @if ($puedeEditar)
                                <th class="py-2 pl-2 text-right">Acciones</th>
                            @endif
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($items as $i => $item)
                            @php
                                $esInsumo = $item['tipo_item'] === 'insumo';
                                $nombreItem = $esInsumo
                                    ? ($insumos->firstWhere('id', $item['inventario_id'])?->nombre ?? 'Insumo')
                                    : ($item['nombre'] ?: 'Servicio');
                                $esExterna = $esInsumo && ($item['origen'] ?? null) === 'compra_externa';
                            @endphp
                            <tr wire:key="fila-{{ $item['uid'] }}"
                                class="border-b border-slate-100 dark:border-slate-800 last:border-0 align-top {{ $editando === $i ? 'bg-blue-50 dark:bg-blue-900/20' : '' }}">
                                <td class="py-2 pr-2 text-slate-400">{{ $i + 1 }}</td>
                                <td class="py-2 pr-2">
                                    <span class="text-[10px] font-semibold uppercase text-slate-400 mr-1">{{ $esInsumo ? 'Insumo' : 'Servicio' }}</span>
                                    {{ $nombreItem }}
                                    @if ($esExterna)
                                        <span class="ml-1.5 inline-block px-1.5 py-0.5 rounded text-[10px] font-semibold bg-amber-100 text-amber-700 dark:bg-amber-900/40 dark:text-amber-300">Compra externa</span>
                                    @endif
                                    @if (! empty($item['descripcion']))
                                        <div class="text-xs text-slate-500 dark:text-slate-400 whitespace-pre-line mt-0.5 line-clamp-2" title="{{ $item['descripcion'] }}">{{ $item['descripcion'] }}</div>
                                    @endif
                                </td>
                                <td class="py-2 px-2 text-right whitespace-nowrap">{{ rtrim(rtrim(number_format((float) $item['cantidad'], 2), '0'), '.') }}</td>
                                <td class="py-2 px-2 text-right whitespace-nowrap">{{ \App\Support\Moneda::cop($item['costo_unitario']) }}</td>
                                <td class="py-2 px-2 text-right whitespace-nowrap font-semibold">{{ \App\Support\Moneda::cop((float) $item['cantidad'] * (float) $item['costo_unitario']) }}</td>
                                @if ($puedeEditar)
                                    <td class="py-1.5 pl-2">
                                        <div class="flex items-center justify-end gap-1.5">
                                            @if ($esExterna)
                                                <x-icon-button wire:click="sugerirComentarioControl({{ $i }})" title="Sugerir comentario de control interno (no sale en la cotización)"
                                                               class="!w-8 !h-8 !text-amber-600 hover:!bg-amber-50 dark:hover:!bg-amber-900/20">
                                                    <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 12a8 8 0 0 1-11.6 7.1L4 20l1-4.6A8 8 0 1 1 21 12z"/></svg>
                                                </x-icon-button>
                                            @endif
                                            <x-icon-button wire:click="editarItem({{ $i }})" title="Editar ítem" class="!w-8 !h-8">
                                                <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M4 17h4l10-10-4-4L4 13v4z"/></svg>
                                            </x-icon-button>
                                            <x-icon-button
                                                x-on:click="Notify.confirmDanger({
                                                    title: '¿Eliminar este ítem?',
                                                    text: {{ Js::from($nombreItem) }},
                                                    confirmButtonText: 'Sí, eliminar',
                                                }).then((ok) => ok && $wire.eliminarItem({{ $i }}))"
                                                title="Eliminar ítem" variant="danger" class="!w-8 !h-8">
                                                <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M4 7h16M10 11v6M14 11v6M6 7l1 13h10l1-13M9 7V4h6v3"/></svg>
                                            </x-icon-button>
                                        </div>
                                    </td>
                                @endif
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @else
            <p class="text-sm text-slate-400">Aún no hay ítems en esta cotización.</p>
        @endif

        <dl class="ml-auto w-full sm:w-80 grid grid-cols-2 gap-y-1 text-sm">
            <dt class="text-slate-500">Subtotal</dt>
            <dd class="text-right">{{ \App\Support\Moneda::cop($cotizacion->subtotal) }}</dd>
            <dt class="text-slate-500">Descuento ({{ rtrim(rtrim(number_format((float) $cotizacion->descuento_porcentaje, 2), '0'), '.') }}%)</dt>
            <dd class="text-right">− {{ \App\Support\Moneda::cop($cotizacion->descuento_valor) }}</dd>
            <dt class="text-slate-500">IVA {{ rtrim(rtrim(number_format((float) $cotizacion->iva_porcentaje, 2), '0'), '.') }}%</dt>
            <dd class="text-right">{{ \App\Support\Moneda::cop($cotizacion->iva_valor) }}</dd>
            <dt class="font-bold pt-1 border-t border-slate-200 dark:border-slate-700">Total</dt>
            <dd class="text-right font-bold pt-1 border-t border-slate-200 dark:border-slate-700">{{ \App\Support\Moneda::cop($cotizacion->total) }}</dd>
        </dl>
    </div>

    <div class="bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-800 rounded-2xl p-6 flex flex-wrap gap-3">
        <a href="{{ route('cotizaciones.pdf', $cotizacion) }}" target="_blank" class="border border-slate-300 dark:border-slate-700 hover:bg-slate-50 dark:hover:bg-slate-800 text-[13.5px] font-semibold px-4 py-2.5 rounded-lg transition">
            Ver / descargar PDF
        </a>
        @if ($cotizacion->estado === 'en_revision')
            <button type="button"
                    x-on:click="Notify.confirmDanger({
                        title: '¿Enviar esta cotización al cliente?',
                        text: 'Se enviará por correo a ' + {{ Js::from($cotizacion->cliente?->nombre ?? 'el cliente asignado') }} + '.',
                        confirmButtonText: 'Sí, enviar',
                    }).then((ok) => ok && $wire.enviar())"
                    class="bg-brand-blue hover:bg-brand-blue-dark text-white text-[13.5px] font-semibold px-4 py-2.5 rounded-lg transition">
                Enviar cotización
            </button>
            <button type="button"
                    x-on:click="Notify.confirmDanger({
                        title: '¿Marcar como cotizada sin enviar por correo?',
                        text: 'Úsalo cuando la entregas impresa en mano. No se enviará ningún correo.',
                        confirmButtonText: 'Sí, marcar cotizada',
                    }).then((ok) => ok && $wire.marcarCotizadaSinEnvio())"
                    class="border border-slate-300 dark:border-slate-700 hover:bg-slate-50 dark:hover:bg-slate-800 text-[13.5px] font-semibold px-4 py-2.5 rounded-lg transition">
                Marcar cotizada (impresa, sin correo)
            </button>
        @endif
        @if ($cotizacion->estado === 'cotizada')
            <button type="button"
                    x-on:click="Notify.confirmDanger({
                        title: '¿Marcar como aceptada?',
                        text: 'Úsalo cuando el cliente confirmó en persona, por teléfono u otro canal fuera del hilo de correo.',
                        confirmButtonText: 'Sí, marcar aceptada',
                    }).then((ok) => ok && $wire.aceptar())"
                    class="bg-brand-blue hover:bg-brand-blue-dark text-white text-[13.5px] font-semibold px-4 py-2.5 rounded-lg transition">
                Marcar aceptada
            </button>
            <button type="button"
                    x-on:click="Notify.confirmDanger({
                        title: '¿Marcar como rechazada?',
                        text: 'Se registrará que el cliente rechazó esta cotización.',
                        confirmButtonText: 'Sí, marcar rechazada',
                    }).then((ok) => ok && $wire.rechazar())"
                    class="border border-brand-red text-brand-red hover:bg-brand-red hover:text-white text-[13.5px] font-semibold px-4 py-2.5 rounded-lg transition">
                Marcar rechazada
            </button>
        @endif
        @if ($puedeReabrir)
            <button type="button"
                    x-on:click="Notify.confirmDanger({
                        title: '¿Reabrir la cotización?',
                        text: 'Podrás editarla y reenviarla. El historial del hilo se conserva.',
                        confirmButtonText: 'Sí, reabrir',
                    }).then((ok) => ok && $wire.reabrir())"
                    class="border border-slate-300 dark:border-slate-700 hover:bg-slate-50 dark:hover:bg-slate-800 text-[13.5px] font-semibold px-4 py-2.5 rounded-lg transition">
                Reabrir para editar
            </button>
        @endif
        @if ($cotizacion->estado === 'aceptada' && $cotizacion->solicitudDespacho)
            <a href="{{ route('despachos.detalle', $cotizacion->solicitudDespacho) }}" wire:navigate class="border border-slate-300 dark:border-slate-700 hover:bg-slate-50 dark:hover:bg-slate-800 text-[13.5px] font-semibold px-4 py-2.5 rounded-lg transition">
                Ver despacho {{ $cotizacion->solicitudDespacho->numero }}
            </a>
        @elseif ($puedeSolicitarDespacho && ! $cotizacion->fecha_promesa_entrega)
            <button type="button" disabled title="Primero registra la fecha prometida de entrega en Datos de la cotización"
                    class="border border-slate-200 dark:border-slate-800 text-slate-400 text-[13.5px] font-semibold px-4 py-2.5 rounded-lg cursor-not-allowed">
                Solicitar despacho
            </button>
            <p class="w-full text-xs text-amber-600">Para solicitar el despacho, primero registra la fecha prometida de entrega (en "Datos de la cotización").</p>
        @elseif ($puedeSolicitarDespacho)
            <button type="button"
                    x-on:click="Notify.confirmDanger({
                        title: '¿Solicitar despacho para esta cotización?',
                        text: 'Se creará una solicitud de despacho con el cliente y los insumos de esta cotización.',
                        confirmButtonText: 'Sí, solicitar',
                    }).then((ok) => ok && $wire.solicitarDespacho())"
                    class="border border-slate-300 dark:border-slate-700 hover:bg-slate-50 dark:hover:bg-slate-800 text-[13.5px] font-semibold px-4 py-2.5 rounded-lg transition">
                Solicitar despacho
            </button>
        @endif
        @if ($cotizacion->estado === 'aceptada' && ! $cotizacion->solicitudDespacho)
            <button wire:click="marcarEntregada" class="bg-brand-blue hover:bg-brand-blue-dark text-white text-[13.5px] font-semibold px-4 py-2.5 rounded-lg transition">
                Marcar entregada
            </button>
        @endif
        @if ($cotizacion->estado === 'aceptada' && $cotizacion->solicitudDespacho)
            <p class="w-full text-xs text-slate-400">Esta cotización pasará a "entregada" automáticamente cuando el almacén confirme la entrega del despacho.</p>
        @endif
        @if ($cotizacion->estado === 'entregada')
            <button wire:click="marcarFacturada" class="bg-brand-blue hover:bg-brand-blue-dark text-white text-[13.5px] font-semibold px-4 py-2.5 rounded-lg transition">
                Marcar facturada
            </button>
        @endif
    </div>
        </div>

        <div class="flex flex-col gap-6">
            <div class="bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-800 rounded-2xl p-6 flex flex-col gap-4">
                <h2 class="font-bold text-sm">Datos de la cotización</h2>
                @if ($puedeEditar)
                    <div class="flex flex-col gap-3">
                        <div>
                            <label class="text-xs font-semibold text-slate-500">Sede (ciudad)</label>
                            {{-- reset-key cambia al agregar una ciudad para que Tom Select se remonte con la opción nueva --}}
                            <x-select wire:model="sede" reset-key="sedes-{{ count($sedes) }}">
                                @foreach ($sedes as $codigo => $ciudad)
                                    <option value="{{ $codigo }}">{{ $ciudad }} ({{ $codigo }})</option>
                                @endforeach
                            </x-select>
                            @error('sede') <span class="text-brand-red text-xs">{{ $message }}</span> @enderror

                            @if ($mostrarNuevaSede)
                                <div class="mt-2 p-3 rounded-lg border border-slate-200 dark:border-slate-700 bg-slate-50 dark:bg-slate-800/50 flex flex-col gap-2">
                                    <div class="flex gap-2">
                                        <div class="flex-1">
                                            <label class="text-[11px] font-semibold text-slate-500">Ciudad</label>
                                            <input type="text" wire:model="nuevaSedeNombre" maxlength="60" placeholder="Ej. Valledupar"
                                                   class="w-full border border-slate-200 dark:border-slate-700 dark:bg-slate-800 rounded-lg px-3 py-2 text-sm outline-none focus:border-brand-blue">
                                        </div>
                                        <div class="w-24">
                                            <label class="text-[11px] font-semibold text-slate-500">Sigla</label>
                                            <input type="text" wire:model="nuevaSedeCodigo" maxlength="5" placeholder="VAL"
                                                   class="w-full uppercase border border-slate-200 dark:border-slate-700 dark:bg-slate-800 rounded-lg px-3 py-2 text-sm outline-none focus:border-brand-blue">
                                        </div>
                                    </div>
                                    @error('nuevaSedeNombre') <span class="text-brand-red text-xs">{{ $message }}</span> @enderror
                                    @error('nuevaSedeCodigo') <span class="text-brand-red text-xs">{{ $message }}</span> @enderror
                                    <p class="text-[11px] text-slate-400">La sigla es el prefijo del número de la cotización (ej. VAL-0001) y no se puede cambiar después.</p>
                                    <div class="flex gap-2 justify-end">
                                        <button type="button" wire:click="$set('mostrarNuevaSede', false)" class="text-xs font-semibold text-slate-500 px-3 py-1.5">Cancelar</button>
                                        <button type="button" wire:click="agregarSede" class="bg-brand-blue hover:bg-brand-blue-dark text-white text-xs font-semibold px-3 py-1.5 rounded-lg">Agregar ciudad</button>
                                    </div>
                                </div>
                            @else
                                <button type="button" wire:click="$set('mostrarNuevaSede', true)" class="mt-1 text-xs font-semibold text-brand-blue hover:underline">+ Agregar ciudad</button>
                            @endif
                        </div>
                        <div>
                            <label class="text-xs font-semibold text-slate-500">Descuento %</label>
                            <input type="number" step="0.01" min="0" max="100" wire:model="descuentoPorcentaje"
                                   class="w-full border border-slate-200 dark:border-slate-700 dark:bg-slate-800 rounded-lg px-3 py-2 text-sm outline-none focus:border-brand-blue">
                            @error('descuentoPorcentaje') <span class="text-brand-red text-xs">{{ $message }}</span> @enderror
                        </div>
                        <div>
                            <label class="text-xs font-semibold text-slate-500">Ticket <span class="font-normal text-slate-400">(opcional)</span></label>
                            <input type="text" wire:model="ticket" maxlength="100" placeholder="Ej. número de ticket o solicitud del cliente"
                                   class="w-full border border-slate-200 dark:border-slate-700 dark:bg-slate-800 rounded-lg px-3 py-2 text-sm outline-none focus:border-brand-blue">
                            @error('ticket') <span class="text-brand-red text-xs">{{ $message }}</span> @enderror
                        </div>
                        <div>
                            <label class="text-xs font-semibold text-slate-500">Dirección de entrega</label>
                            <input type="text" wire:model="direccionEntrega" maxlength="255"
                                   placeholder="{{ $cotizacion->cliente?->direccion ? 'Si se deja vacía: '.$cotizacion->cliente->direccion : 'Dirección donde se entrega' }}"
                                   class="w-full border border-slate-200 dark:border-slate-700 dark:bg-slate-800 rounded-lg px-3 py-2 text-sm outline-none focus:border-brand-blue">
                            <p class="text-[11px] text-slate-400 mt-1">Solo si es distinta a la dirección registrada del cliente.</p>
                            @error('direccionEntrega') <span class="text-brand-red text-xs">{{ $message }}</span> @enderror
                        </div>
                        <div>
                            <label class="text-xs font-semibold text-slate-500">Observación <span class="font-normal text-slate-400">(opcional, sale en el PDF)</span></label>
                            <textarea wire:model="observacion" rows="3" maxlength="2000" placeholder="Ej. Se entrega 5 días hábiles después de recibida la OC."
                                      class="w-full border border-slate-200 dark:border-slate-700 dark:bg-slate-800 rounded-lg px-3 py-2 text-sm outline-none focus:border-brand-blue"></textarea>
                            @error('observacion') <span class="text-brand-red text-xs">{{ $message }}</span> @enderror
                        </div>
                        <button wire:click="guardarCabecera" type="button" class="bg-brand-blue hover:bg-brand-blue-dark text-white text-[13.5px] font-semibold px-4 py-2.5 rounded-lg transition">
                            Guardar datos
                        </button>
                    </div>
                @else
                    <p class="text-sm text-slate-600 dark:text-slate-300">
                        Sede: {{ $sedes[$cotizacion->sede] ?? ($cotizacion->sede ?: '—') }} · Descuento: {{ rtrim(rtrim(number_format((float) $cotizacion->descuento_porcentaje, 2), '0'), '.') }}%
                        @if ($cotizacion->fecha_promesa_entrega)
                            · Prometida: {{ $cotizacion->fecha_promesa_entrega->format('d/m/Y') }}
                        @endif
                        @if ($cotizacion->ticket)
                            <br>Ticket: {{ $cotizacion->ticket }}
                        @endif
                        @if ($cotizacion->direccion_entrega)
                            <br>Entrega en: {{ $cotizacion->direccion_entrega }}
                        @endif
                        @if ($cotizacion->observacion)
                            <br><span class="whitespace-pre-line">Observación: {{ $cotizacion->observacion }}</span>
                        @endif
                    </p>

                    {{-- Fecha prometida: se registra al aceptar y es requisito para solicitar el despacho (OTIF) --}}
                    @if ($cotizacion->estado === 'aceptada' && ! $cotizacion->solicitudDespacho)
                        <div class="flex flex-col gap-2 pt-3 border-t border-slate-100 dark:border-slate-800">
                            <label class="text-xs font-semibold text-slate-500">Fecha prometida de entrega <span class="text-brand-red">*</span></label>
                            <x-input-date wire:model="fechaPromesaEntrega" />
                            <p class="text-[11px] text-slate-400">Obligatoria para solicitar el despacho. Se usa para medir si la entrega llega a tiempo (KPI OTIF).</p>
                            @error('fechaPromesaEntrega') <span class="text-brand-red text-xs">{{ $message }}</span> @enderror
                            <button wire:click="guardarFechaPromesa" type="button" class="bg-brand-blue hover:bg-brand-blue-dark text-white text-[13.5px] font-semibold px-4 py-2.5 rounded-lg transition">
                                Guardar fecha
                            </button>
                        </div>
                    @endif
                @endif
            </div>

            @if (! $cotizacion->cliente)
                <div class="bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-800 rounded-2xl p-6 flex flex-col gap-3">
                    <h2 class="font-bold text-sm">Asignar cliente</h2>
                    <p class="text-xs text-slate-500 dark:text-slate-400">El remitente de este correo no coincide con ningún cliente registrado. Asígnalo manualmente para poder enviar la cotización.</p>
                    <div class="flex flex-col gap-3">
                        <x-select wire:model="clienteIdAsignar">
                            @foreach ($clientes as $c)
                                <option value="{{ $c->id }}">{{ $c->nombre }}</option>
                            @endforeach
                        </x-select>
                        @error('clienteIdAsignar') <span class="text-brand-red text-xs">{{ $message }}</span> @enderror
                        <button wire:click="asignarCliente" class="self-start bg-brand-blue hover:bg-brand-blue-dark text-white text-[13.5px] font-semibold px-4 py-2.5 rounded-lg transition">Asignar</button>
                    </div>
                </div>
            @endif

            <div class="bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-800 rounded-2xl p-6 flex flex-col gap-4">
                <h2 class="font-bold text-sm">Hilo de comunicación</h2>
                <div class="flex flex-col gap-3 max-h-96 overflow-y-auto">
                    @forelse ($cotizacion->mensajes as $m)
                        <div class="border border-slate-100 dark:border-slate-800 rounded-lg p-3">
                            <p class="text-[11px] font-semibold text-slate-400 uppercase tracking-wide">
                                {{ $m->autor_tipo === 'administrador' ? ($m->autor?->name ?? 'Administrador') : ucfirst($m->autor_tipo) }}
                                · {{ $m->created_at->diffForHumans() }}
                            </p>
                            <p class="text-sm whitespace-pre-line">{{ $m->contenido }}</p>
                        </div>
                    @empty
                        <p class="text-sm text-slate-400">Sin mensajes en el hilo.</p>
                    @endforelse
                </div>
                <div class="flex items-end gap-3">
                    <textarea wire:model="comentario" rows="2" placeholder="Comentario interno..." class="flex-1 border border-slate-200 dark:border-slate-700 dark:bg-slate-800 rounded-lg px-3 py-2 text-sm outline-none focus:border-brand-blue"></textarea>
                    <button wire:click="agregarComentario" class="text-[13.5px] font-semibold px-4 py-2.5 rounded-lg border border-slate-200 dark:border-slate-700 hover:bg-slate-50 dark:hover:bg-slate-800">Comentar</button>
                </div>
                @error('comentario') <span class="text-brand-red text-xs">{{ $message }}</span> @enderror
            </div>
        </div>
    </div>
</div>
