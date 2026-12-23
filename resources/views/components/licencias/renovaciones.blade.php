{{-- Celda "Renovaciones": "Renovada ×N" o un guion si nunca se renovó. --}}
@props(['veces' => 0])

@if ((int) $veces > 0)
    <flux:badge size="sm" color="violet">Renovada ×{{ (int) $veces }}</flux:badge>
@else
    <span class="text-zinc-400">—</span>
@endif
