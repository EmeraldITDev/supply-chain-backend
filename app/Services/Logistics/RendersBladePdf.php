<?php

namespace App\Services\Logistics;

use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Support\Facades\View;

/**
 * Renders a Blade view to PDF bytes with the dompdf library that is already
 * a direct dependency (same settings as GrnPdfService).
 */
trait RendersBladePdf
{
    protected function renderBladePdf(string $view, array $data, string $paper = 'A4', string $orientation = 'portrait'): string
    {
        $html = View::make($view, $data)->render();

        $options = new Options();
        $options->set('isHtml5ParserEnabled', true);
        $options->set('isRemoteEnabled', true);
        $options->set('defaultFont', 'DejaVu Sans');
        $options->set('chroot', public_path());

        $dompdf = new Dompdf($options);
        $dompdf->loadHtml($html);
        $dompdf->setPaper($paper, $orientation);
        $dompdf->render();

        return (string) $dompdf->output();
    }
}
