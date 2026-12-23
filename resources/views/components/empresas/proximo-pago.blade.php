{{--
    Celda "Próximo pago": fecha en índigo y debajo cuánto falta.
    Con 7 días o menos pasa a naranja; vencido, a rojo.
--}}
@props(['fecha' => null])

@if ($fecha)
    @php
        $dias = (int) now()->startOfDay()->diffInDays($fecha->copy()->startOfDay(), false);

        [$color, $texto, $claseTexto] = match (true) {
            $dias < 0 => ['red', 'venció hace ' . abs($dias) . ' ' . (abs($dias) === 1 ? 'día' : 'días'), 'text-red-600 dark:text-red-400'],
            $dias === 0 => ['orange', 'vence hoy', 'text-orange-600 dark:text-orange-400'],
            $dias <= 7 => ['orange', 'en ' . $dias . ' ' . ($dias === 1 ? 'día' : 'días'), 'text-orange-600 dark:text-orange-400'],
            default => ['indigo', 'en ' . $dias . ' días', 'text-zinc-500 dark:text-zinc-400'],
        };
    @endphp

    <div class="flex flex-col items-start gap-1">
        <flux:badge size="sm" :color="$color">{{ $fecha->format('d/m/Y') }}</flux:badge>
        <span class="text-xs {{ $claseTexto }}">{{ $texto }}</span>
    </div>
@else
    <span class="text-zinc-400">—</span>
@endif
