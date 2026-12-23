<?php

namespace App\Services;

use Barryvdh\DomPDF\PDF;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class PdfEjecutivo
{
    /**
     * Logo de la empresa
     */
    public static function logo(): ?string
    {
        $ruta = public_path('img/logo_s4t.png');

        return is_file($ruta) ? 'data:image/png;base64,'.base64_encode(file_get_contents($ruta)) : null;
    }

    /**
     * Agrega "Página X de Y" al pie de cada hoja, guarda el PDF y lo devuelve como descarga.
     *
     * Se guarda en disco y se responde con response()->download() porque Livewire solo reconoce
     * un BinaryFileResponse como archivo (Pdf::download() termina metiendo el binario en el JSON).
     */
    public static function descargar(PDF $pdf, string $nombre): BinaryFileResponse
    {
        $pdf->render();

        $dompdf = $pdf->getDomPDF();
        $canvas = $dompdf->getCanvas();
        $fuente = $dompdf->getFontMetrics()->getFont('helvetica');
        $ancho = $dompdf->getFontMetrics()->getTextWidth('Página 00 de 00', $fuente, 8);

        $canvas->page_text(
            $canvas->get_width() - 40 - $ancho,
            $canvas->get_height() - 30,
            'Página {PAGE_NUM} de {PAGE_COUNT}',
            $fuente,
            8,
            [0.39, 0.45, 0.55],
        );

        $carpeta = storage_path('app/temp');

        if (! is_dir($carpeta)) {
            mkdir($carpeta, recursive: true);
        }

        $ruta = $carpeta.'/'.$nombre;
        $pdf->save($ruta);

        return response()->download($ruta, $nombre)->deleteFileAfterSend();
    }
}
