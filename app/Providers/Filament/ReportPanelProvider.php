<?php

namespace App\Providers\Filament;

use App\Filament\Pages\AccountApprovals;
use App\Filament\Pages\ActivityLog;
use App\Filament\Pages\DataHealth;
use App\Filament\Pages\ImportHistory;
use App\Filament\Pages\UserManagement;
use App\Filament\Pages\Login as ReportLogin;
use App\Filament\Pages\OperationalReport;
use App\Livewire\ReportNotifications;
use App\Http\Middleware\EnsureAccountApproved;
use App\Http\Middleware\RenderReportInFilament;
use App\Http\Middleware\RestrictDashboardAccess;
use App\Filament\Modules\ModuleNavigation;
use App\Filament\Modules\ReportModuleRegistry;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Navigation\NavigationBuilder;
use Filament\Actions\Action;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Colors\Color;
use Filament\View\PanelsRenderHook;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\View\Middleware\ShareErrorsFromSession;
use Livewire\Livewire;
use Spatie\Permission\Middleware\RoleMiddleware;

class ReportPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->default()
            ->id('report')
            ->path('report')
            ->login(ReportLogin::class)
            ->authGuard('web')
            ->brandName('SIMAWAR')
            ->brandLogo(fn () => view('auth.partials.brand'))
            ->brandLogoHeight('2.25rem')
            ->colors(['primary' => Color::Red])
            ->maxContentWidth('full')
            ->sidebarCollapsibleOnDesktop()
            ->sidebarWidth('14rem')
            ->collapsedSidebarWidth('6rem')
            ->homeUrl(fn () => route(auth()->user()?->dashboardRoute() ?? 'dashboard'))
            ->plugins(ReportModuleRegistry::plugins())
            ->databaseNotifications(fn () => auth()->user()?->canAccessNotifications() ?? false, livewireComponent: ReportNotifications::class, isLazy: false)
            ->userMenuItems([
                Action::make('accountApprovals')
                    ->label('Persetujuan Akun')
                    ->icon('heroicon-o-user-group')
                    ->url(fn () => AccountApprovals::getUrl())
                    ->visible(fn () => AccountApprovals::canAccess()),
                Action::make('userManagement')
                    ->label('Kelola Pengguna')
                    ->icon('heroicon-o-users')
                    ->url(fn () => UserManagement::getUrl())
                    ->visible(fn () => UserManagement::canAccess()),
                Action::make('activityLog')
                    ->label('Activity Log')
                    ->icon('heroicon-o-clipboard-document-list')
                    ->url(fn () => ActivityLog::getUrl())
                    ->visible(fn () => ActivityLog::canAccess()),
                Action::make('importHistory')
                    ->label('Import History')
                    ->icon('heroicon-o-arrow-up-tray')
                    ->url(fn () => ImportHistory::getUrl())
                    ->visible(fn () => ImportHistory::canAccess()),
                Action::make('dataHealth')
                    ->label('Data Health')
                    ->icon('heroicon-o-shield-check')
                    ->url(fn () => DataHealth::getUrl())
                    ->visible(fn () => DataHealth::canAccess()),
                Action::make('executiveReportWeekly')
                    ->label('Executive Report — Weekly (PDF)')
                    ->icon('heroicon-o-document-chart-bar')
                    ->url(fn () => route('reports.executive', 'weekly'))
                    ->visible(fn () => ImportHistory::canAccess()),
                Action::make('executiveReportMonthly')
                    ->label('Executive Report — Monthly (PDF)')
                    ->icon('heroicon-o-document-chart-bar')
                    ->url(fn () => route('reports.executive', 'monthly'))
                    ->visible(fn () => ImportHistory::canAccess()),
            ])
            ->navigation(fn (NavigationBuilder $builder) => $builder->groups(ModuleNavigation::groups()))
            ->renderHook('panels::head.end', fn () => view('filament.partials.report-assets'))
            ->renderHook(PanelsRenderHook::TOPBAR_END, fn () => view('filament.partials.report-title'))
            ->renderHook(PanelsRenderHook::SIDEBAR_NAV_START, fn () => view('filament.partials.module-heading'))
            ->renderHook(PanelsRenderHook::SIMPLE_LAYOUT_START, fn () => request()->routeIs('filament.report.auth.login')
                ? view('auth.partials.login-hero')
                : '')
            ->middleware([
                EncryptCookies::class, AddQueuedCookiesToResponse::class,
                StartSession::class, AuthenticateSession::class, ShareErrorsFromSession::class,
                VerifyCsrfToken::class, SubstituteBindings::class,
                DisableBladeIconComponents::class, DispatchServingFilamentEvent::class,
            ])
            ->authMiddleware([Authenticate::class, EnsureAccountApproved::class, RestrictDashboardAccess::class], isPersistent: true);
    }

    public function boot(): void
    {
        Livewire::component('simaster.operational-report', OperationalReport::class);
        Livewire::component('report-notifications', ReportNotifications::class);
        Livewire::addPersistentMiddleware([
            EnsureAccountApproved::class, RenderReportInFilament::class, RestrictDashboardAccess::class, RoleMiddleware::class,
        ]);
    }
}
