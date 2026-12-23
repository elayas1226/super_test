{{-- Celda "Plan": nombre del plan y su periodo (badge Mensual / Anual). --}}
@props(['nombre' => null, 'lapso' => null])

@if ($nombre)
    <div class="flex flex-col items-start gap-1">
        <span class="font-medium">{{ $nombre }}</span>
        <x-badge-periodo :lapso="$lapso" />
    </div>
@else
    <span class="text-zinc-400">—</span>
@endif
