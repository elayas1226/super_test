{{--
    Celda "Vigencia" (la columna que toma el espacio sobrante):
      arriba: inicio · días que quedan · vencimiento
      abajo:  barra que SE VA LLENANDO a medida que se acerca el vencimiento,
              respecto a un periodo del plan (Mensual = 30 días, Anual = 365).
              Vacía = queda un periodo completo o más; llena = vence hoy o ya venció.
    Con 7 días o menos: naranja. Vencida: rojo, barra llena. Cancelada: gris, vacía.
--}}
@props(['inicio' => null, 'fin' => null, 'estado' => null, 'lapso' => 'M'])

@if ($inicio && $fin)
    @php
        $hoy = now()->startOfDay();
        $ini = $inicio->copy()->startOfDay();
        $ven = $fin->copy()->startOfDay();

        $periodo = $lapso === 'A' ? 365 : 30;
        // Se cuenta desde hoy, o desde el inicio si la licencia todavía no empieza.
        $desde = $ini->greaterThan($hoy) ? $ini : $hoy;
        $dias = (int) $hoy->diffInDays($ven, false);
        $restantes = (int) max(0, $desde->diffInDays($ven, false));
        $llenado = 100 - (int) max(0, min(100, round($restantes * 100 / $periodo)));
        $faltaInicio = (int) $hoy->diffInDays($ini, false);

        [$color, $texto] = match (true) {
            $estado === 'C' => ['#a1a1aa', 'Cancelada'],
            $dias < 0 => ['#ef4444', 'venció hace ' . abs($dias) . ' ' . (abs($dias) === 1 ? 'día' : 'días')],
            $dias === 0 => ['#f97316', 'vence hoy'],
            $dias <= 7 => ['#f97316', 'quedan ' . $dias . ' ' . ($dias === 1 ? 'día' : 'días')],
            default => ['#6366f1', 'quedan ' . $dias . ' días'],
        };
        if ($estado === 'C') {
            $llenado = 0;
        }
    @endphp

    <div class="flex min-w-[260px] flex-col gap-1.5">
        <div class="flex items-center justify-between gap-3 text-xs tabular-nums text-zinc-500 dark:text-zinc-400">
            <span>{{ $inicio->format('d/m/Y') }}</span>
            <span class="font-semibold" style="color: {{ $color }}">
                {{ $texto }}
                @if ($faltaInicio > 0 && $estado !== 'C')
                    <span class="font-normal text-zinc-400">· inicia en {{ $faltaInicio }} {{ $faltaInicio === 1 ? 'día' : 'días' }}</span>
                @endif
            </span>
            <span>{{ $fin->format('d/m/Y') }}</span>
        </div>
        <span class="relative block h-2 overflow-hidden rounded-full bg-zinc-200 dark:bg-zinc-700"
            title="Quedan {{ $restantes }} de {{ $periodo }} días del periodo">
            <span class="absolute inset-y-0 left-0 rounded-full" style="width: {{ $llenado }}%; background: {{ $color }}"></span>
        </span>
    </div>
@else
    <span class="text-zinc-400">—</span>
@endif
