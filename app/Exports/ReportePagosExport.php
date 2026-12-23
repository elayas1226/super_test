<?php

namespace App\Exports;

use App\Models\Licencias\LicenciaPago;
use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;

/**
 * Exporta el DETALLE de pagos, línea por línea (a diferencia del PDF, que
 * exporta el resumen agregado). Se recibe la colección ya filtrada por el
 * rango de fechas y la empresa elegidos en Reportes.php.
 */
class ReportePagosExport implements FromCollection, WithHeadings, WithMapping, ShouldAutoSize
{
    public function __construct(private Collection $pagos) {}

    public function collection(): Collection
    {
        return $this->pagos;
    }

    public function headings(): array
    {
        return ['Fecha de registro', 'Empresa', 'Licencia', 'Plan', 'Tipo', 'Estado', 'Monto (USD)'];
    }

    public function map($pago): array
    {
        /** @var LicenciaPago $pago */
        return [
            $pago->fecha_pendiente->format('d/m/Y H:i'),
            $pago->licencia?->empresa?->nombre_comercial ?? '—',
            $pago->licencia?->codigo_licencia ?? '—',
            $pago->licencia?->plan?->nombre ?? '—',
            $pago->tipo_texto,
            LicenciaPago::estadoTexto($pago->estado),
            (float) $pago->monto,
        ];
    }
}