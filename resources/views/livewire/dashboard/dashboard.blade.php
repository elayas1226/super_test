{{-- wire:poll.60s: el panel se refresca solo cada minuto, para que refleje lo que hizo el cron sin recargar --}}
<div wire:poll.60s class="flex flex-col gap-4">
    {{--
        Chart.js (gratis, licencia MIT). @assets lo carga UNA sola vez por página. Usa la copia local si existe
        (public/vendor/chartjs/chart.umd.min.js, sirve sin internet); si no, la baja de jsDelivr.
        dibujarFacturacion() dibuja las barras apiladas Pagado / Facturado / Pendiente.
    --}}
    @assets
        <script
            src="{{ file_exists(public_path('vendor/chartjs/chart.umd.min.js')) ? asset('vendor/chartjs/chart.umd.min.js') : 'https://cdn.jsdelivr.net/npm/chart.js@4' }}"
            defer></script>
        <script>
            window.dibujarFacturacion = function(canvas, cfg, intentos) {
                intentos = intentos || 0;

                // Chart.js puede tardar un instante en estar listo: reintenta cada 50 ms (máx. ~10 s).
                if (typeof window.Chart === 'undefined') {
                    if (intentos > 200) {
                        canvas.parentElement.textContent = 'No se pudo cargar la librería de gráficos.';
                        return;
                    }
                    return setTimeout(function() {
                        window.dibujarFacturacion(canvas, cfg, intentos + 1);
                    }, 50);
                }

                // Si Livewire ya reemplazó este nodo, o ya tiene gráfico, no hace nada.
                if (!canvas.isConnected || window.Chart.getChart(canvas)) {
                    return;
                }

                var oscuro = document.documentElement.classList.contains('dark');
                var texto = oscuro ? '#94a3b8' : '#64748b';
                var rejilla = oscuro ? 'rgba(255,255,255,0.07)' : 'rgba(15,31,61,0.06)';
                var dinero = function(n) {
                    return '$' + Number(n).toLocaleString('en-US', {
                        minimumFractionDigits: 2,
                        maximumFractionDigits: 2
                    });
                };
                var serie = function(nombre, datos, color) {
                    return {
                        label: nombre,
                        data: datos,
                        backgroundColor: color,
                        borderRadius: 4,
                        borderSkipped: false,
                        maxBarThickness: 44,
                        stack: 'total'
                    };
                };

                new window.Chart(canvas, {
                    type: 'bar',
                    data: {
                        labels: cfg.etiquetas,
                        datasets: [
                            serie('Pagado', cfg.pagado, oscuro ? '#93b4f5' : '#1e2f5c'),
                            serie('Facturado', cfg.facturado, '#60a5fa'),
                            serie('Pendiente', cfg.pendiente, '#fbbf24')
                        ]
                    },
                    options: {
                        responsive: true,
                        maintainAspectRatio: false,
                        interaction: {
                            mode: 'index',
                            intersect: false
                        },
                        plugins: {
                            legend: {
                                display: false
                            },
                            tooltip: {
                                filter: function(c) {
                                    return c.parsed.y > 0;
                                },
                                callbacks: {
                                    label: function(c) {
                                        return ' ' + c.dataset.label + ': ' + dinero(c.parsed.y);
                                    },
                                    footer: function(items) {
                                        var total = items.reduce(function(s, c) {
                                            return s + c.parsed.y;
                                        }, 0);
                                        return total > 0 ? 'Total: ' + dinero(total) : '';
                                    }
                                }
                            }
                        },
                        scales: {
                            x: {
                                stacked: true,
                                ticks: {
                                    color: texto
                                },
                                grid: {
                                    display: false
                                }
                            },
                            y: {
                                stacked: true,
                                beginAtZero: true,
                                ticks: {
                                    color: texto,
                                    maxTicksLimit: 6,
                                    callback: function(v) {
                                        return v >= 1000 ? '$' + (v / 1000) + 'k' : '$' + v;
                                    }
                                },
                                grid: {
                                    color: rejilla
                                },
                                border: {
                                    display: false
                                }
                            }
                        }
                    }
                });
            };
        </script>
    @endassets

    @php
        $dinero = fn($n) => '$' . number_format((float) $n, 2);

        // Mini gráfico de línea (SVG) para los indicadores.
        $sparkline = function (array $valores, string $color) {
            $w = 96;
            $h = 30;
            $n = count($valores);
            if ($n < 2) {
                return '';
            }
            $max = max(max($valores), 1);
            $puntos = collect($valores)
                ->map(fn($v, $i) => round(($i * $w) / ($n - 1), 1) . ',' . round($h - 2 - ($v / $max) * ($h - 4), 1))
                ->implode(' ');

            return '<svg width="' . $w . '" height="' . $h . '" viewBox="0 0 ' . $w . ' ' . $h . '" class="flex-none" aria-hidden="true">'
                . '<polyline points="' . $puntos . '" fill="none" stroke="' . $color . '" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg>';
        };

        // Tonos de "Requiere atención", la agenda y los chips.
        $tonos = [
            'rojo' => 'bg-red-100 text-red-700 dark:bg-red-500/15 dark:text-red-300',
            'naranja' => 'bg-orange-100 text-orange-700 dark:bg-orange-500/15 dark:text-orange-300',
            'ambar' => 'bg-amber-100 text-amber-700 dark:bg-amber-500/15 dark:text-amber-300',
            'azul' => 'bg-blue-100 text-blue-700 dark:bg-blue-500/15 dark:text-blue-300',
            'verde' => 'bg-green-100 text-green-700 dark:bg-green-500/15 dark:text-green-300',
            'violeta' => 'bg-violet-100 text-violet-700 dark:bg-violet-500/15 dark:text-violet-300',
        ];

        $etiquetasEstado = [
            'V' => ['Vigentes', '#22c55e'],
            'X' => ['Por vencer', '#f59e0b'],
            'N' => ['Vencidas', '#ef4444'],
            'P' => ['En proceso', '#3b82f6'],
            'C' => ['Canceladas', '#a1a1aa'],
        ];
        $totalLicencias = array_sum($estados);

        $periodos = ['mes' => 'Este mes', 'trimestre' => 'Trimestre', 'anio' => 'Año'];
    @endphp

    {{-- ===== 1. Saludo, filtro de periodo y acciones rápidas ===== --}}
    <section class="flex flex-wrap items-center justify-between gap-4 px-1">
        <div class="min-w-0">
            <h1 class="m-0 text-2xl font-bold tracking-tight text-[var(--t-texto-fuerte)]">{{ $saludo }}</h1>
            <p class="mt-0.5 text-sm text-[var(--t-muted)]">{{ $fechaHoy }} · así va el negocio {{ $textoPeriodo }}</p>
        </div>

        <div class="flex flex-wrap items-center gap-2">
            @if ($verMontos)
                <div class="flex rounded-lg border border-[var(--t-borde)] bg-[var(--t-tarjeta)] p-0.5 text-sm">
                    @foreach ($periodos as $clave => $texto)
                        <button type="button" wire:click="$set('periodo', '{{ $clave }}')" @class([
                            'rounded-md px-3 py-1.5 transition',
                            'bg-[#1e2f5c] font-semibold text-white dark:bg-blue-500' => $periodo === $clave,
                            'text-[var(--t-muted)] hover:text-[var(--t-texto-fuerte)]' => $periodo !== $clave,
                        ])>{{ $texto }}</button>
                    @endforeach
                </div>
            @endif

            @if ($puedeCrearPago)
                <flux:button href="{{ route('pagos', ['nuevo' => 1]) }}" wire:navigate icon="plus">Registrar pago</flux:button>
            @endif
            @if ($puedeCrearLicencia)
                <flux:button href="{{ route('licencias', ['nuevo' => 1]) }}" wire:navigate icon="plus" variant="primary">Nueva licencia</flux:button>
            @endif
        </div>
    </section>

    @if (!$hayAlgo)
        <flux:text class="tarjeta text-zinc-500">
            Todavía no tienes permisos para ver información en este panel. Pídele a un administrador que te los asigne.
        </flux:text>
    @else
        {{-- ===== 2. Indicadores: blancos y compactos; el color solo cuando hay algo que mirar ===== --}}
        <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-5">
            @if ($kpiIngresos)
                <a href="{{ route('reportes') }}" wire:navigate class="tarjeta dash-kpi">
                    <span class="dash-kpi-cabeza">
                        <span class="dash-kpi-etiqueta">Ingresos · {{ $periodos[$periodo] === 'Este mes' ? 'mes' : mb_strtolower($periodos[$periodo]) }}</span>
                        @if ($kpiIngresos['variacion'] !== null)
                            <span @class([
                                'dash-chip',
                                'bg-green-100 text-green-700 dark:bg-green-500/15 dark:text-green-300' => $kpiIngresos['variacion'] >= 0,
                                'bg-red-100 text-red-700 dark:bg-red-500/15 dark:text-red-300' => $kpiIngresos['variacion'] < 0,
                            ])>
                                {{ $kpiIngresos['variacion'] >= 0 ? '▲' : '▼' }} {{ abs($kpiIngresos['variacion']) }}% {{ $kpiIngresos['vs'] }}
                            </span>
                        @endif
                    </span>
                    <span class="dash-kpi-fila">
                        <span class="dash-kpi-valor">{{ $dinero($kpiIngresos['total']) }}</span>
                        {!! $sparkline($kpiIngresos['serie'], '#22c55e') !!}
                    </span>
                    <span class="dash-kpi-nota">{{ $kpiIngresos['nota'] }}</span>
                </a>
            @endif

            @if ($kpiCobrar)
                @php $hayCobro = $kpiCobrar['total'] > 0; @endphp
                <a href="{{ $verPagos ? route('pagos') : route('reportes') }}" wire:navigate
                    class="tarjeta dash-kpi {{ $hayCobro ? 'dash-kpi-alerta' : '' }}">
                    <span class="dash-kpi-cabeza">
                        <span class="dash-kpi-etiqueta">Por cobrar</span>
                        @if ($kpiCobrar['pendientes'] > 0)
                            <span class="dash-chip {{ $tonos['ambar'] }}">{{ $kpiCobrar['pendientes'] }} {{ $kpiCobrar['pendientes'] === 1 ? 'pendiente' : 'pendientes' }}</span>
                        @endif
                    </span>
                    <span class="dash-kpi-valor {{ $hayCobro ? 'text-amber-700 dark:text-amber-300' : '' }}">{{ $dinero($kpiCobrar['total']) }}</span>
                    <span class="dash-kpi-nota">{{ $hayCobro ? $kpiCobrar['nota'] : 'Todo cobrado' }}</span>
                </a>
            @endif

            @if ($kpiLicencias)
                <a href="{{ route('licencias') }}" wire:navigate class="tarjeta dash-kpi">
                    <span class="dash-kpi-cabeza"><span class="dash-kpi-etiqueta">Licencias activas</span></span>
                    <span class="dash-kpi-fila">
                        <span class="dash-kpi-valor">{{ $kpiLicencias['total'] }}</span>
                        {!! $sparkline($kpiLicencias['serie'], '#1e2f5c') !!}
                    </span>
                    <span class="dash-kpi-nota">{{ $kpiLicencias['nota'] }}</span>
                </a>
            @endif

            @if ($kpiVencer)
                @php
                    $riesgo = $kpiVencer['urgentes'] > 0 || $kpiVencer['vencidas'] > 0;
                    $atento = !$riesgo && $kpiVencer['total'] > 0;
                @endphp
                <a href="{{ route('licencias') }}" wire:navigate
                    class="tarjeta dash-kpi {{ $riesgo ? 'dash-kpi-peligro' : ($atento ? 'dash-kpi-alerta' : '') }}">
                    <span class="dash-kpi-cabeza">
                        <span class="dash-kpi-etiqueta">Por vencer · 15 días</span>
                        @if (!$riesgo && !$atento)
                            <span class="dash-chip {{ $tonos['verde'] }}">Todo al día</span>
                        @endif
                    </span>
                    <span @class([
                        'dash-kpi-valor',
                        'text-red-600 dark:text-red-300' => $riesgo,
                        'text-amber-700 dark:text-amber-300' => $atento,
                        'text-green-700 dark:text-green-300' => !$riesgo && !$atento,
                    ])>{{ $kpiVencer['total'] }}</span>
                    <span class="dash-kpi-nota">{{ $kpiVencer['nota'] }}</span>
                </a>
            @endif

            @if ($kpiUsuarios)
                <a href="{{ route('licencias') }}" wire:navigate class="tarjeta dash-kpi">
                    <span class="dash-kpi-cabeza"><span class="dash-kpi-etiqueta">Uso de usuarios</span></span>
                    <span class="dash-kpi-fila">
                        <span class="dash-kpi-valor">{{ $kpiUsuarios['registrados'] }} / {{ $kpiUsuarios['contratados'] }}</span>
                        <span class="block h-2 w-24 flex-none overflow-hidden rounded-full bg-zinc-200 dark:bg-zinc-700">
                            <span class="block h-full rounded-full"
                                style="width: {{ min(100, $kpiUsuarios['porcentaje']) }}%; background: {{ $kpiUsuarios['color'] }}"></span>
                        </span>
                    </span>
                    <span class="dash-kpi-nota">{{ $kpiUsuarios['nota'] }}</span>
                </a>
            @endif
        </div>

        {{-- ===== 3. Requiere atención + licencias por estado ===== --}}
        <div class="grid grid-cols-1 gap-4 lg:grid-cols-3">
            <div class="tarjeta {{ $verLicencias ? 'lg:col-span-2' : 'lg:col-span-3' }}">
                <div class="mb-1 flex items-center justify-between">
                    <flux:heading size="lg">Requiere atención</flux:heading>
                    @if (count($atencion))
                        <span class="dash-chip bg-red-500 text-white">{{ count($atencion) }}</span>
                    @endif
                </div>

                @forelse ($atencion as $item)
                    <div class="flex items-center gap-3 border-t border-[var(--t-borde)] py-3">
                        <span class="grid size-9 flex-none place-items-center rounded-lg {{ $tonos[$item['tono']] }}">
                            <flux:icon :icon="$item['icono']" variant="mini" class="size-5" />
                        </span>
                        <span class="min-w-0 flex-1">
                            <span class="block truncate text-sm font-semibold text-[var(--t-texto-fuerte)]">{{ $item['titulo'] }}</span>
                            <span class="block truncate text-xs text-[var(--t-muted)]">{{ $item['detalle'] }}</span>
                        </span>
                        <flux:button size="sm" href="{{ $item['url'] }}" wire:navigate>{{ $item['accion'] }}</flux:button>
                    </div>
                @empty
                    <div class="flex items-center gap-3 py-6 text-sm text-[var(--t-muted)]">
                        <span class="grid size-9 place-items-center rounded-lg {{ $tonos['verde'] }}">
                            <flux:icon.check variant="mini" class="size-5" />
                        </span>
                        Nada pendiente: no hay vencimientos, cobros ni límites que revisar.
                    </div>
                @endforelse
            </div>

            @if ($verLicencias)
                <div class="tarjeta">
                    <flux:heading size="lg" class="mb-3">Licencias por estado</flux:heading>

                    @if ($totalLicencias === 0)
                        <flux:text class="text-zinc-500">Todavía no hay licencias registradas.</flux:text>
                    @else
                        <div class="flex h-3.5 gap-0.5 overflow-hidden rounded-full">
                            @foreach ($etiquetasEstado as $codigo => [$texto, $color])
                                @if ($estados[$codigo] > 0)
                                    <span style="flex: {{ $estados[$codigo] }}; background: {{ $color }}"
                                        title="{{ $texto }}: {{ $estados[$codigo] }}"></span>
                                @endif
                            @endforeach
                        </div>

                        <div class="mt-3 flex flex-col gap-2 text-sm">
                            @foreach ($etiquetasEstado as $codigo => [$texto, $color])
                                <div @class([
                                    'flex items-center gap-2',
                                    'text-[var(--t-texto-fuerte)]' => $estados[$codigo] > 0,
                                    'text-[var(--t-muted)]' => $estados[$codigo] === 0,
                                ])>
                                    <span class="size-2.5 rounded-sm" style="background: {{ $color }}"></span>
                                    <span class="flex-1">{{ $texto }}</span>
                                    <span class="font-semibold tabular-nums">{{ $estados[$codigo] }}</span>
                                </div>
                            @endforeach
                        </div>

                        @if (count($porPlan))
                            <div class="mt-4 border-t border-[var(--t-borde)] pt-3">
                                <flux:heading size="sm" class="mb-2">Activas por plan</flux:heading>
                                <div class="flex flex-col gap-2 text-sm">
                                    @foreach ($porPlan as $plan)
                                        <div class="flex items-center gap-2">
                                            <span class="flex min-w-0 flex-1 items-center gap-2">
                                                <span class="truncate">{{ $plan['nombre'] }}</span>
                                                @if ($plan['lapso'])
                                                    <x-badge-periodo :lapso="$plan['lapso']" />
                                                @endif
                                            </span>
                                            <span class="font-semibold tabular-nums">{{ $plan['total'] }}</span>
                                        </div>
                                    @endforeach
                                </div>
                            </div>
                        @endif
                    @endif
                </div>
            @endif
        </div>

        {{-- ===== 4. Facturación apilada + top empresas ===== --}}
        @if ($verMontos)
            <div class="grid grid-cols-1 gap-4 lg:grid-cols-3">
                <div class="tarjeta lg:col-span-2">
                    <div class="flex flex-wrap items-start justify-between gap-3">
                        <div>
                            <flux:heading size="lg">Facturación</flux:heading>
                            <div class="mt-1 flex flex-wrap items-baseline gap-x-3 gap-y-1">
                                <span class="text-2xl font-bold tabular-nums text-[var(--t-texto-fuerte)]">{{ $dinero($resumenFacturacion['cobrado']) }}</span>
                                <span class="text-xs text-[var(--t-muted)]">
                                    cobrado en {{ $resumenFacturacion['anio'] }}
                                    @if ($resumenFacturacion['porCobrar'] > 0)
                                        · + {{ $dinero($resumenFacturacion['porCobrar']) }} por cobrar
                                    @endif
                                    · MRR {{ $dinero($resumenFacturacion['mrr']) }}
                                </span>
                            </div>
                        </div>
                        <div class="flex gap-1.5 text-xs">
                            @foreach ([6, 12] as $n)
                                <button type="button" wire:click="$set('meses', {{ $n }})" @class([
                                    'rounded-md px-2.5 py-1 transition',
                                    'bg-blue-50 font-semibold text-[#1e2f5c] dark:bg-blue-500/15 dark:text-blue-200' => $meses === $n,
                                    'border border-[var(--t-borde)] text-[var(--t-muted)] hover:text-[var(--t-texto-fuerte)]' => $meses !== $n,
                                ])>{{ $n }} meses</button>
                            @endforeach
                        </div>
                    </div>

                    <div class="mb-2 mt-3 flex flex-wrap gap-4 text-xs text-[var(--t-muted)]">
                        <span class="inline-flex items-center gap-1.5"><span class="size-2.5 rounded-sm bg-[#1e2f5c] dark:bg-[#93b4f5]"></span>Pagado</span>
                        <span class="inline-flex items-center gap-1.5"><span class="size-2.5 rounded-sm bg-[#60a5fa]"></span>Facturado</span>
                        <span class="inline-flex items-center gap-1.5"><span class="size-2.5 rounded-sm bg-[#fbbf24]"></span>Pendiente</span>
                    </div>

                    @php
                        $cfgFacturacion = [
                            'etiquetas' => collect($facturacion)->pluck('etiqueta')->all(),
                            'pagado' => collect($facturacion)->pluck('pagado')->all(),
                            'facturado' => collect($facturacion)->pluck('facturado')->all(),
                            'pendiente' => collect($facturacion)->pluck('pendiente')->all(),
                        ];
                    @endphp

                    {{-- wire:key con hash de los datos: si cambian, Livewire reemplaza el bloque y se dibuja uno nuevo --}}
                    <div wire:key="grafico-facturacion-{{ md5(json_encode($cfgFacturacion)) }}" class="relative h-64">
                        <div wire:ignore class="h-full">
                            <canvas x-init="(function r() { window.dibujarFacturacion ? window.dibujarFacturacion($el, @js($cfgFacturacion)) : setTimeout(r, 50) })()"></canvas>
                        </div>
                    </div>
                </div>

                <div class="tarjeta flex flex-col">
                    <div class="mb-2 flex items-center justify-between">
                        <flux:heading size="lg">Top empresas por ingresos</flux:heading>
                        <a href="{{ route('reportes') }}" wire:navigate
                            class="text-xs font-semibold text-accent-content hover:underline">Ver reportes →</a>
                    </div>

                    @forelse ($topEmpresas as $i => $e)
                        <div class="flex flex-col gap-1.5 border-t border-[var(--t-borde)] py-2.5">
                            <div class="flex items-center gap-2.5 text-sm">
                                <span
                                    class="grid size-5 flex-none place-items-center rounded-full text-[11px] font-bold {{ $i === 0 ? 'bg-amber-500 text-white' : 'bg-zinc-200 text-zinc-600 dark:bg-zinc-700 dark:text-zinc-300' }}">
                                    {{ $i + 1 }}
                                </span>
                                <span class="min-w-0 flex-1 truncate font-semibold">{{ $e['empresa'] }}</span>
                                <span class="font-semibold tabular-nums">{{ $dinero($e['total']) }}</span>
                                <span class="w-9 text-right text-xs tabular-nums text-[var(--t-muted)]">{{ $e['porcentaje'] }}%</span>
                            </div>
                            <span class="ml-7.5 block h-1.5 overflow-hidden rounded-full bg-zinc-100 dark:bg-zinc-700">
                                <span class="block h-full rounded-full {{ $i === 0 ? 'bg-[#1e2f5c] dark:bg-blue-300' : 'bg-blue-400/80' }}"
                                    style="width: {{ $e['ancho'] }}%"></span>
                            </span>
                        </div>
                    @empty
                        <flux:text class="text-sm text-zinc-500">Todavía no hay pagos registrados.</flux:text>
                    @endforelse

                    @if (count($topEmpresas))
                        <div class="mt-3 grid grid-cols-2 gap-3">
                            <div class="rounded-lg bg-zinc-50 p-3 dark:bg-white/5">
                                <div class="text-xs text-[var(--t-muted)]">Ingreso promedio por empresa</div>
                                <div class="mt-1 text-lg font-bold tabular-nums">{{ $dinero($metricasTop['promedio']) }}</div>
                            </div>
                            <div class="rounded-lg bg-zinc-50 p-3 dark:bg-white/5">
                                <div class="text-xs text-[var(--t-muted)]">Ingreso por usuario / mes</div>
                                <div class="mt-1 text-lg font-bold tabular-nums">{{ $dinero($metricasTop['porUsuario']) }}</div>
                            </div>
                        </div>
                        @if ($metricasTop['concentracion'])
                            <div class="mt-3 flex items-center gap-2 rounded-lg bg-amber-50 px-3 py-2 text-xs text-amber-700 dark:bg-amber-500/10 dark:text-amber-300">
                                <flux:icon.exclamation-triangle variant="micro" class="size-4 flex-none" />
                                Concentración: {{ $metricasTop['concentracion'] }}
                            </div>
                        @endif
                    @endif
                </div>
            </div>
        @endif

        {{-- ===== 5. Agenda de 30 días + actividad reciente ===== --}}
        @if ($verLicencias || $verEmpresas || $verPagos)
            <div class="grid grid-cols-1 gap-4 lg:grid-cols-2">
                @if ($verLicencias || $verEmpresas)
                    <div class="tarjeta">
                        <div class="mb-1 flex items-center justify-between">
                            <flux:heading size="lg">Próximos 30 días</flux:heading>
                            <span class="text-xs text-[var(--t-muted)]">vencimientos y fin de demos</span>
                        </div>

                        @forelse ($agenda as $a)
                            <div class="flex items-center gap-3 border-t border-[var(--t-borde)] py-2.5">
                                <span class="w-11 flex-none rounded-lg bg-zinc-100 py-1 text-center dark:bg-white/5">
                                    <span class="block text-base font-bold leading-tight">{{ $a['fecha']->format('d') }}</span>
                                    <span class="block text-[10px] uppercase text-[var(--t-muted)]">{{ $a['fecha']->locale('es')->translatedFormat('M') }}</span>
                                </span>
                                <span class="min-w-0 flex-1">
                                    <span class="block truncate text-sm font-semibold">{{ $a['titulo'] }}</span>
                                    <span class="block truncate text-xs text-[var(--t-muted)]">{{ $a['detalle'] }}</span>
                                </span>
                                <span class="dash-chip {{ $tonos[$a['tono']] }}">{{ $a['chip'] }}</span>
                            </div>
                        @empty
                            <div class="flex items-center gap-2 py-6 text-sm text-[var(--t-muted)]">
                                <flux:icon.check-circle variant="mini" class="size-5 text-green-500" />
                                Sin vencimientos ni fin de demos en los próximos 30 días.
                            </div>
                        @endforelse
                    </div>
                @endif

                <div class="tarjeta {{ $verLicencias || $verEmpresas ? '' : 'lg:col-span-2' }}">
                    <flux:heading size="lg" class="mb-1">Actividad reciente</flux:heading>

                    @forelse ($actividad as $a)
                        <div class="flex gap-3 border-t border-[var(--t-borde)] py-2.5">
                            <span class="mt-1.5 size-2 flex-none rounded-full" style="background: {{ $a['color'] }}"></span>
                            <span class="min-w-0 flex-1">
                                <span class="block text-sm">{!! $a['html'] !!}</span>
                                <span class="block truncate text-xs text-[var(--t-muted)]">{{ $a['detalle'] }}</span>
                            </span>
                            <span class="flex-none text-xs text-[var(--t-muted)]"
                                title="{{ $a['fecha']->format('d/m/Y H:i') }}">{{ $a['fecha']->locale('es')->diffForHumans(short: true) }}</span>
                        </div>
                    @empty
                        <flux:text class="py-6 text-sm text-zinc-500">Todavía no hay movimientos.</flux:text>
                    @endforelse
                </div>
            </div>
        @endif
    @endif
</div>
