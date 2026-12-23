<div>
    <x-reportes-titulo actual="reportes" />

    {{-- Filtros --}}
    <div class="tarjeta relative mb-6">
        {{-- Aviso de carga en la esquina (absoluto: no empuja los filtros al aparecer) --}}
        <div wire:loading.delay.flex wire:target="desde,hasta,empresa_id" class="absolute right-4 top-2 items-center gap-2 text-xs text-zinc-500">
            <flux:icon.loading class="size-4" /> Actualizando…
        </div>

        <div class="grid grid-cols-1 sm:grid-cols-4 gap-4 items-end">
            <flux:input type="date" label="Desde" wire:model.live="desde" />
            <flux:input type="date" label="Hasta" wire:model.live="hasta" />

            <x-select-buscador wire:model.live="empresa_id" label="Empresa" buscar-placeholder="Buscar empresa..."
                :opciones="[['value' => null, 'label' => 'Todas las empresas'], ...$empresas->map(fn($e) => ['value' => $e->id, 'label' => $e->razon_social])->all()]" />

            @can('beta.reportes.export')
                <div class="flex gap-2">
                    <flux:button wire:click="exportarExcel" icon="table-cells" variant="primary" class="w-full">
                        Excel
                    </flux:button>
                    <flux:button wire:click="exportarPdf" icon="document-arrow-down" variant="filled" class="w-full">
                        PDF
                    </flux:button>
                </div>
            @endcan
        </div>
    </div>

    {{-- Resultados: se atenúan mientras se recalculan, para que se note que el filtro hizo algo --}}
    <div wire:loading.class="pointer-events-none opacity-50" wire:target="desde,hasta,empresa_id" class="transition-opacity">

    {{-- Indicadores: azul marino neutro; ámbar solo para lo que pide atención (por vencer) --}}
    <div class="mb-6 grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-3">
        @can('beta.reportes.montos')
            <div class="kpi" data-tono="neutro">
                <span class="kpi-icono"><flux:icon.banknotes class="size-6" /></span>
                <span class="kpi-texto">
                    <span class="kpi-etiqueta">Facturado en el rango</span>
                    <span class="kpi-valor">${{ number_format($this->kpis['total_facturado'], 2) }}</span>
                </span>
            </div>
        @endcan

        <div class="kpi" data-tono="neutro">
            <span class="kpi-icono"><flux:icon.credit-card class="size-6" /></span>
            <span class="kpi-texto">
                <span class="kpi-etiqueta">Pagos en el rango</span>
                <span class="kpi-valor">{{ $this->kpis['cantidad_pagos'] }}</span>
            </span>
        </div>

        <div class="kpi" data-tono="neutro">
            <span class="kpi-icono"><flux:icon.clipboard-document-list class="size-6" /></span>
            <span class="kpi-texto">
                <span class="kpi-etiqueta">Licencias activas hoy</span>
                <span class="kpi-valor">{{ $this->kpis['licencias_activas'] }}</span>
            </span>
        </div>

        <div class="kpi" data-tono="ambar">
            <span class="kpi-icono"><flux:icon.clock class="size-6" /></span>
            <span class="kpi-texto">
                <span class="kpi-etiqueta">Por vencer en 15 días</span>
                <span class="kpi-valor">{{ $this->kpis['por_vencer_15'] }}</span>
            </span>
        </div>

        <div class="kpi" data-tono="neutro">
            <span class="kpi-icono"><flux:icon.building-office class="size-6" /></span>
            <span class="kpi-texto">
                <span class="kpi-etiqueta">Empresas activas</span>
                <span class="kpi-valor">{{ $this->kpis['empresas_activas'] }}</span>
            </span>
        </div>
    </div>

    {{-- La evolución mes a mes vive en "Ingresos por mes"; aquí solo quién y qué se vendió en el rango --}}
    @can('beta.decisiones.index')
        @can('beta.reportes.montos')
            <a href="{{ route('decisiones', ['tab' => 'mensual']) }}" wire:navigate
                class="tarjeta mb-6 flex items-center justify-between gap-4 !py-3 text-sm hover:border-zinc-300 dark:hover:border-zinc-600">
                <span class="flex items-center gap-3">
                    <flux:icon.chart-bar class="size-5 text-zinc-500" />
                    <span>¿Quieres ver cómo evolucionan los ingresos mes a mes?</span>
                </span>
                <span class="font-semibold text-accent-content">Ver ingresos por mes →</span>
            </a>
        @endcan
    @endcan

    <div class="grid grid-cols-1 gap-6 lg:grid-cols-2">
        {{-- Top empresas --}}
        <div class="tarjeta">
            <flux:heading size="sm" class="mb-3">Top empresas por facturación</flux:heading>

            <div class="divide-y divide-zinc-200 dark:divide-zinc-700">
                @forelse ($this->facturacionPorEmpresa as $fila)
                    <div class="flex justify-between py-2 text-sm">
                        <span>{{ $fila->nombre_comercial }}</span>
                        <span class="flex gap-3">
                            <span class="text-zinc-500">{{ $fila->cantidad }} pago(s)</span>
                            @can('beta.reportes.montos')
                                <span class="font-semibold tabular-nums">${{ number_format($fila->total, 2) }}</span>
                            @endcan
                        </span>
                    </div>
                @empty
                    <flux:text class="text-zinc-500 py-2">Sin pagos en este rango.</flux:text>
                @endforelse
            </div>
        </div>

        {{-- Facturación por plan (producto) --}}
        <div class="tarjeta">
            <flux:heading size="sm" class="mb-3">Facturación por plan</flux:heading>

            <div class="divide-y divide-zinc-200 dark:divide-zinc-700">
                @forelse ($this->facturacionPorPlan as $fila)
                    <div class="flex justify-between py-2 text-sm">
                        <span>{{ $fila->plan }}</span>
                        <span class="flex gap-3">
                            <span class="text-zinc-500">{{ $fila->cantidad }} pago(s)</span>
                            @can('beta.reportes.montos')
                                <span class="font-semibold tabular-nums">${{ number_format($fila->total, 2) }}</span>
                            @endcan
                        </span>
                    </div>
                @empty
                    <flux:text class="text-zinc-500 py-2">Sin pagos en este rango.</flux:text>
                @endforelse
            </div>
        </div>
    </div>
    </div>

    <flux:toast />
</div>
