<?php

namespace App\Filament\Pages;

use App\Exports\DataHealthCheckExport;
use App\Services\DataHealthService;
use Carbon\CarbonImmutable;
use Filament\Pages\Page;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Read-only view of Data Health: late datasets and quality checks with
 * example rows. Nothing here changes data.
 */
class DataHealth extends Page
{
    protected string $view = 'filament.pages.data-health';

    public static function shouldRegisterNavigation(): bool
    {
        return false;
    }

    public static function canAccess(): bool
    {
        return ImportHistory::canAccess();
    }

    public function getTitle(): string
    {
        return 'Data Health';
    }

    /** @return array<string, mixed> */
    protected function getViewData(): array
    {
        $service = app(DataHealthService::class);
        $report = $service->report();

        return [
            'report' => $report,
            'lateCount' => count($service->late($report)),
            'findingCount' => count($service->findings($report)),
        ];
    }

    public function download(string $check): BinaryFileResponse
    {
        abort_unless(static::canAccess() && isset(DataHealthService::CHECKS[$check]), 404);

        $rows = app(DataHealthService::class)->rows($check);
        $filename = 'data-health-'.str_replace('_', '-', $check).'-'.now()->format('Ymd_His').'.xlsx';

        return (new DataHealthCheckExport($rows, DataHealthService::CHECKS[$check][1]))->download($filename);
    }

    public static function date(?string $iso): string
    {
        return $iso === null ? '—' : CarbonImmutable::parse($iso)->format('d/m/Y H:i');
    }
}
