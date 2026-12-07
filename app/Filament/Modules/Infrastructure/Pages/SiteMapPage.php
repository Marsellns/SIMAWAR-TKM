<?php

namespace App\Filament\Modules\Infrastructure\Pages;

use App\Filament\Modules\ModuleReportPage;

class SiteMapPage extends ModuleReportPage
{
    protected static array $reportRoutes = ['infrastruktur.site-map.*'];

    public static function reportNavigation(): ?array
    {
        return ['Infrastruktur Management', 'Site Map', 'infrastruktur.site-map.index', 'infrastruktur.site-map.*', 'heroicon-o-map'];
    }
}
