{{--
    Layout de los reportes ejecutivos en PDF (dompdf: sin flexbox ni grid, solo tablas y estilos simples).
    Encabezado con el logo arriba a la izquierda y pie fijo en todas las hojas. El "Página X de Y" lo
    dibuja App\Services\PdfEjecutivo::descargar().
    Secciones: titulo, periodo, contenido.
--}}
<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <style>
        @page { margin: 96px 40px 64px 40px; }
        body { font-family: Helvetica, sans-serif; font-size: 10px; color: #1f2937; }

        /* Encabezado y pie, repetidos en cada hoja */
        .encabezado { position: fixed; top: -72px; left: 0; right: 0; height: 52px; border-bottom: 2px solid #0f1f3d; }
        .encabezado td { vertical-align: middle; }
        .encabezado .logo { height: 26px; }
        .encabezado .marca { text-align: right; }
        .encabezado .fecha { font-size: 9px; color: #64748b; }
        .pie { position: fixed; bottom: -40px; left: 0; right: 0; height: 20px; border-top: 1px solid #e2e8f0; padding-top: 6px; font-size: 8px; color: #64748b; }

        /* Título del reporte */
        .titulo { margin: 0 0 16px 0; padding-left: 10px; border-left: 4px solid #b8893b; }
        .titulo h1 { font-size: 19px; margin: 0; color: #0f1f3d; }
        .titulo .periodo { font-size: 10px; color: #64748b; margin-top: 3px; }

        h2 { font-size: 11px; text-transform: uppercase; letter-spacing: 1px; color: #0f1f3d; margin: 18px 0 8px 0; padding-bottom: 4px; border-bottom: 1px solid #e2e8f0; }

        /* Indicadores */
        .kpis { width: 100%; border-collapse: separate; border-spacing: 6px 0; margin: 0 0 6px 0; }
        /* Título + tabla/gráfico no se separan entre hojas */
        .bloque { page-break-inside: avoid; }
        .kpis td { background: #f8fafc; border: 1px solid #e2e8f0; border-top: 3px solid #1e3a8a; padding: 9px 8px; vertical-align: top; }
        .kpis .etiqueta { font-size: 7.5px; font-weight: bold; text-transform: uppercase; letter-spacing: 0.6px; color: #64748b; }
        .kpis .valor { font-size: 15px; font-weight: bold; color: #0f1f3d; margin-top: 4px; }
        .kpis td.verde { border-top-color: #15803d; }
        .kpis td.ambar { border-top-color: #ca8a04; }
        .kpis td.rosa { border-top-color: #be185d; }
        .kpis td.azul { border-top-color: #2563eb; }
        .kpis td.turquesa { border-top-color: #0f766e; }

        /* Barras horizontales (resumen visual) */
        .barras { width: 100%; border-collapse: collapse; }
        .barras td { padding: 3px 4px; vertical-align: middle; }
        .barras .etq { width: 22%; color: #334155; }
        .barras .val { width: 18%; text-align: right; font-weight: bold; color: #0f1f3d; }
        .barras .pista { background: #f1f5f9; }
        .barras .seg { height: 11px; }
        .leyenda { font-size: 8px; color: #64748b; margin-top: 4px; }
        .leyenda span { display: inline-block; width: 8px; height: 8px; margin: 0 3px 0 10px; }

        /* Tablas de datos */
        table.datos { width: 100%; border-collapse: collapse; margin-bottom: 6px; }
        table.datos th { background: #0f1f3d; color: #ffffff; text-align: left; padding: 6px 7px; font-size: 8.5px; text-transform: uppercase; letter-spacing: 0.4px; }
        table.datos td { padding: 5px 7px; border-bottom: 1px solid #e2e8f0; }
        table.datos tr:nth-child(even) td { background: #f8fafc; }
        table.datos .num { text-align: right; }
        table.datos tr.total td { font-weight: bold; background: #e8eefc; border-top: 2px solid #0f1f3d; }
        .badge { font-weight: bold; }
        .badge-red { color: #b91c1c; }
        .badge-amber { color: #a16207; }
        .badge-green { color: #15803d; }
        .vacio { color: #64748b; text-align: center; padding: 14px; }

        .nota { margin-top: 14px; padding: 8px 10px; background: #f8fafc; border: 1px solid #e2e8f0; font-size: 8px; color: #64748b; }
        .nota strong { color: #334155; }
    </style>
</head>
<body>
    <div class="encabezado">
        <table width="100%" cellspacing="0" cellpadding="0">
            <tr>
                <td>
                    @if ($logo = \App\Services\PdfEjecutivo::logo())
                        <img src="{{ $logo }}" class="logo" alt="Software4tech">
                    @else
                        <strong style="font-size: 14px; color: #0f1f3d;">Software4tech</strong>
                    @endif
                </td>
                <td class="marca">
                    <div class="fecha">Generado el {{ now()->format('d/m/Y H:i') }}</div>
                </td>
            </tr>
        </table>
    </div>

    <div class="pie">Software4tech · Documento de uso interno y confidencial</div>

    <div class="titulo">
        <h1>@yield('titulo')</h1>
        <div class="periodo">@yield('periodo')</div>
    </div>

    @yield('contenido')
</body>
</html>
