<?php

namespace App\Console\Commands;

use App\Services\DataHealthService;
use Illuminate\Console\Command;

class DataHealthCheck extends Command
{
    protected $signature = 'simaster:data-health {--json : Cetak hasil lengkap sebagai JSON}';

    protected $description = 'Periksa kesegaran dan kualitas data operasional (hanya membaca; tidak mengubah data)';

    public function handle(DataHealthService $health): int
    {
        $report = $health->report();
        $problems = count($health->late($report)) + count($health->findings($report));

        if ($this->option('json')) {
            $this->line(json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

            return $problems === 0 ? self::SUCCESS : self::FAILURE;
        }

        $this->info('Bulan berjalan: '.$report['current_period']);
        $this->table(
            ['Dataset bulanan', 'Periode terbaru', 'Selisih (bulan)', 'Batas', 'Status'],
            array_map(fn (array $item): array => [
                $item['label'], $item['latest'] ?? '-', $item['lag_months'] ?? '-', $item['max_lag_months'], $this->status($item['status']),
            ], $report['periodic'])
        );
        $this->table(
            ['Tabel snapshot', 'Baris', 'Terakhir diperbarui', 'Umur (hari)', 'Status'],
            array_map(fn (array $item): array => [
                $item['label'], number_format($item['rows']), $item['updated_at'] ?? '-', $item['age_days'] ?? '-', $this->status($item['status']),
            ], $report['snapshots'])
        );
        $this->table(
            ['Pemeriksaan kualitas', 'Temuan'],
            array_map(fn (array $check): array => [
                $check['label_id'], $check['count'] === 0 ? 'OK' : number_format($check['count']).' '.$check['unit'],
            ], $report['quality'])
        );

        if ($problems === 0) {
            $this->info('Tidak ada data terlambat atau temuan kualitas.');

            return self::SUCCESS;
        }
        $this->warn($problems.' hal perlu diperiksa. Rincian dan contoh baris: menu avatar > Data Health, atau --json.');

        return self::FAILURE;
    }

    private function status(string $status): string
    {
        return match ($status) {
            DataHealthService::STATUS_LATE => 'TERLAMBAT',
            DataHealthService::STATUS_EMPTY => 'belum ada data',
            default => 'OK',
        };
    }
}
