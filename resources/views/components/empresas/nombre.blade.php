{{-- Celda "Empresa": nombre comercial y, debajo en gris, razón social · correo. --}}
@props(['nombre' => null, 'razon' => null, 'email' => null])

@php
    $detalle = collect([$razon, $email])->filter(fn($v) => filled($v))->implode(' · ');
@endphp

<div class="flex flex-col gap-0.5 whitespace-normal">
    <span class="font-medium">{{ $nombre ?: '—' }}</span>
    @if ($detalle !== '')
        <span class="text-xs text-zinc-500 dark:text-zinc-400">{{ $detalle }}</span>
    @endif
</div>
