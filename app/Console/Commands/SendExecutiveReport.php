<?php

namespace App\Console\Commands;

use App\Services\ExecutiveReportService;
use App\Services\TelegramNotifier;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;

class SendExecutiveReport extends Command
{
    protected $signature = 'reports:send-executive
        {period=weekly : weekly atau monthly}
        {--no-email : Hanya simpan PDF tanpa mengirim email atau Telegram}';

    protected $description = 'Buat laporan eksekutif PDF (mingguan/bulanan), simpan, dan kirim ke EXECUTIVE_REPORT_EMAILS serta Telegram';

    public const DIRECTORY = 'reports/executive';

    public function handle(ExecutiveReportService $service, TelegramNotifier $telegram): int
    {
        $period = (string) $this->argument('period');
        if (! isset(ExecutiveReportService::PERIODS[$period])) {
            $this->error('Periode harus weekly atau monthly.');

            return self::FAILURE;
        }

        $pdf = $service->pdf($period);
        $path = self::DIRECTORY.'/'.$pdf['filename'];
        Storage::disk('private')->put($path, $pdf['content']);
        $this->info('PDF tersimpan: storage/app/private/'.$path);

        $recipients = self::recipients();
        if ($this->option('no-email')) {
            return self::SUCCESS;
        }
        if ($telegram->enabled()) {
            $report = $pdf['report'];
            $sent = $telegram->sendDocument(
                $pdf['content'],
                $pdf['filename'],
                '<b>Laporan Eksekutif SIMAWAR — '.e($report['period_label']).'</b>'."\n".e($report['window_label'])
            );
            $sent ? $this->info('PDF terkirim ke Telegram.') : $this->warn('PDF gagal dikirim ke Telegram; lihat log.');
        }
        if ($recipients === []) {
            $this->warn('EXECUTIVE_REPORT_EMAILS kosong; email tidak dikirim.');

            return self::SUCCESS;
        }

        $report = $pdf['report'];
        try {
            Mail::raw(implode("\n", [
                "Terlampir Laporan Eksekutif SIMAWAR ({$report['period_label']}).",
                '',
                "Periode aktivitas: {$report['window_label']}",
                'Isi: Profit & Loss, anomali tagihan listrik, sewa lahan & Combat, PO Monitoring, Presales, dan aktivitas upload.',
                '',
                'Laporan ini dibuat otomatis. Data terkini tersedia di '.route('dashboard'),
            ]), function ($message) use ($recipients, $report, $pdf): void {
                $message->to($recipients)
                    ->subject("Laporan Eksekutif SIMAWAR — {$report['period_label']} ({$report['window_label']})")
                    ->attachData($pdf['content'], $pdf['filename'], ['mime' => 'application/pdf']);
            });
        } catch (\Throwable $exception) {
            Log::error('Email laporan eksekutif gagal dikirim.', [
                'period' => $period,
                'recipients' => $recipients,
                'exception' => $exception,
            ]);
            $this->error('Email gagal dikirim: '.$exception->getMessage());

            return self::FAILURE;
        }

        $this->info('Email terkirim ke '.count($recipients).' penerima.');

        return self::SUCCESS;
    }

    /** @return list<string> Valid addresses from EXECUTIVE_REPORT_EMAILS (comma or semicolon separated). */
    public static function recipients(): array
    {
        $raw = (string) config('mail.executive_report_to', '');

        return array_values(array_unique(array_filter(
            array_map('trim', preg_split('/[,;]+/', $raw) ?: []),
            fn (string $email): bool => filter_var($email, FILTER_VALIDATE_EMAIL) !== false,
        )));
    }
}
