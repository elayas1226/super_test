@extends('pdf.layout')

@section('titulo', $rep['titulo'])

@section('periodo')
    @if ($rep['tab'] === 'riesgo')
        Licencias que vencen en los próximos {{ $horizonte }} días
    @elseif ($rep['tab'] === 'mensual')
        Periodo: {{ \Illuminate\Support\Str::ucfirst(\Carbon\Carbon::parse($desde)->translatedFormat('F Y')) }} a {{ \Carbon\Carbon::parse($hasta)->translatedFormat('F Y') }}
    @elseif ($usaRango)
        Periodo: del {{ \Carbon\Carbon::parse($desde)->format('d/m/Y') }} al {{ \Carbon\Carbon::parse($hasta)->format('d/m/Y') }}
    @else
        Foto al {{ now()->format('d/m/Y') }}
    @endif
@endsection

@section('contenido')
    @if (count($rep['kpis']))
        <h2>Indicadores clave</h2>
        <table class="kpis">
            <tr>
                @foreach ($rep['kpis'] as $k)
                    <td class="{{ $k['tono'] }}" style="width: {{ round(100 / count($rep['kpis']), 2) }}%;">
                        <div class="etiqueta">{{ $k['etiqueta'] }}</div>
                        <div class="valor">{{ $k['valor'] }}</div>
                    </td>
                @endforeach
            </tr>
        </table>
    @endif

    @php($g = $rep['grafico'])
    @if ($g && count($g['etiquetas']) && $g['tipo'] === 'bar')
        <div class="bloque">
            <h2>{{ $g['titulo'] }}</h2>
            @include('pdf.barras', ['etiquetas' => $g['etiquetas'], 'series' => $g['series'], 'formato' => $g['formato']])
        </div>
    @endif

    <h2>Detalle</h2>
    <table class="datos">
        <thead>
            <tr>
                @foreach ($rep['columnas'] as $c)
                    <th class="{{ in_array($c['tipo'], ['num', 'dinero', 'pct']) ? 'num' : '' }}">{{ $c['etiqueta'] }}</th>
                @endforeach
            </tr>
        </thead>
        <tbody>
            @forelse ($rep['filas'] as $fila)
                <tr>
                    @foreach ($rep['columnas'] as $c)
                        @php($v = $fila[$c['k']] ?? null)
                        <td class="{{ in_array($c['tipo'], ['num', 'dinero', 'pct']) ? 'num' : '' }}">
                            @if ($c['tipo'] === 'badge' && is_array($v))
                                <span class="badge badge-{{ $v['color'] }}">{{ $v['texto'] }}</span>
                            @else
                                {{ \App\Livewire\Decisiones\Decisiones::fmt($v, $c['tipo']) }}
                            @endif
                        </td>
                    @endforeach
                </tr>
            @empty
                <tr><td colspan="{{ count($rep['columnas']) }}" class="vacio">Sin datos para este reporte.</td></tr>
            @endforelse
        </tbody>
    </table>

    <div class="nota"><strong>Cómo se calcula:</strong> {{ $rep['nota'] }}</div>
@endsection
