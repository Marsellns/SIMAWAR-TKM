<?php

namespace App\Http\Controllers;

use App\Services\ExecutiveReportService;
use Illuminate\Http\Response;

final class ExecutiveReportController extends Controller
{
    /** Generate the executive report on demand and download it as PDF. */
    public function download(string $period, ExecutiveReportService $service): Response
    {
        $pdf = $service->pdf($period);

        return response($pdf['content'], 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$pdf['filename'].'"',
            'Cache-Control' => 'private, no-store',
        ]);
    }
}
