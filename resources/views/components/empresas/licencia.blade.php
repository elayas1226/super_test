{{--
    Celda "Licencia": "Con licencia" (celeste) y debajo el código de la licencia activa.
    Sin licencia: solo "Sin licencia". Demo: "Demo hasta …" o "Demo vencida".
--}}
@props(['codigo' => null, 'conLicencia' => false, 'demoHasta' => null])

@if ($demoHasta)
    @if ($demoHasta->isPast())
        <flux:badge size="sm" color="rose">Demo vencida</flux:badge>
    @else
        <flux:badge size="sm" color="violet">Demo hasta {{ $demoHasta->format('d/m/Y') }}</flux:badge>
    @endif
@elseif ($conLicencia || $codigo)
    <div class="flex flex-col items-start gap-1">
        <flux:badge size="sm" color="sky">Con licencia</flux:badge>
        @if ($codigo)
            <span class="text-xs font-semibold tracking-wide text-zinc-500 dark:text-zinc-400">{{ $codigo }}</span>
        @endif
    </div>
@else
    <flux:badge size="sm" color="zinc">Sin licencia</flux:badge>
@endif
