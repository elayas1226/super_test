<?php

namespace App\Livewire\Reportes;

use App\Exports\ReportePagosExport;
use App\Models\Empresa\Empresa;
use App\Models\Licencias\LicenciaPago;
use App\Models\Licencias\Licencias as ModelsLicencias;
use App\Services\PdfEjecutivo;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;
use Livewire\Component;
use Maatwebsite\Excel\Facades\Excel;

class Reportes extends Component
{
    public string $desde;

    public string $hasta;

    public ?int $empresa_id = null;

    public function mount(): void
    {
        Gate::authorize('beta.reportes.index');

        // Rango por defecto: lo que va del mes actual.
        $this->desde = now()->startOfMonth()->format('Y-m-d');
        $this->hasta = now()->format('Y-m-d');
    }

    /**
     * Base de la consulta de pagos, según los filtros activos. Se usa
     * clonada en cada reporte para no arrastrar el where de uno al otro.
     */
    private function consultaPagos(): Builder
    {
        return LicenciaPago::query()
            ->whereDate('fecha_pendiente', '>=', $this->desde)
            ->whereDate('fecha_pendiente', '<=', $this->hasta)
            ->when(
                $this->empresa_id,
                fn ($q) => $q->whereHas('licencia', fn ($qq) => $qq->where('empresa_id', $this->empresa_id))
            );
    }

    /**
     * Los KPIs de facturación son del rango elegido; los de licencias y
     * empresas son una "foto" de ahora mismo, no del rango (no tendría
     * sentido decir "empresas activas en marzo" si ya es octubre).
     */
    public function getKpisProperty(): array
    {
        $pagos = (clone $this->consultaPagos())->get();

        return [
            'total_facturado' => (float) $pagos->sum('monto'),
            'cantidad_pagos' => $pagos->count(),
            'licencias_activas' => ModelsLicencias::whereIn('estado', ['V', 'X'])->count(),
            'por_vencer_15' => ModelsLicencias::whereIn('estado', ['V', 'X'])
                ->whereRaw('DATEDIFF(fecha_vencimiento, CURDATE()) BETWEEN 0 AND 15')
                ->count(),
            'empresas_activas' => Empresa::where('active', 1)->count(),
        ];
    }

    public function getFacturacionPorEmpresaProperty()
    {
        return (clone $this->consultaPagos())
            ->join('licencias', 'licencias.id', '=', 'licencia_pagos.licencia_id')
            ->join('empresas', 'empresas.id', '=', 'licencias.empresa_id')
            ->selectRaw('empresas.nombre_comercial, SUM(licencia_pagos.monto) as total, COUNT(*) as cantidad')
            ->groupBy('empresas.id', 'empresas.nombre_comercial')
            ->orderByDesc('total')
            ->limit(10)
            ->get();
    }

    /**
     * Facturación por plan (el "producto" que se vende: Lite, Connect, Ultra, Insight).
     */
    public function getFacturacionPorPlanProperty()
    {
        return (clone $this->consultaPagos())
            ->join('licencias', 'licencias.id', '=', 'licencia_pagos.licencia_id')
            ->join('plans', 'plans.id', '=', 'licencias.plan_id')
            ->selectRaw('plans.nombre as plan, SUM(licencia_pagos.monto) as total, COUNT(*) as cantidad')
            ->groupBy('plans.id', 'plans.nombre')
            ->orderByDesc('total')
            ->get();
    }

    public function exportarExcel()
    {
        if (! Gate::allows('beta.reportes.export')) {
            return;
        }

        $pagos = (clone $this->consultaPagos())
            ->with(['licencia.empresa', 'licencia.plan'])
            ->orderBy('fecha_pendiente')
            ->get();

        $nombre = "reporte-pagos-{$this->desde}-a-{$this->hasta}.xlsx";

        return Excel::download(new ReportePagosExport($pagos), $nombre);
    }

    public function exportarPdf()
    {
        if (! Gate::allows('beta.reportes.export')) {
            return;
        }

        $pdf = Pdf::loadView('pdf.reporte-ventas', [
            'desde' => $this->desde,
            'hasta' => $this->hasta,
            'kpis' => $this->kpis,
            'porEmpresa' => $this->facturacionPorEmpresa,
            'porPlan' => $this->facturacionPorPlan,
        ]);

        $nombre = "reporte-ventas-{$this->desde}-a-{$this->hasta}.pdf";

        return PdfEjecutivo::descargar($pdf, $nombre);
    }

    public function render()
    {
        return view('livewire.reportes.reportes', [
            'empresas' => Empresa::orderBy('razon_social')->get(),
        ]);
    }
}
