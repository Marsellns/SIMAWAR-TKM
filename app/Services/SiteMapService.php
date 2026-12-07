<?php

namespace App\Services;

use App\Models\CombatSite;
use App\Models\Read\AnomaliTagihanPln;
use App\Models\SewaLahanRenewal;
use App\Models\SiteMonthlyMetric;
use App\Support\LeaseStatus;
use App\Support\ReportDataVersion;
use Illuminate\Support\Facades\Cache;
use RuntimeException;

/**
 * Points for the Infrastructure overview map. Coordinates come only from the
 * latitude/longitude already stored on Sewa Lahan and Combat rows; nothing is
 * geocoded or imported. One point per Site ID and category, using the
 * contract with the latest end date.
 */
class SiteMapService
{
    private const LATITUDE_KEYS = ['latitude', 'lat'];

    private const LONGITUDE_KEYS = ['longitude', 'longtitude', 'lng', 'lon'];

    private const CATEGORIES = [
        'sewa_lahan' => [SewaLahanRenewal::class, 'Sewa Lahan'],
        'combat' => [CombatSite::class, 'Combat'],
    ];

    public function __construct(
        private readonly SiteStatusSummaryService $siteStatus,
        private readonly PatternAnomalyService $patterns,
    ) {
    }

    /**
     * @return array{points: list<array>, totals: array<string, int>, without_coordinates: array<string, int>}
     */
    public function points(): array
    {
        return Cache::remember('site-map.v1.'.ReportDataVersion::current(), 3600, fn (): array => $this->compute());
    }

    private function compute(): array
    {
        $lossSites = $this->lossSites();
        $billSites = $this->billAnomalySites();
        $points = [];
        $totals = [];
        $missing = [];

        foreach (self::CATEGORIES as $category => [$model, $label]) {
            $bySite = [];
            foreach ($model::query()->get(['id', 'site_code', 'site_name', 'source_details', 'end_date_baru', 'end_date_lama']) as $row) {
                $code = strtoupper(trim((string) $row->site_code));
                if ($code === '') {
                    continue;
                }
                $end = $row->end_date_baru ?? $row->end_date_lama;
                $coordinates = self::coordinates((array) $row->source_details);
                $site = $bySite[$code] ?? null;
                if ($site === null || ($end !== null && ($site['end'] === null || $end->gt($site['end'])))) {
                    $bySite[$code] = [
                        'name' => $row->site_name ?: ($site['name'] ?? null),
                        'end' => $end,
                        'coordinates' => $coordinates ?? ($site['coordinates'] ?? null),
                    ];
                } elseif ($site['coordinates'] === null && $coordinates !== null) {
                    $bySite[$code]['coordinates'] = $coordinates;
                }
            }

            $totals[$category] = count($bySite);
            $missing[$category] = 0;
            foreach ($bySite as $code => $site) {
                if ($site['coordinates'] === null) {
                    $missing[$category]++;

                    continue;
                }
                $points[] = [
                    'site_id' => $code,
                    'site_name' => $site['name'],
                    'category' => $category,
                    'category_label' => $label,
                    'lat' => $site['coordinates'][0],
                    'lon' => $site['coordinates'][1],
                    'lease_status' => LeaseStatus::fromEndDate($site['end']),
                    'end_date' => $site['end']?->format('Y-m-d'),
                    'loss' => isset($lossSites[$code]),
                    'bill_anomaly' => isset($billSites[$code]),
                ];
            }
        }

        return ['points' => $points, 'totals' => $totals, 'without_coordinates' => $missing];
    }

    /**
     * Read a coordinate pair from source details, accepting the key spellings
     * used by the uploads and decimal commas. (0, 0) and out-of-range values
     * are rejected.
     *
     * @return array{0: float, 1: float}|null
     */
    public static function coordinates(array $details): ?array
    {
        $normalized = [];
        foreach ($details as $key => $value) {
            $normalized[strtolower(trim((string) $key))] = $value;
        }
        $lat = self::number($normalized, self::LATITUDE_KEYS);
        $lon = self::number($normalized, self::LONGITUDE_KEYS);
        if ($lat === null || $lon === null || abs($lat) > 90 || abs($lon) > 180 || ($lat == 0.0 && $lon == 0.0)) {
            return null;
        }

        return [round($lat, 6), round($lon, 6)];
    }

    private static function number(array $values, array $keys): ?float
    {
        foreach ($keys as $key) {
            $value = $values[$key] ?? null;
            if (is_string($value)) {
                $value = trim($value);
                if (! str_contains($value, '.') && substr_count($value, ',') === 1) {
                    $value = str_replace(',', '.', $value);
                }
            }
            if (is_numeric($value)) {
                return (float) $value;
            }
        }

        return null;
    }

    /** @return array<string, true> Site IDs with a loss in the latest P&L period (anomalous rows excluded). */
    private function lossSites(): array
    {
        try {
            [$month, $year] = $this->siteStatus->latestPeriod();
        } catch (RuntimeException) {
            return [];
        }

        return SiteMonthlyMetric::query()
            ->join('sites', 'sites.id', '=', 'site_monthly_metrics.site_id')
            ->where('site_monthly_metrics.tahun', $year)
            ->where('site_monthly_metrics.bulan', $month)
            ->where('site_monthly_metrics.is_anomaly', false)
            ->where('site_monthly_metrics.profit_loss', '<', 0)
            ->selectRaw('DISTINCT UPPER(TRIM(sites.site_id)) AS code')
            ->pluck('code')
            ->flip()
            ->map(fn () => true)
            ->all();
    }

    /** @return array<string, true> Site IDs with an Anomali Pola or a >50% increase in the latest bill period. */
    private function billAnomalySites(): array
    {
        $codes = [];
        foreach (['pln', 'inbuilding'] as $source) {
            foreach ($this->patterns->detect($source)['rows'] as $row) {
                $codes[$row['site_id']] = true;
            }
        }
        $latest = AnomaliTagihanPln::query()->selectRaw('MAX(tahun * 12 + bulan) AS period')->value('period');
        if ($latest !== null) {
            AnomaliTagihanPln::query()
                ->where('kenaikan_persen', '>', 50)
                ->whereRaw('tahun * 12 + bulan = ?', [(int) $latest])
                ->selectRaw('DISTINCT UPPER(TRIM(site_id)) AS code')
                ->pluck('code')
                ->each(function ($code) use (&$codes): void {
                    $codes[$code] = true;
                });
        }

        return $codes;
    }
}
