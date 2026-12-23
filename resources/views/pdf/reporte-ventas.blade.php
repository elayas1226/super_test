@extends('pdf.layout')

@section('titulo', 'Ventas y pagos de licencias')

@section('periodo')
    Periodo: del {{ \Carbon\Carbon::parse($desde)->format('d/m/Y') }} al {{ \Carbon\Carbon::parse($hasta)->format('d/m/Y') }}
@endsection

@section('contenido')
    @php
        $totalFacturado = (float) $kpis['total_facturado'];
        $participacion = fn($monto) => $totalFacturado > 0 ? number_format($monto / $totalFacturado * 100, 1) . ' %' : '—';
    @endphp

    <h2>Indicadores clave</h2>
    <table class="kpis">
        <tr>
            <td style="width: 20%;">
                <div class="etiqueta">Facturado en el periodo</div>
                <div class="valor">${{ number_format($totalFacturado, 2) }}</div>
            </td>
            <td style="width: 20%;">
                <div class="etiqueta">Pagos en el periodo</div>
                <div class="valor">{{ number_format($kpis['cantidad_pagos']) }}</div>
            </td>
            <td style="width: 20%;">
                <div class="etiqueta">Licencias activas hoy</div>
                <div class="valor">{{ number_format($kpis['licencias_activas']) }}</div>
            </td>
            <td class="ambar" style="width: 20%;">
                <div class="etiqueta">Por vencer en 15 días</div>
                <div class="valor">{{ number_format($kpis['por_vencer_15']) }}</div>
            </td>
            <td style="width: 20%;">
                <div class="etiqueta">Empresas activas</div>
                <div class="valor">{{ number_format($kpis['empresas_activas']) }}</div>
            </td>
        </tr>
    </table>

    <div class="bloque">
    <h2>Principales empresas por facturación</h2>
    <table class="datos">
        <thead>
            <tr><th>Empresa</th><th class="num">Pagos</th><th class="num">Total</th><th class="num">% del periodo</th></tr>
        </thead>
        <tbody>
            @forelse ($porEmpresa as $fila)
                <tr>
                    <td>{{ $fila->nombre_comercial }}</td>
                    <td class="num">{{ number_format($fila->cantidad) }}</td>
                    <td class="num">${{ number_format($fila->total, 2) }}</td>
                    <td class="num">{{ $participacion((float) $fila->total) }}</td>
                </tr>
            @empty
                <tr><td colspan="4" class="vacio">Sin pagos en este periodo.</td></tr>
            @endforelse
        </tbody>
    </table>
    </div>

    <div class="bloque">
    <h2>Facturación por plan</h2>
    <table class="datos">
        <thead>
            <tr><th>Plan</th><th class="num">Pagos</th><th class="num">Total</th><th class="num">% del periodo</th></tr>
        </thead>
        <tbody>
            @forelse ($porPlan as $fila)
                <tr>
                    <td>{{ $fila->plan }}</td>
                    <td class="num">{{ number_format($fila->cantidad) }}</td>
                    <td class="num">${{ number_format($fila->total, 2) }}</td>
                    <td class="num">{{ $participacion((float) $fila->total) }}</td>
                </tr>
            @empty
                <tr><td colspan="4" class="vacio">Sin pagos en este periodo.</td></tr>
            @endforelse
        </tbody>
    </table>
    </div>

    <div class="nota"><strong>Cómo se calcula:</strong> montos cobrados según la fecha de pago dentro del periodo. Licencias activas, por vencer y empresas activas son una foto al día de hoy.</div>
@endsection
