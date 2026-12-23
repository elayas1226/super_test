{{--
    Badge del estado de un pago, con:
      - tooltip (al pasar el mouse): las 3 fechas y quién hizo cada una;
      - popover (al hacer clic, solo con beta.pagos.estado y si está Pendiente o Facturado):
          Pendiente -> switches Facturado y Pagado, cada uno con su fecha.
          Facturado -> solo el switch Pagado.
        Reglas: Pagado no se enciende sin Facturado; la fecha de facturación no
        puede ser anterior a la de registro; la de pago, no anterior a la de
        facturación (al encender Pagado se copia la de facturación).
        Solo se elige el día: la hora es la del momento en que se guarda.
    Guardar manda el evento 'cambiar-estado-pago' al componente Pagos, que
    vuelve a validar todo en el servidor.

    Uso: <x-pago-estado :pago="$pago" :puede-cambiar="Gate::allows('beta.pagos.estado')" />
--}}
@props(['pago', 'puedeCambiar' => false])

@php
    $estado = $pago->estado;
    // Solo se cambia desde Pendiente o Facturado (Pagado y Anulado ya no cambian).
    $clicable = $puedeCambiar && in_array($estado, [\App\Models\Licencias\LicenciaPago::PENDIENTE, \App\Models\Licencias\LicenciaPago::FACTURADO], true);
    $minFacturado = $pago->fecha_pendiente->toDateString();
    $minPagado = $pago->fecha_facturado?->toDateString() ?? $minFacturado;
    $linea = $pago->lineaDeEstados();
@endphp

<div class="inline-block" x-data="{
    abierto: false,
    hover: false,
    yaFacturado: @js($estado === \App\Models\Licencias\LicenciaPago::FACTURADO),
    facturado: false,
    pagado: false,
    fFact: '',
    fPag: '',
    minFact: @js($minFacturado),
    minPagFact: @js($minPagado),
    get minPag() { return this.yaFacturado ? this.minPagFact : (this.fFact || this.minFact) },
    get puedePagar() { return this.yaFacturado || this.facturado },
    get valido() {
        const marcaFact = !this.yaFacturado && this.facturado;
        if (!marcaFact && !this.pagado) return false;
        if (marcaFact && (!this.fFact || this.fFact < this.minFact)) return false;
        if (this.pagado && (!this.fPag || this.fPag < this.minPag)) return false;
        return true;
    },
    abrir() {
        this.facturado = false; this.pagado = false; this.fFact = ''; this.fPag = '';
        this.abierto = true;
    },
    cambiarFacturado() {
        this.facturado = !this.facturado;
        if (!this.facturado) { this.pagado = false; this.fPag = ''; }
    },
    cambiarPagado() {
        if (!this.puedePagar) return;
        this.pagado = !this.pagado;
        this.fPag = this.pagado ? (this.yaFacturado ? this.minPagFact : this.fFact) : '';
    },
    alCambiarFFact() {
        if (this.pagado && this.fPag < this.fFact) this.fPag = this.fFact;
    },
    guardar() {
        if (!this.valido) return;
        Livewire.dispatch('cambiar-estado-pago', {
            id: {{ $pago->id }},
            facturado: !this.yaFacturado && this.facturado,
            fechaFacturado: this.fFact || null,
            pagado: this.pagado,
            fechaPagado: this.fPag || null,
        });
        this.abierto = false;
    },
}" x-on:keydown.escape.window="abierto = false">

    <button type="button" x-ref="badge" x-on:mouseenter="hover = true" x-on:mouseleave="hover = false"
        @if ($clicable) x-on:click="abierto ? abierto = false : abrir()" @else disabled @endif
        class="{{ $clicable ? 'cursor-pointer' : 'cursor-default' }}">
        <flux:badge size="sm" :color="\App\Models\Licencias\LicenciaPago::estadoColor($estado)">
            {{ \App\Models\Licencias\LicenciaPago::estadoTexto($estado) }}@if ($clicable) <span class="ms-0.5">▾</span>@endif
        </flux:badge>
    </button>

    {{-- Tooltip: las 3 fechas --}}
    <template x-teleport="body">
        <div x-show="hover && !abierto" x-anchor.bottom-start.offset.6="$refs.badge" style="display: none"
            class="z-50 rounded-lg bg-zinc-900 px-3 py-2 text-xs leading-relaxed text-zinc-50 shadow-lg dark:bg-zinc-700">
            <div class="mb-0.5 font-semibold">{{ \App\Models\Licencias\LicenciaPago::estadoTexto($estado) }}</div>
            @foreach ($linea as $paso)
                <div>
                    <span class="text-zinc-400">{{ $paso['etapa'] }}:</span>
                    @if ($paso['fecha'])
                        {{ $paso['fecha'] }}@if ($paso['quien']) · <em>{{ $paso['quien'] }}</em>@endif
                    @else
                        —
                    @endif
                </div>
            @endforeach
        </div>
    </template>

    {{-- Popover: cambiar estado --}}
    @if ($clicable)
        <template x-teleport="body">
            <div x-show="abierto" x-anchor.bottom-start.offset.6="$refs.badge" style="display: none"
                x-on:click.outside="if (! $refs.badge.contains($event.target)) abierto = false"
                class="z-50 w-72 rounded-xl border border-zinc-200 bg-white p-4 text-sm shadow-xl dark:border-zinc-600 dark:bg-zinc-800">
                <div class="font-semibold text-zinc-900 dark:text-zinc-100">Cambiar estado</div>
                <div class="mb-3 text-xs text-zinc-500">
                    @if ($estado === \App\Models\Licencias\LicenciaPago::FACTURADO)
                        Facturado el {{ $pago->fecha_facturado?->format('d/m/Y H:i') }}
                    @else
                        Pendiente desde {{ $pago->fecha_pendiente->format('d/m/Y H:i') }}
                    @endif
                </div>

                {{-- Facturado (solo si está Pendiente) --}}
                <template x-if="! yaFacturado">
                    <div class="mb-3">
                        <button type="button" x-on:click="cambiarFacturado()" class="flex w-full items-center gap-3 text-left">
                            <span class="relative inline-flex h-5 w-9 shrink-0 rounded-full transition"
                                x-bind:class="facturado ? 'bg-zinc-800 dark:bg-zinc-200' : 'bg-zinc-300 dark:bg-zinc-600'">
                                <span class="absolute top-0.5 size-4 rounded-full bg-white shadow transition-all dark:bg-zinc-900"
                                    x-bind:class="facturado ? 'left-[18px]' : 'left-0.5'"></span>
                            </span>
                            <span class="font-medium text-zinc-800 dark:text-zinc-200">Facturado</span>
                        </button>
                        <div x-show="facturado" class="mt-2 ps-12">
                            <input type="date" x-model="fFact" x-on:change="alCambiarFFact()" x-bind:min="minFact"
                                class="w-full rounded-lg border border-zinc-300 bg-white px-2 py-1.5 text-sm dark:border-zinc-600 dark:bg-zinc-900" />
                            <div class="mt-1 text-xs text-zinc-500" x-show="fFact && fFact < minFact">
                                No puede ser anterior al registro.</div>
                        </div>
                    </div>
                </template>

                {{-- Pagado: requiere Facturado --}}
                <div>
                    <button type="button" x-on:click="cambiarPagado()" x-bind:disabled="! puedePagar"
                        class="flex w-full items-center gap-3 text-left disabled:cursor-not-allowed">
                        <span class="relative inline-flex h-5 w-9 shrink-0 rounded-full transition"
                            x-bind:class="[pagado ? 'bg-zinc-800 dark:bg-zinc-200' : 'bg-zinc-300 dark:bg-zinc-600', puedePagar ? '' : 'opacity-40']">
                            <span class="absolute top-0.5 size-4 rounded-full bg-white shadow transition-all dark:bg-zinc-900"
                                x-bind:class="pagado ? 'left-[18px]' : 'left-0.5'"></span>
                        </span>
                        <span class="font-medium" x-bind:class="puedePagar ? 'text-zinc-800 dark:text-zinc-200' : 'text-zinc-400'">Pagado</span>
                    </button>
                    <div x-show="! puedePagar" class="mt-1 ps-12 text-xs text-zinc-500">Primero marca Facturado.</div>
                    <div x-show="pagado" class="mt-2 ps-12">
                        <input type="date" x-model="fPag" x-bind:min="minPag"
                            class="w-full rounded-lg border border-zinc-300 bg-white px-2 py-1.5 text-sm dark:border-zinc-600 dark:bg-zinc-900" />
                        <div class="mt-1 text-xs text-zinc-500" x-show="fPag && fPag < minPag">
                            No puede ser anterior a la facturación.</div>
                    </div>
                </div>

                <div class="mt-4 flex justify-end gap-2">
                    <flux:button size="sm" variant="ghost" x-on:click="abierto = false">Cancelar</flux:button>
                    <flux:button size="sm" variant="primary" x-on:click="guardar()" x-bind:disabled="! valido">Guardar
                    </flux:button>
                </div>
            </div>
        </template>
    @endif
</div>
