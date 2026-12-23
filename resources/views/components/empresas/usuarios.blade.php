{{--
    Celda "Usuarios": registrados / contratados, con la barra de llenado debajo.
      verde = le queda cupo · ámbar = cupo lleno · rojo = excedido.
    Sin usuarios contratados (sin licencia activa): "N / —" en gris, sin barra.
--}}
@props(['registrados' => 0, 'contratados' => 0])

@php
    $registrados = (int) $registrados;
    $contratados = (int) $contratados;

    [$color, $barra] = match (true) {
        $contratados <= 0 => ['zinc', '#a1a1aa'],
        $registrados > $contratados => ['red', '#ef4444'],
        $registrados === $contratados => ['amber', '#f59e0b'],
        default => ['green', '#22c55e'],
    };

    $porcentaje = $contratados > 0 ? min(100, (int) round($registrados * 100 / $contratados)) : 0;
@endphp

@if ($contratados > 0)
    <div class="inline-flex flex-col items-stretch gap-1.5" title="{{ $registrados }} registrados de {{ $contratados }} contratados">
        <flux:badge size="sm" :color="$color" class="justify-center tabular-nums font-semibold!">
            {{ $registrados }} / {{ $contratados }}</flux:badge>
        <span class="block h-[5px] overflow-hidden rounded-full bg-zinc-200 dark:bg-zinc-700">
            <span class="block h-full" style="width: {{ $porcentaje }}%; background: {{ $barra }}"></span>
        </span>
    </div>
@else
    <span class="text-sm tabular-nums text-zinc-500 dark:text-zinc-400"
        title="{{ $registrados }} registrados, sin licencia activa">{{ $registrados }} / —</span>
@endif
