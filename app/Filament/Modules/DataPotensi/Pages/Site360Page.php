<?php

namespace App\Filament\Modules\DataPotensi\Pages;

use App\Filament\Modules\ModuleReportPage;

class Site360Page extends ModuleReportPage
{
    protected static array $reportRoutes = ['data-potensi.site-360.*'];

    public static function reportNavigation(): ?array
    {
        return ['Feasibility Site', 'Site 360°', 'data-potensi.site-360.index', 'data-potensi.site-360.*', 'heroicon-o-identification'];
    }
}
