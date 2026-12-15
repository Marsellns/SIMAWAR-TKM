<?php

namespace App\Services;

use App\Models\DocumentCirculation;
use App\Models\ImportRun;
use App\Models\Read\AnomaliTagihanInbuilding;
use App\Models\Read\AnomaliTagihanPln;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use RuntimeException;

/**
 * Short morning/evening digest for chat channels. Numbers come from the same
 * services as the e-mail alerts and dashboards. Texts stay Indonesian, like
 * every other SIMAWAR notification.
 */
class OperationalDigestService
{
    private const ANOMALY_THRESHOLD = 50;

    public function __construct(
        private readonly InfrastructureSiteAlertService $infrastructure,
        private readonly SiteStatusSummaryService $siteStatus,
        private readonly PatternAnomalyService $patterns,
        private readonly DataHealthService $dataHealth,
    ) {
    }

    /** @return array<string, int|string|null> */
    public function counts(?CarbonInterface $now = null): array
    {
        $now = CarbonImmutable::instance($now ?? now());
        $leases = $this->infrastructure->overview();
        try {
            [$month, $year] = $this->siteStatus->latestPeriod();
            $summary = $this->siteStatus->summary($month, $year);
            $lossPeriod = CarbonImmutable::create($year, $month, 1)->locale('id')->translatedFormat('F Y');
        } catch (RuntimeException) {
            $summary = null;
            $lossPeriod = null;
        }

        return [
            'anomaly_centralized' => AnomaliTagihanPln::query()->where('kenaikan_persen', '>', self::ANOMALY_THRESHOLD)->count(),
            'anomaly_inbuilding' => AnomaliTagihanInbuilding::query()->where('kenaikan_persen', '>', self::ANOMALY_THRESHOLD)->count(),
            'pattern_centralized' => count($this->patterns->detect('pln')['rows']),
            'pattern_inbuilding' => count($this->patterns->detect('inbuilding')['rows']),
            'sewa_warning' => $leases['sewa_lahan']['warning_count'] ?? 0,
            'sewa_expired' => $leases['sewa_lahan']['status_counts']['expired'] ?? 0,
            'sewa_within_90' => $leases['sewa_lahan']['status_counts']['within_90'] ?? 0,
            'combat_warning' => $leases['combat']['warning_count'] ?? 0,
            'site_loss' => $summary['loss'] ?? 0,
            'site_loss_period' => $lossPeriod,
            'presales_waiting' => DocumentCirculation::query()->whereIn('status', ['Pending', 'In Progress'])->whereBetween('current_step', [2, 5])->count(),
            'failed_uploads' => ImportRun::query()->where('status', ImportRun::STATUS_FAILED)
                ->where('started_at', '>=', $now->subDay()->timezone((string) config('app.timezone')))->count(),
            ...$this->dataHealth->counts($now),
        ];
    }

    /** The Telegram message, or null when there is nothing that needs attention. */
    public function telegramMessage(string $slotLabel, ?CarbonInterface $now = null): ?string
    {
        $c = $this->counts($now);
        $attention = $c['anomaly_centralized'] + $c['anomaly_inbuilding'] + $c['pattern_centralized'] + $c['pattern_inbuilding']
            + $c['sewa_warning'] + $c['combat_warning'] + $c['site_loss'] + $c['presales_waiting'] + $c['failed_uploads']
            + $c['data_late'] + $c['data_quality'];
        if ($attention === 0) {
            return null;
        }

        $n = fn (int $value): string => number_format($value, 0, ',', '.');
        $lines = [
            '<b>SIMAWAR — '.e($slotLabel).'</b>',
            '',
            '<b>Electricity</b>',
            '• Anomali tagihan &gt;50%: Centralized '.$n($c['anomaly_centralized']).', Inbuilding '.$n($c['anomaly_inbuilding']),
            '• Anomali Pola: Centralized '.$n($c['pattern_centralized']).', Inbuilding '.$n($c['pattern_inbuilding']),
            '',
            '<b>Infrastruktur</b>',
            '• Sewa Lahan perlu perhatian: '.$n($c['sewa_warning']).' (berakhir '.$n($c['sewa_expired']).', ≤90 hari '.$n($c['sewa_within_90']).')',
            '• Combat perlu perhatian: '.$n($c['combat_warning']),
        ];
        if ($c['site_loss_period'] !== null) {
            $lines[] = '';
            $lines[] = '<b>Profit &amp; Loss</b>';
            $lines[] = '• Site loss ('.e($c['site_loss_period']).'): '.$n($c['site_loss']);
        }
        $lines[] = '';
        $lines[] = '<b>Lainnya</b>';
        $lines[] = '• Presales menunggu approval: '.$n($c['presales_waiting']);
        $lines[] = '• Upload Excel gagal (24 jam): '.$n($c['failed_uploads']);
        if ($c['data_late'] + $c['data_quality'] > 0) {
            array_push($lines, '', '<b>Data Health</b>', ...$this->dataHealthLines($now));
        }
        $lines[] = '';
        $lines[] = '<a href="'.e(route('dashboard')).'">Buka SIMAWAR</a>';

        return implode("\n", $lines);
    }

    /**
     * Late datasets with their latest period, and quality checks with findings.
     *
     * @return list<string>
     */
    public function dataHealthLines(?CarbonInterface $now = null): array
    {
        $report = $this->dataHealth->report($now);
        $lines = [];
        foreach ($this->dataHealth->late($report) as $item) {
            $lines[] = isset($item['latest'])
                ? '• Data terlambat: '.e($item['label']).' (terakhir '.e($this->monthLabel($item['latest'])).')'
                : '• Data terlambat: '.e($item['label']).' (diperbarui '.$item['age_days'].' hari lalu)';
        }
        foreach ($this->dataHealth->findings($report) as $check) {
            $lines[] = '• '.e($check['label_id']).': '.number_format($check['count'], 0, ',', '.').' '.e($check['unit']);
        }

        return $lines;
    }

    /** "2026-08" → "Agustus 2026". */
    private function monthLabel(string $period): string
    {
        return CarbonImmutable::createFromFormat('!Y-m', $period)->locale('id')->translatedFormat('F Y');
    }
}
