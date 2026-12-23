@php
    $totales = [];
    foreach ($etiquetas as $i => $e) {
        $totales[$i] = array_sum(array_map(fn($s) => (float) ($s['valores'][$i] ?? 0), $series));
    }
    $maximo = max([0, ...$totales]);
    $colorDe = function ($s, $i) {
        $c = is_array($s['color']) ? $s['color'][$i] ?? 'marca' : $s['color'];

        return ['marca' => '#1e3a8a', 'marca-suave' => '#a5b4d4'][$c] ?? $c;
    };
@endphp

<table class="barras">
    @foreach ($etiquetas as $i => $etiqueta)
        <tr>
            <td class="etq">{{ $etiqueta }}</td>
            <td class="pista">
                @if ($maximo > 0 && $totales[$i] > 0)
                    <table cellspacing="0" cellpadding="0" style="width: {{ max(1, round($totales[$i] / $maximo * 100, 1)) }}%;">
                        <tr>
                            @foreach ($series as $s)
                                @php($v = (float) ($s['valores'][$i] ?? 0))
                                @if ($v > 0)
                                    <td class="seg" style="width: {{ round($v / $totales[$i] * 100, 1) }}%; background: {{ $colorDe($s, $i) }};"></td>
                                @endif
                            @endforeach
                        </tr>
                    </table>
                @endif
            </td>
            <td class="val">{{ \App\Livewire\Decisiones\Decisiones::fmt($totales[$i], $formato) }}</td>
        </tr>
    @endforeach
</table>

@if (count($series) > 1)
    <div class="leyenda">
        @foreach ($series as $s)
            <span style="background: {{ $colorDe($s, 0) }};"></span>{{ $s['nombre'] }}
        @endforeach
    </div>
@endif
