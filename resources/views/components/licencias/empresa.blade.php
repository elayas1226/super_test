{{-- Celda "Empresa" de Licencias: nombre y, debajo en gris, código · país de la empresa. --}}
@props(['nombre' => null, 'codigo' => null, 'pais' => null])

@php
    $detalle = collect([$codigo, $pais])->filter(fn($v) => filled($v))->implode(' · ');
@endphp

<div class="flex flex-col gap-0.5 whitespace-normal">
    <span class="font-medium">{{ $nombre ?: '—' }}</span>
    @if ($detalle !== '')
        <span class="text-xs whitespace-nowrap text-zinc-500 dark:text-zinc-400">{{ $detalle }}</span>
    @endif
</div>
