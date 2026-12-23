{{-- Badge del periodo de un plan: <x-badge-periodo :lapso="$plan->lapso" />. Colores en Plan::PERIODOS. --}}
@props(['lapso' => null])

<flux:badge size="sm" :color="\App\Models\Plan\Plan::periodoColor($lapso)" {{ $attributes }}>
    {{ \App\Models\Plan\Plan::periodoTexto($lapso) }}
</flux:badge>
