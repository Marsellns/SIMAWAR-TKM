<?php

use App\Services\PrometheusMetricsService;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

/*
| Keep-alive dashboard (dev): tiap menit ping beberapa endpoint ringan.
| Tujuannya menjaga page-cache file bind-mount & bytecode OPcache worker
| `php artisan serve` tetap hangat, sehingga klik drilldown pengguna tidak
| membayar "cold start" 2-4 detik. Dijalankan oleh program scheduler di
| supervisord (php artisan schedule:work).
*/
if (app()->environment('local')) {
    Schedule::call(function () {
        for ($i = 0; $i < 5; $i++) {
            try {
                Http::timeout(15)->get('http://localhost/api/dashboard/periods');
            } catch (Throwable) {
                // Keep-alive bersifat best-effort; abaikan kegagalan.
            }
        }
    })->everyMinute()->name('dashboard-keepalive')->withoutOverlapping();
}

// Heartbeat untuk Prometheus: metrik simawar_scheduler_last_run_timestamp_seconds
// membuktikan scheduler masih berjalan. Hanya aktif bila monitoring dipakai.
if (filled(config('services.metrics.token'))) {
    Schedule::call(fn () => Cache::forever(PrometheusMetricsService::HEARTBEAT_KEY, now()->timestamp))
        ->everyMinute()
        ->name('scheduler-heartbeat');
}

foreach (['daily_at' => '08:00', 'evening_at' => '17:00'] as $slot => $defaultTime) {
    Schedule::command('notifications:send-scheduled')
        ->dailyAt((string) config('notifications.'.$slot, $defaultTime))
        ->timezone((string) config('notifications.timezone', 'Asia/Jakarta'))
        ->name('scheduled-notifications-'.$slot)
        ->withoutOverlapping();

    // Ringkasan Telegram pada slot yang sama (tidak berjalan bila belum dikonfigurasi).
    Schedule::command('notifications:send-telegram')
        ->dailyAt((string) config('notifications.'.$slot, $defaultTime))
        ->timezone((string) config('notifications.timezone', 'Asia/Jakarta'))
        ->name('telegram-digest-'.$slot)
        ->withoutOverlapping();
}

// SLA approval Presales: pengingat ke manager tahap aktif, eskalasi ke admin.
Schedule::command('presales:send-approval-reminders')
    ->weekdays()
    ->dailyAt((string) config('notifications.daily_at', '08:00'))
    ->timezone((string) config('notifications.timezone', 'Asia/Jakarta'))
    ->name('presales-approval-reminders')
    ->withoutOverlapping();

// Backup harian MySQL + dokumen, dengan rotasi arsip lama.
if (config('backup.schedule_enabled')) {
    $backup = Schedule::command('simaster:backup', ['--scheduled' => true, '--keep-days' => (int) config('backup.retention_days', 14)])
        ->dailyAt((string) config('backup.daily_at', '01:00'))
        ->timezone((string) config('notifications.timezone', 'Asia/Jakarta'))
        ->name('daily-backup')
        ->withoutOverlapping(120);

    if (filled(config('backup.failure_email'))) {
        $backup->emailOutputOnFailure((string) config('backup.failure_email'));
    }

    // Membuktikan backup terbaru bisa dipulihkan; hasil ke Telegram dan /api/metrics.
    if (config('backup.verify_enabled')) {
        Schedule::command('simaster:verify-backup', ['--notify' => true])
            ->dailyAt((string) config('backup.verify_at', '02:30'))
            ->timezone((string) config('notifications.timezone', 'Asia/Jakarta'))
            ->name('verify-backup')
            ->withoutOverlapping(120);
    }
}

// Laporan eksekutif PDF: mingguan (Senin) dan bulanan (tanggal 1), 07.00 WIB.
Schedule::command('reports:send-executive', ['weekly'])
    ->weeklyOn(1, '07:00')
    ->timezone((string) config('notifications.timezone', 'Asia/Jakarta'))
    ->name('executive-report-weekly')
    ->withoutOverlapping();
Schedule::command('reports:send-executive', ['monthly'])
    ->monthlyOn(1, '07:00')
    ->timezone((string) config('notifications.timezone', 'Asia/Jakarta'))
    ->name('executive-report-monthly')
    ->withoutOverlapping();

// File upload yang dipreview tetapi tidak pernah dikonfirmasi/dibatalkan.
Schedule::call(fn () => \App\Support\PendingImport::prune())
    ->dailyAt('02:00')
    ->timezone((string) config('notifications.timezone', 'Asia/Jakarta'))
    ->name('prune-pending-imports')
    ->withoutOverlapping();
