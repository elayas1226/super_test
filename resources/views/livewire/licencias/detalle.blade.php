{{--
    Detalle desplegable de cada fila de la tabla de licencias (PowerGrid::detail()).
    PowerGrid le pasa $row como un objeto plano (stdClass) con los campos de la fila, no el
    modelo: por eso aquí se carga la licencia con lo que hace falta. Cuatro tarjetas:
      1. Vigencia        2. Costos por periodo        3. Usuarios contratados        4. Pagos
    y debajo las observaciones. Montos, descuento, observaciones y pagos respetan los mismos
    permisos que el formulario y la tabla.
--}}
@php
    $licencia = \App\Models\Licencias\Licencias::with(['plan', 'vendedor', 'detalleUsuarios.tipoUsuario'])
        ->withCount(['pagos as renovaciones_count' => fn($q) => $q->whereNotNull('fecha_vencimiento_anterior')])
        ->find($row->id);

    $verPrecios = Gate::allows('beta.licenses.precios.ver');
    $verMonto = Gate::allows('beta.licenses.monto.ver');
    $verDescuento = Gate::allows('beta.licenses.descuento.ver');
    $verObservaciones = Gate::allows('beta.licenses.observaciones.ver');
    $verPagos = Gate::allows('beta.pagos.index');

    // Usuarios registrados: activos del CMMS de su empresa, sin el usuario soporte.* (misma regla que la tabla).
    $registrados = $licencia
        ? \Illuminate\Support\Facades\DB::table('users')
            ->where('empresa_id', $licencia->empresa_id)
            ->where('active', 1)
            ->where('username', 'not like', 'soporte.%')
            ->count()
        : 0;

    $tipos = ($licencia?->detalleUsuarios ?? collect())
        ->filter(fn($d) => $d->cantidad > 0)
        ->sortBy(fn($d) => $d->tipoUsuario?->codigo)
        ->values();

    $contratados = (int) $tipos->sum('cantidad');
    $subtotalUsuarios = (float) $tipos->sum(fn($d) => $d->cantidad * (float) $d->precio_unitario_aplicado);

    // Avance del periodo actual
    if ($licencia) {
        $ini = $licencia->fecha_inicio->copy()->startOfDay();
        $ven = $licencia->fecha_vencimiento->copy()->startOfDay();
        $total = max(1, (int) $ini->diffInDays($ven));
        $pasados = (int) max(0, min($total, $ini->diffInDays(now()->startOfDay(), false)));
        $dias = (int) now()->startOfDay()->diffInDays($ven, false);
    }

    // Pagos (sin anulados: el modelo los excluye)
    if ($licencia && $verPagos) {
        $ultimoPago = $licencia->pagos()->orderByDesc('id')->first();
        $porEstado = $licencia->pagos()->selectRaw('estado, COUNT(*) as n')->groupBy('estado')->pluck('n', 'estado');
    }
@endphp

@if (! $licencia)
    <div class="px-4 py-3 text-sm text-zinc-500">No se encontró la licencia.</div>
@else
    <div class="flex flex-col gap-3 bg-zinc-50 px-1 py-3 dark:bg-zinc-800/40">
        <div class="grid grid-cols-1 gap-3 md:grid-cols-2 xl:grid-cols-4">

            {{-- 1. Vigencia --}}
            <div class="flex min-w-0 flex-col gap-3 rounded-xl border border-zinc-200 bg-white p-4 dark:border-zinc-700 dark:bg-zinc-900">
                <span class="text-sm font-bold text-zinc-700 dark:text-zinc-200">Vigencia</span>
                <div class="flex flex-col gap-1.5">
                    <div class="flex flex-wrap items-center justify-between gap-2 text-sm">
                        <span class="font-semibold tabular-nums">{{ $licencia->fecha_inicio->format('d/m/Y') }} → {{ $licencia->fecha_vencimiento->format('d/m/Y') }}</span>
                        @if ($licencia->estado === 'C')
                            <span class="font-semibold text-zinc-500">Cancelada</span>
                        @elseif ($dias < 0)
                            <span class="font-semibold text-red-600 dark:text-red-400">venció hace {{ abs($dias) }} {{ abs($dias) === 1 ? 'día' : 'días' }}</span>
                        @elseif ($dias <= 7)
                            <span class="font-semibold text-orange-600 dark:text-orange-400">{{ $dias === 0 ? 'vence hoy' : 'quedan ' . $dias . ' ' . ($dias === 1 ? 'día' : 'días') }}</span>
                        @else
                            <span class="font-semibold text-indigo-600 dark:text-indigo-400">quedan {{ $dias }} días</span>
                        @endif
                    </div>
                    <span class="block h-1.5 overflow-hidden rounded-full bg-zinc-200 dark:bg-zinc-700">
                        <span class="block h-full"
                            style="width: {{ $dias < 0 ? 100 : (int) round($pasados * 100 / $total) }}%; background: {{ $dias < 0 ? '#ef4444' : ($dias <= 7 ? '#f97316' : '#6366f1') }}"></span>
                    </span>
                    <span class="text-xs text-zinc-500 dark:text-zinc-400">Periodo actual: día {{ $pasados }} de {{ $total }}</span>
                </div>
                <div class="grid grid-cols-2 gap-x-4 gap-y-3">
                    <div class="flex min-w-0 flex-col items-start gap-1">
                        <span class="text-xs text-zinc-500 dark:text-zinc-400">Periodicidad</span>
                        <x-badge-periodo :lapso="$licencia->periodicidad" />
                    </div>
                    <div class="flex min-w-0 flex-col gap-0.5">
                        <span class="text-xs text-zinc-500 dark:text-zinc-400">Renovaciones</span>
                        <span class="text-sm font-medium">{{ $licencia->renovaciones_count ? 'Renovada ×' . $licencia->renovaciones_count : 'Ninguna' }}</span>
                    </div>
                    <div class="flex min-w-0 flex-col gap-0.5">
                        <span class="text-xs text-zinc-500 dark:text-zinc-400">Registrada el</span>
                        <span class="text-sm font-medium tabular-nums">{{ $licencia->created_at?->format('d/m/Y H:i') ?? '—' }}</span>
                    </div>
                    <div class="flex min-w-0 flex-col gap-0.5">
                        <span class="text-xs text-zinc-500 dark:text-zinc-400">Registrada por</span>
                        <span class="truncate text-sm font-medium">{{ $licencia->vendedor?->name ?? '—' }}</span>
                    </div>
                </div>
            </div>

            {{-- 2. Costos por periodo --}}
            <div class="flex min-w-0 flex-col gap-3 rounded-xl border border-zinc-200 bg-white p-4 dark:border-zinc-700 dark:bg-zinc-900">
                <span class="text-sm font-bold text-zinc-700 dark:text-zinc-200">Costos por periodo</span>
                @if ($verPrecios || $verMonto || $verDescuento)
                    <div class="flex flex-col gap-2 text-sm">
                        @if ($verPrecios)
                            <div class="flex justify-between gap-2">
                                <span>Plan {{ $licencia->plan?->nombre }} <span class="text-xs text-zinc-500">(precio pactado)</span></span>
                                <span class="tabular-nums">${{ number_format((float) $licencia->monto_plan_aplicado, 2) }}</span>
                            </div>
                            <div class="flex justify-between gap-2">
                                <span>Usuarios ({{ $contratados }})</span>
                                <span class="tabular-nums">${{ number_format($subtotalUsuarios, 2) }}</span>
                            </div>
                        @endif
                        @if ($verDescuento)
                            <div class="flex justify-between gap-2">
                                <span>Descuento</span>
                                <span class="tabular-nums">−${{ number_format((float) $licencia->descuento, 2) }}</span>
                            </div>
                        @endif
                        @if ($verMonto)
                            <div class="flex justify-between gap-2 border-t border-zinc-100 pt-2 font-bold dark:border-zinc-700">
                                <span>Monto por periodo</span>
                                <span class="tabular-nums">${{ number_format((float) $licencia->monto, 2) }}</span>
                            </div>
                        @endif
                        @if ($verPrecios)
                            <div class="flex items-center justify-between gap-2 rounded-lg bg-zinc-50 px-2.5 py-2 dark:bg-zinc-800">
                                <span>Implementación</span>
                                @if ((float) $licencia->implementacion > 0)
                                    <span class="inline-flex items-center gap-1.5">
                                        <span class="font-semibold tabular-nums">${{ number_format((float) $licencia->implementacion, 2) }}</span>
                                        <flux:badge size="sm" color="sky">{{ $licencia->implementacion_unica ? 'una vez' : 'cada pago' }}</flux:badge>
                                    </span>
                                @else
                                    <span class="text-zinc-400">—</span>
                                @endif
                            </div>
                        @endif
                    </div>
                @else
                    <span class="text-sm text-zinc-500">No tienes permiso para ver los montos.</span>
                @endif
            </div>

            {{-- 3. Usuarios contratados --}}
            <div class="flex min-w-0 flex-col gap-3 rounded-xl border border-zinc-200 bg-white p-4 dark:border-zinc-700 dark:bg-zinc-900">
                <span class="text-sm font-bold text-zinc-700 dark:text-zinc-200">Usuarios contratados</span>
                @if ($tipos->isEmpty())
                    <span class="text-sm text-zinc-500">Sin usuarios contratados.</span>
                @else
                    <div class="flex flex-col gap-2.5">
                        @foreach ($tipos as $d)
                            <div class="flex items-center gap-2.5 text-sm">
                                <span class="rounded bg-zinc-100 px-1.5 py-0.5 text-[11px] font-bold text-zinc-500 dark:bg-zinc-800">{{ $d->tipoUsuario?->codigo ?? '—' }}</span>
                                <span class="flex min-w-0 flex-1 flex-col">
                                    <span class="truncate">{{ $d->tipoUsuario?->nombre ?? 'Tipo eliminado' }}</span>
                                    @if ($verPrecios)
                                        <span class="text-xs text-zinc-500">{{ $d->cantidad }} × ${{ number_format((float) $d->precio_unitario_aplicado, 2) }}</span>
                                    @endif
                                </span>
                                <span class="font-semibold tabular-nums">
                                    {{ $verPrecios ? '$' . number_format($d->cantidad * (float) $d->precio_unitario_aplicado, 2) : $d->cantidad }}
                                </span>
                            </div>
                        @endforeach
                    </div>
                @endif
                <div class="mt-auto flex items-center justify-between gap-3 border-t border-zinc-100 pt-3 dark:border-zinc-700">
                    <span class="text-sm font-semibold">Registrados / contratados</span>
                    <x-empresas.usuarios :registrados="$registrados" :contratados="$contratados" />
                </div>
            </div>

            {{-- 4. Pagos --}}
            <div class="flex min-w-0 flex-col gap-3 rounded-xl border border-zinc-200 bg-white p-4 dark:border-zinc-700 dark:bg-zinc-900">
                <span class="text-sm font-bold text-zinc-700 dark:text-zinc-200">Pagos</span>
                @if (! $verPagos)
                    <span class="text-sm text-zinc-500">No tienes permiso para ver los pagos.</span>
                @elseif (! $ultimoPago)
                    <span class="text-sm text-zinc-500">Todavía no tiene pagos registrados.</span>
                @else
                    <div class="flex flex-wrap items-center justify-between gap-2 text-sm">
                        <span><span class="font-semibold">{{ $ultimoPago->codigo }}</span> · {{ $ultimoPago->tipo_texto }} · {{ $ultimoPago->fecha_pendiente->format('d/m/Y') }}</span>
                        <flux:badge size="sm" :color="\App\Models\Licencias\LicenciaPago::estadoColor($ultimoPago->estado)">
                            {{ \App\Models\Licencias\LicenciaPago::estadoTexto($ultimoPago->estado) }}</flux:badge>
                    </div>
                    <div class="grid grid-cols-3 gap-2">
                        @foreach (['P' => 'Pendientes', 'F' => 'Facturados', 'C' => 'Pagados'] as $codigo => $etiqueta)
                            <div class="flex flex-col gap-0.5">
                                <span class="text-xs text-zinc-500 dark:text-zinc-400">{{ $etiqueta }}</span>
                                <span class="text-sm font-medium tabular-nums">{{ (int) ($porEstado[$codigo] ?? 0) }}</span>
                            </div>
                        @endforeach
                    </div>
                @endif
                @if ($verPagos)
                    {{-- Evento global: lo recibe Licencias (#[On('ver-pagos-licencia')]), que abre el modal del historial.
                         Un wire:click a un método no sirve: el detalle no corre dentro del componente de la tabla. --}}
                    <button type="button" x-on:click="Livewire.dispatch('ver-pagos-licencia', { id: {{ $licencia->id }} })"
                        class="mt-auto self-start text-sm font-semibold text-indigo-600 hover:underline dark:text-indigo-400">
                        Ver historial de pagos →
                    </button>
                @endif
            </div>
        </div>

        {{-- Observaciones, a todo el ancho --}}
        @if ($verObservaciones)
            <div class="flex flex-col gap-1 rounded-xl border border-zinc-200 bg-white px-4 py-3 text-sm sm:flex-row sm:gap-3 dark:border-zinc-700 dark:bg-zinc-900">
                <span class="font-bold whitespace-nowrap text-zinc-700 dark:text-zinc-200">Observaciones</span>
                <span class="whitespace-pre-line">{{ filled($licencia->observaciones) ? $licencia->observaciones : '—' }}</span>
            </div>
        @endif
    </div>
@endif
