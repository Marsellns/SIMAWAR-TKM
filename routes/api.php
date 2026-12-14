<?php

use App\Http\Controllers\DashboardController;
use App\Http\Controllers\MetricsController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API Routes — Dashboard Simawar-style
|--------------------------------------------------------------------------
| Semua route di sini otomatis mendapat prefix /api (bootstrap/app.php).
| Format response JSON; tidak ada Blade view.
*/

// Scrape Prometheus (docs/monitoring.md). Tanpa sesi: diautentikasi dengan
// bearer token METRICS_TOKEN; token kosong = endpoint tidak ada (404).
Route::get('/metrics', MetricsController::class)
    ->middleware('throttle:30,1')
    ->name('metrics');

// Dashboard memuat data finansial per site. Karena UI memakai sesi web
// yang sama, tambahkan middleware `web` sebelum `auth` agar cookie sesi
// dapat dibaca pada endpoint yang tetap berawalan /api.
Route::middleware(['web', 'auth', 'throttle:60,1'])->prefix('dashboard')->group(function () {
    // Route custom selalu didaftarkan lebih dulu untuk menghindari
    // shadowing oleh segmen {param} (pelajaran dari modul PO HQ).
    Route::get('/periods', [DashboardController::class, 'periods']);

    // Agregat satu periode (default: periode terbaru di data)
    Route::get('/pnl-summary', [DashboardController::class, 'pnlSummary']);

    // Daftar site per status: Profit | Loss | TidakAktif (paginated 25/halaman)
    Route::get('/pnl-summary/{status}', [DashboardController::class, 'pnlSummaryByStatus']);

    // Detail lengkap satu site (histori semua bulan + bulan tanpa data)
    Route::get('/site/{siteId}/detail', [DashboardController::class, 'siteDetail']);
});
