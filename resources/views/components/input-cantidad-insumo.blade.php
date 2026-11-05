@props([
    'wireModel', 'fraccionable' => false, 'paso' => 0.25, 'unidad' => null,
    'unidadAlterna' => null, 'factorAlterna' => null,
    'disponible' => null, 'resetKey' => null, 'placeholder' => 'Cant.',
])

{{--
    Convención: toda cantidad de insumo de OT usa <x-input-cantidad-insumo> en
    vez de un <input type="number" step="0.01"> plano.

    1) Unidad con "unidad alterna" configurada (Metro→Centímetro,
       Kilogramo→Gramo — columna unidades_medida.unidad_alterna_id/
       factor_alterna): un selector [unidad grande | unidad chica] + un
       número en la escala elegida. Evita pedir "0.25 kg" o "0.30 m", que no
       es como se piensa en el taller; se pide "250 g" o "30 cm" directo. El
       campo numérico usa x-model (Alpine es el único dueño de lo que se
       escribe ahí); NUNCA usar :value + @input en el mismo campo — eso crea
       un bucle donde Alpine reescribe el valor mientras el navegador aún
       procesa la tecla, duplicando dígitos (bug real, visto 2026-11-05: "5"
       se convertía en "10"). `real` (@entangle, igual que el input de
       dinero del sistema) solo se escribe desde `sync()`, nunca al revés
       mientras se escribe.
    2) Si no, pero es fraccionable (Galón, Litro, Libra — columna
       unidades_medida.paso): un desplegable con valores ya combinados
       ("2 ¾ gal" en vez de pedir "2" + "¾" por separado), limitado a lo
       disponible en inventario. El paso de cada unidad define su propia
       escala; si es un octavo/cuarto/tercio/medio exacto se muestra como
       fracción con glifo, cualquier otro paso cae a decimal.
    3) Si no es ninguno de los anteriores (und, caja, par, rollo, g, oz): un
       entero simple.

    El valor real que llega a Livewire (wire:model) siempre es el decimal de
    2 cifras, igual al cast 'cantidad' => 'decimal:2' de
    DetalleOtInsumo/SolicitudInsumoOt.
--}}
@if ($factorAlterna)
    @php $factor = (float) $factorAlterna; @endphp
    <div
        x-data="{
            real: @entangle($wireModel),
            modo: 'base',
            factor: {{ $factor }},
            valor: 0,
            sync() {
                const base = this.modo === 'alt' ? (this.valor / this.factor) : this.valor;
                this.real = (Math.round(base * 100) / 100).toFixed(2);
            },
            cambiarModo(nuevo) {
                if (nuevo === this.modo) return;
                const base = this.modo === 'alt' ? (this.valor / this.factor) : this.valor;
                this.valor = nuevo === 'alt' ? Math.round(base * this.factor * 100) / 100 : Math.round(base * 100) / 100;
                this.modo = nuevo;
            },
         }"
        x-init="valor = real ? Number(real) : 0"
        class="flex gap-1"
    >
        <select class="shrink-0 w-[4.5rem] border border-slate-200 dark:border-slate-700 dark:bg-slate-800 rounded-lg px-1.5 py-2 text-xs outline-none focus:border-brand-blue"
                :value="modo" @change="cambiarModo($event.target.value)">
            <option value="base">{{ $unidad }}</option>
            <option value="alt">{{ $unidadAlterna }}</option>
        </select>
        <input type="number" :step="modo === 'alt' ? 1 : 0.01" :min="modo === 'alt' ? 1 : 0.01"
               placeholder="{{ $placeholder }}" x-model.number="valor" @input="sync()"
               class="w-full border border-slate-200 dark:border-slate-700 dark:bg-slate-800 rounded-lg px-3 py-2 outline-none focus:border-brand-blue">
    </div>
@elseif ($fraccionable)
    @php
        $paso = (float) $paso > 0 ? round((float) $paso, 3) : 0.25;
        $limite = $disponible !== null && (float) $disponible > 0 ? (float) $disponible : 20;
        $opciones = [];
        for ($valor = $paso; $valor <= $limite + 0.001; $valor += $paso) {
            $opciones[] = round($valor, 2);
        }
        // Glifos de fracción por denominador: solo para los denominadores
        // comunes que tienen un carácter unicode legible. Cualquier otro
        // paso (ej. 0.1) cae al formato decimal.
        $glifosPorDenominador = [
            2 => [1 => '½'],
            3 => [1 => '⅓', 2 => '⅔'],
            4 => [1 => '¼', 2 => '½', 3 => '¾'],
            8 => [1 => '⅛', 2 => '¼', 3 => '⅜', 4 => '½', 5 => '⅝', 6 => '¾', 7 => '⅞'],
        ];
        $denominador = null;
        if ($paso > 0 && $paso < 1) {
            $candidato = round(1 / $paso);
            if (abs(1 / $paso - $candidato) < 0.01 && isset($glifosPorDenominador[(int) $candidato])) {
                $denominador = (int) $candidato;
            }
        }
        $etiqueta = function (float $v) use ($glifosPorDenominador, $denominador, $unidad) {
            $entero = (int) floor($v + 0.0001);
            if ($denominador) {
                $numerador = (int) round(($v - $entero) * $denominador);
                $frac = $numerador > 0 ? ($glifosPorDenominador[$denominador][$numerador] ?? '') : '';
                $texto = trim(($entero > 0 ? $entero : '').' '.$frac) ?: '0';
            } else {
                $texto = rtrim(rtrim(number_format($v, 2), '0'), '.');
            }

            return $unidad ? $texto.' '.$unidad : $texto;
        };
    @endphp
    <x-select {{ $attributes->merge(['wire:model' => $wireModel]) }} :reset-key="$resetKey" :placeholder="$placeholder">
        @foreach ($opciones as $valor)
            <option value="{{ number_format($valor, 2, '.', '') }}">{{ $etiqueta($valor) }}</option>
        @endforeach
    </x-select>
@else
    <input type="number" min="1" step="1" placeholder="{{ $placeholder }}"
           {{ $attributes->merge(['wire:model' => $wireModel, 'class' => 'w-full border border-slate-200 dark:border-slate-700 dark:bg-slate-800 rounded-lg px-3 py-2 outline-none focus:border-brand-blue']) }}>
@endif
