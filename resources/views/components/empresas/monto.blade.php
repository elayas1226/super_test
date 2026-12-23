{{-- Celda "Monto": lo que paga la licencia activa por periodo. --}}
@props(['monto' => null, 'periodicidad' => null])

@if ($monto !== null)
    <div class="flex flex-col">
        <span class="font-medium tabular-nums">${{ number_format((float) $monto, 2) }}</span>
        <span class="text-xs text-zinc-500 dark:text-zinc-400">por {{ $periodicidad === 'A' ? 'año' : 'mes' }}</span>
    </div>
@else
    <span class="text-zinc-400">—</span>
@endif
