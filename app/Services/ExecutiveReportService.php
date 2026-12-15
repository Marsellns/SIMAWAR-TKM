<?php

namespace App\Services;

use App\Models\DocumentCirculation;
use App\Models\ImportRun;
use App\Models\PoHq;
use App\Models\PoVarcost;
use App\Models\Read\AnomaliTagihanInbuilding;
use App\Models\Read\AnomaliTagihanPln;
use App\Models\SiteMonthlyMetric;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use InvalidArgumentException;
use RuntimeException;

/**
 * Collects the KPIs of the weekly/monthly executive report from the same
 * services and views the dashboards and daily notifications use, so the PDF
 * never disagrees with the website.
 */
class ExecutiveReportService
{
    public const PERIODS = ['weekly' => 'Mingguan', 'monthly' => 'Bulanan'];

    /** Electricity bill increases above this percentage count as anomalies (same as the alerts). */
    private const ANOMALY_THRESHOLD = 50;

    public function __construct(
        private readonly SiteStatusSummaryService $siteStatus,
        private readonly InfrastructureSiteAlertService $infrastructure,
        private readonly PatternAnomalyService $patterns,
        private readonly DataHealthService $dataHealth,
    ) {
    }

    public function build(string $period, ?CarbonInterface $now = null): array
    {
        if (! isset(self::PERIODS[$period])) {
            throw new InvalidArgumentException("Unknown executive report period [{$period}].");
        }
        $timezone = (string) config('notifications.timezone', 'Asia/Jakarta');
        $now = CarbonImmutable::instance($now ?? now())->timezone($timezone);
        [$start, $end] = self::window($period, $now);

        return [
            'period' => $period,
            'period_label' => self::PERIODS[$period],
            'window_label' => self::windowLabel($period, $start, $end),
            'window' => [$start, $end],
            'generated_at' => $now,
            'pnl' => $this->pnl(),
            'electricity' => $this->electricity(),
            'infrastructure' => $this->infrastructure->overview(),
            'po' => $this->purchaseOrders(),
            'presales' => $this->presales(),
            'imports' => $this->imports($start, $end),
            'data_health' => $this->dataHealth->report($now),
        ];
    }

    /**
     * Render the report to PDF bytes.
     *
     * @return array{filename: string, content: string, report: array}
     */
    public function pdf(string $period, ?CarbonInterface $now = null): array
    {
        $report = $this->build($period, $now);
        $content = Pdf::loadView('reports.executive-pdf', ['report' => $report])->setPaper('a4')->output();

        return [
            'filename' => sprintf('laporan-eksekutif-%s-%s.pdf', $period, $report['generated_at']->format('Ymd')),
            'content' => $content,
            'report' => $report,
        ];
    }

    /**
     * Weekly: last Monday–Sunday. Monthly: the previous calendar month.
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    public static function window(string $period, CarbonImmutable $now): array
    {
        if ($period === 'monthly') {
            $start = $now->startOfMonth()->subMonthNoOverflow();

            return [$start, $start->endOfMonth()];
        }
        $start = $now->startOfWeek(CarbonInterface::MONDAY)->subWeek();

        return [$start, $start->endOfWeek(CarbonInterface::SUNDAY)];
    }

    public static function windowLabel(string $period, CarbonImmutable $start, CarbonImmutable $end): string
    {
        $start = $start->locale('id');
        $end = $end->locale('id');

        return $period === 'monthly'
            ? $start->translatedFormat('F Y')
            : $start->translatedFormat('j F Y').' – '.$end->translatedFormat('j F Y');
    }

    private function pnl(): ?array
    {
        try {
            [$month, $year] = $this->siteStatus->latestPeriod();
        } catch (RuntimeException) {
            return null;
        }
        $summary = $this->siteStatus->summary($month, $year);
        $topLoss = SiteMonthlyMetric::query()
            ->with('site:id,site_id,site_name')
            ->where('tahun', $year)
            ->where('bulan', $month)
            ->where('is_anomaly', false)
            ->where('profit_loss', '<', 0)
            ->orderBy('profit_loss')
            ->limit(10)
            ->get()
            ->map(fn (SiteMonthlyMetric $metric): array => [
                'site_id' => $metric->site?->site_id,
                'site_name' => $metric->site?->site_name,
                'revenue' => (float) $metric->revenue,
                'cost' => (float) $metric->cost,
                'profit_loss' => (float) $metric->profit_loss,
            ])
            ->all();

        return [
            'period_label' => CarbonImmutable::create($year, $month, 1)->locale('id')->translatedFormat('F Y'),
            'summary' => $summary,
            'top_loss' => $topLoss,
        ];
    }

    private function electricity(): array
    {
        $topPln = AnomaliTagihanPln::query()
            ->where('kenaikan_persen', '>', self::ANOMALY_THRESHOLD)
            ->orderByDesc('kenaikan_persen')
            ->limit(5)
            ->get()
            ->map(fn ($row): array => [
                'site_id' => $row->site_id,
                'site_name' => $row->site_name,
                'period' => sprintf('%02d/%d', $row->bulan, $row->tahun),
                'previous' => (float) $row->tagihan_sebelumnya,
                'current' => (float) $row->tagihan_saat_ini,
                'increase' => (float) $row->kenaikan_persen,
            ])
            ->all();
        $topInbuilding = AnomaliTagihanInbuilding::query()
            ->where('kenaikan_persen', '>', self::ANOMALY_THRESHOLD)
            ->orderByDesc('kenaikan_persen')
            ->limit(5)
            ->get()
            ->map(fn ($row): array => [
                'site_id' => $row->site_id,
                'site_name' => null,
                'period' => (string) $row->periode_saat_ini,
                'previous' => (float) $row->tagihan_sebelumnya,
                'current' => (float) $row->tagihan_saat_ini,
                'increase' => (float) $row->kenaikan_persen,
            ])
            ->all();

        return [
            'threshold' => self::ANOMALY_THRESHOLD,
            'centralized_count' => AnomaliTagihanPln::query()->where('kenaikan_persen', '>', self::ANOMALY_THRESHOLD)->count(),
            'inbuilding_count' => AnomaliTagihanInbuilding::query()->where('kenaikan_persen', '>', self::ANOMALY_THRESHOLD)->count(),
            'top_centralized' => $topPln,
            'top_inbuilding' => $topInbuilding,
            'pattern' => [
                'centralized' => $this->patternSummary('pln'),
                'inbuilding' => $this->patternSummary('inbuilding'),
            ],
        ];
    }

    /** Anomali Pola count and the five highest scores for one source. */
    private function patternSummary(string $source): array
    {
        $result = $this->patterns->detect($source);

        return [
            'count' => count($result['rows']),
            'evaluated' => $result['evaluated'],
            'top' => array_slice($result['rows'], 0, 5),
        ];
    }

    private function purchaseOrders(): array
    {
        $byStatus = PoHq::query()->selectRaw('status, COUNT(*) AS total')->groupBy('status')->pluck('total', 'status');
        $statuses = [];
        foreach (PoHq::STATUSES as $status) {
            $statuses[$status] = (int) ($byStatus[$status] ?? 0);
        }

        return [
            'hq_total' => array_sum($statuses),
            'hq_by_status' => $statuses,
            'varcost_total' => PoVarcost::query()->count(),
        ];
    }

    private function presales(): array
    {
        $waiting = DocumentCirculation::query()
            ->whereIn('status', ['Pending', 'In Progress'])
            ->whereBetween('current_step', [2, 5])
            ->selectRaw('current_step, COUNT(*) AS total')
            ->groupBy('current_step')
            ->pluck('total', 'current_step');
        $byStep = [];
        foreach (range(2, 5) as $step) {
            $byStep[DocumentCirculation::STEPS[$step]] = (int) ($waiting[$step] ?? 0);
        }

        return [
            'waiting_total' => array_sum($byStep),
            'waiting_by_step' => $byStep,
            'completed_total' => DocumentCirculation::query()->where('status', 'Completed')->count(),
            'rejected_total' => DocumentCirculation::query()->where('status', 'Rejected')->count(),
        ];
    }

    private function imports(CarbonImmutable $start, CarbonImmutable $end): array
    {
        $runs = ImportRun::query()
            ->whereBetween('started_at', [
                $start->timezone((string) config('app.timezone')),
                $end->timezone((string) config('app.timezone')),
            ])
            ->selectRaw('status, COUNT(*) AS total')
            ->groupBy('status')
            ->pluck('total', 'status');

        return [
            'success' => (int) ($runs[ImportRun::STATUS_SUCCESS] ?? 0),
            'failed' => (int) ($runs[ImportRun::STATUS_FAILED] ?? 0),
        ];
    }
}
