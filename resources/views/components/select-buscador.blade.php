{{--
    Select con buscador (y badge opcional por opción). Pensado para usarse en todo el proyecto
    en lugar de <flux:select> cuando la lista es larga o se quiere mostrar un estado.

    Uso:
        <x-select-buscador wire:model.live="empresa_id" label="Empresa"
            placeholder="Selecciona una empresa..." buscar-placeholder="Buscar empresa..."
            :opciones="$opcionesEmpresas" :disabled="(bool) $licencia_id" />

    Cada opción:
        ['value' => 5, 'label' => 'Delizia Helados']                                   // sin badge
        ['value' => 5, 'label' => 'Delizia Helados', 'badge' => 'Demo', 'color' => 'blue'] // con badge
    'color' es un color de <flux:badge> (blue, amber, green, red, zinc, violet, ...). Si no se indica, zinc.
    'detalle' (opcional): texto gris a la derecha. Ej.: ['label' => 'Starter', 'badge' => 'Mensual', 'color' => 'teal', 'detalle' => 'Primario']
    El buscador también busca en el badge y en el detalle ("anual" encuentra todos los planes anuales).
    Opción "vacía" (para filtros tipo "Todas las empresas"): ['value' => null, 'label' => 'Todas las empresas'].
    Si existe, se muestra cuando no hay nada elegido (en lugar del placeholder).
    Listas cortas (2 o 3 opciones): :buscar="false" para no mostrar el buscador.

    Props:
        label, placeholder, opciones, disabled, buscar (true = muestra el buscador),
        buscar-placeholder, vacio (texto cuando no hay coincidencias), description.

    Cómo funciona:
        - Las opciones se dibujan en el servidor (Blade), por eso pueden llevar <flux:badge>.
          Alpine solo abre/cierra, filtra lo que se escribe y guarda el valor elegido.
        - x-modelable + wire:model: el valor elegido se sincroniza con la propiedad de Livewire,
          igual que un select normal (.live, .blur, etc. funcionan).
        - El buscador ignora mayúsculas y acentos ("energia" encuentra "Energía").
        - Teclado: ↑ ↓ para moverse, Enter para elegir, Esc para cerrar.
--}}
@props([
    'label' => null,
    'placeholder' => 'Selecciona una opción...',
    'opciones' => [],
    'disabled' => false,
    'buscar' => true,
    'buscarPlaceholder' => 'Buscar...',
    'vacio' => 'Sin resultados',
    'description' => null,
])

@php
    $modelo = $attributes->wire('model')->value();
    $idCampo = $attributes->get('id') ?? 'sb-' . md5((string) $modelo);
    // Texto en el que busca el buscador: nombre + badge + detalle.
    $buscable = fn($o) => trim(implode(' ', [(string) $o['label'], (string) ($o['badge'] ?? ''), (string) ($o['detalle'] ?? '')]));
    $etiquetas = array_map($buscable, $opciones);
    // ¿Hay una opción "vacía" (value null o '', p. ej. "Todas las empresas")? Entonces el
    // placeholder no hace falta: esa opción se muestra cuando no hay nada elegido.
    $hayVacia = collect($opciones)->contains(fn($o) => (string) ($o['value'] ?? '') === '');
@endphp

{{-- min-w-0 + columna minmax(0,1fr): un texto largo (p. ej. el nombre de una empresa) se corta con "…"
     en vez de ensanchar el campo y salirse de su columna. --}}
<flux:field class="min-w-0" style="grid-template-columns: minmax(0, 1fr)">
    @if ($label)
        <flux:label for="{{ $idCampo }}">{{ $label }}</flux:label>
    @endif

    <div x-data="{
        abierto: false,
        valor: null,
        texto: '',
        activo: -1,
        clave(v) {
            return v === null || v === undefined ? '' : String(v);
        },
        normalizar(t) {
            return String(t ?? '').normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase().trim();
        },
        coincide(etiqueta) {
            return this.texto === '' || this.normalizar(etiqueta).includes(this.normalizar(this.texto));
        },
        visibles() {
            return [...this.$refs.lista.querySelectorAll('[data-opcion]')].filter(el => el.offsetParent !== null);
        },
        abrir() {
            if (this.abierto) return;
            this.abierto = true;
            this.texto = '';
            this.$nextTick(() => {
                const lista = this.visibles();
                this.activo = Math.max(lista.findIndex(el => el.dataset.valor === this.clave(this.valor)), 0);
                this.$refs.buscador?.focus();
                this.marcar();
            });
        },
        cerrar() {
            this.abierto = false;
            this.activo = -1;
        },
        elegir(v) {
            this.valor = v;
            this.cerrar();
            this.$refs.boton.focus();
        },
        mover(paso) {
            if (!this.abierto) return this.abrir();
            const lista = this.visibles();
            if (lista.length === 0) return;
            this.activo = (this.activo + paso + lista.length) % lista.length;
            this.marcar();
        },
        confirmar() {
            const el = this.visibles()[this.activo];
            if (el) el.click();
        },
        marcar() {
            this.visibles().forEach((el, i) => el.toggleAttribute('data-activo', i === this.activo));
            this.visibles()[this.activo]?.scrollIntoView({ block: 'nearest' });
        },
    }" x-modelable="valor" {{ $attributes->whereStartsWith('wire:model') }}
        x-on:keydown.escape.stop="cerrar()" x-on:click.outside="cerrar()" class="relative min-w-0">

        {{-- Campo visible: muestra la opción elegida (con su badge) o el placeholder --}}
        <button type="button" id="{{ $idCampo }}" x-ref="boton" @disabled($disabled)
            x-on:click="abierto ? cerrar() : abrir()" x-on:keydown.down.prevent="mover(1)"
            x-on:keydown.up.prevent="mover(-1)" x-bind:aria-expanded="abierto" aria-haspopup="listbox"
            class="flex w-full items-center justify-between gap-2 rounded-lg border border-zinc-200 border-b-zinc-300/80 bg-white px-3 h-10 text-left text-base sm:text-sm text-zinc-700 shadow-xs
                   focus:outline-none focus:ring-2 focus:ring-zinc-400/40 disabled:cursor-default disabled:opacity-75 disabled:shadow-none
                   dark:border-white/10 dark:bg-white/10 dark:text-zinc-300">
            <span class="flex min-w-0 flex-1 items-center justify-between gap-2">
                @unless ($hayVacia)
                    <span x-show="clave(valor) === ''" class="truncate text-zinc-400">{{ $placeholder }}</span>
                @endunless

                @foreach ($opciones as $opcion)
                    <span x-show="clave(valor) === @js((string) ($opcion['value'] ?? ''))" style="display: none"
                        class="flex min-w-0 flex-1 items-center justify-between gap-2">
                        <span class="flex min-w-0 items-center gap-2">
                            <span class="truncate">{{ $opcion['label'] }}</span>
                            @if (! empty($opcion['badge']))
                                <flux:badge size="sm" :color="$opcion['color'] ?? 'zinc'" class="shrink-0">
                                    {{ $opcion['badge'] }}</flux:badge>
                            @endif
                        </span>
                        @if (! empty($opcion['detalle']))
                            <span class="shrink-0 text-xs text-zinc-400">{{ $opcion['detalle'] }}</span>
                        @endif
                    </span>
                @endforeach
            </span>

            <flux:icon.chevron-up-down class="size-4 shrink-0 text-zinc-400" />
        </button>

        {{-- Lista desplegable --}}
        <div x-show="abierto" x-transition.opacity.duration.100ms style="display: none"
            class="absolute z-50 mt-1 w-full overflow-hidden rounded-lg border border-zinc-200 bg-white shadow-lg dark:border-zinc-600 dark:bg-zinc-700">

            @if ($buscar)
                <div class="flex items-center gap-2 border-b border-zinc-200 px-3 dark:border-zinc-600">
                    <flux:icon.magnifying-glass class="size-4 shrink-0 text-zinc-400" />
                    <input type="text" x-ref="buscador" x-model="texto" placeholder="{{ $buscarPlaceholder }}"
                        x-on:input="activo = 0; $nextTick(() => marcar())" x-on:keydown.down.prevent="mover(1)"
                        x-on:keydown.up.prevent="mover(-1)" x-on:keydown.enter.prevent="confirmar()"
                        class="h-10 w-full border-0 bg-transparent p-0 text-sm text-zinc-700 placeholder-zinc-400 focus:outline-none focus:ring-0 dark:text-zinc-200" />
                </div>
            @endif

            <ul x-ref="lista" role="listbox" class="max-h-64 overflow-y-auto py-1">
                @forelse ($opciones as $opcion)
                    <li data-opcion data-valor="{{ (string) ($opcion['value'] ?? '') }}" role="option"
                        x-show="coincide(@js($buscable($opcion)))" x-on:click="elegir(@js($opcion['value']))"
                        x-bind:aria-selected="clave(valor) === @js((string) ($opcion['value'] ?? ''))"
                        x-bind:class="clave(valor) === @js((string) ($opcion['value'] ?? '')) ? 'font-medium text-zinc-900 dark:text-white' : ''"
                        class="flex cursor-pointer items-center justify-between gap-3 px-3 py-2 text-sm text-zinc-700 hover:bg-zinc-100
                               data-[activo]:bg-zinc-100 dark:text-zinc-300 dark:hover:bg-zinc-600 dark:data-[activo]:bg-zinc-600">
                        <span class="flex min-w-0 items-center gap-2">
                            <span class="w-4 shrink-0">
                                <flux:icon.check x-show="clave(valor) === @js((string) ($opcion['value'] ?? ''))"
                                    class="size-4 text-zinc-500" />
                            </span>
                            <span class="truncate">{{ $opcion['label'] }}</span>
                            @if (! empty($opcion['badge']))
                                <flux:badge size="sm" :color="$opcion['color'] ?? 'zinc'" class="shrink-0">
                                    {{ $opcion['badge'] }}</flux:badge>
                            @endif
                        </span>
                        @if (! empty($opcion['detalle']))
                            <span class="shrink-0 text-xs text-zinc-500 dark:text-zinc-400">{{ $opcion['detalle'] }}</span>
                        @endif
                    </li>
                @empty
                    <li class="px-3 py-2 text-sm text-zinc-400">{{ $vacio }}</li>
                @endforelse

                @if (count($opciones) > 0)
                    <li x-show="! @js($etiquetas).some(e => coincide(e))" style="display: none"
                        class="px-3 py-2 text-sm text-zinc-400">{{ $vacio }}</li>
                @endif
            </ul>
        </div>
    </div>

    @if ($description)
        <flux:description>{{ $description }}</flux:description>
    @endif

    @if ($modelo)
        <flux:error :name="$modelo" />
    @endif
</flux:field>
