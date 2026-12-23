{{-- Celda "Registrado": fecha de alta de la licencia. --}}
@props(['fecha' => null])

@if ($fecha)
    <span class="text-sm tabular-nums">{{ $fecha->format('d/m/Y') }}</span>
@else
    <span class="text-zinc-400">—</span>
@endif
