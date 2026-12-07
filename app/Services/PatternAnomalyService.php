<?php

namespace App\Services;

use App\Support\ReportDataVersion;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * "Anomali Pola": compares each PLN account's (or Inbuilding site's) latest
 * bill with the median of its own previous months, using a robust score
 * (median absolute deviation). Unlike the >50% month-over-month rule it
 * catches steady sites that suddenly rise and ignores sites that always
 * fluctuate. It reads the same effective payment views as the >50% rule.
 */
class PatternAnomalyService
{
    /** source => [view, amount column, has account] */
    private const SOURCES = [
        'pln' => ['payment_pln_effective', 'harga', true],
        'inbuilding' => ['payment_ibc_effective', 'jumlah_tagihan', false],
    ];

    /** MAD × 1.4826 approximates the standard deviation of normal data. */
    private const MAD_TO_SIGMA = 1.4826;

    /** Floor for the spread so perfectly flat histories do not divide by ~0. */
    private const MIN_SPREAD_RATIO = 0.05;

    /**
     * @return array{evaluated: int, rows: list<array{site_id: string, id_pelanggan: ?string, site_name: ?string,
     *     period: string, current: float, median: float, increase_percent: float, score: float,
     *     history_months: int, previous: ?float, month_over_month_percent: ?float, over_50_rule: bool}>}
     */
    public function detect(string $source): array
    {
        if (! isset(self::SOURCES[$source])) {
            throw new InvalidArgumentException("Unknown pattern anomaly source [{$source}].");
        }

        $settings = config('anomaly.pattern');

        return Cache::remember(
            'pattern-anomaly.v1.'.$source.'.'.ReportDataVersion::current().'.'.md5(json_encode($settings)),
            3600,
            fn (): array => $this->compute($source, $settings)
        );
    }

    private function compute(string $source, array $settings): array
    {
        [$view, $amountColumn, $hasAccount] = self::SOURCES[$source];
        $window = max(1, (int) $settings['window_months']);
        $minHistory = max(2, (int) $settings['min_history_months']);

        $latest = DB::table($view)->whereNotNull('tahun')->whereBetween('bulan', [1, 12])
            ->selectRaw('MAX(tahun * 12 + bulan) AS period')->value('period');
        if ($latest === null) {
            return ['evaluated' => 0, 'rows' => []];
        }
        $latest = (int) $latest;

        $query = DB::table($view)
            ->whereNotNull('tahun')->whereBetween('bulan', [1, 12])
            ->whereRaw('tahun * 12 + bulan >= ?', [$latest - $window - (int) $settings['max_staleness_months']])
            ->selectRaw('UPPER(TRIM(site_id)) AS code, tahun * 12 + bulan AS period, MAX(site_name) AS site_name, SUM('.$amountColumn.') AS amount')
            ->groupByRaw('UPPER(TRIM(site_id)), tahun, bulan')
            ->orderByRaw('code, period');
        if ($hasAccount) {
            $query->selectRaw('UPPER(TRIM(id_pelanggan)) AS account')->groupByRaw('UPPER(TRIM(id_pelanggan))');
        }

        $series = [];
        foreach ($query->cursor() as $row) {
            $key = $row->code.'|'.($row->account ?? '');
            $series[$key]['code'] = $row->code;
            $series[$key]['account'] = $row->account ?? null;
            $series[$key]['site_name'] = $row->site_name ?: ($series[$key]['site_name'] ?? null);
            $series[$key]['points'][(int) $row->period] = (float) $row->amount;
        }

        $rows = [];
        $evaluated = 0;
        foreach ($series as $item) {
            $result = $this->evaluate($item, $latest, $window, $minHistory, $settings);
            if ($result === null) {
                continue;
            }
            $evaluated++;
            if ($result['flagged']) {
                unset($result['flagged']);
                $rows[] = $result;
            }
        }
        usort($rows, fn (array $a, array $b): int => $b['score'] <=> $a['score']);

        return ['evaluated' => $evaluated, 'rows' => $rows];
    }

    /** @return array<string, mixed>|null null when the series cannot be judged */
    private function evaluate(array $item, int $latest, int $window, int $minHistory, array $settings): ?array
    {
        $points = $item['points'];
        $current = (int) max(array_keys($points));
        if ($current < $latest - (int) $settings['max_staleness_months']) {
            return null;
        }
        $history = array_values(array_filter(
            $points,
            fn (int $period): bool => $period < $current && $period >= $current - $window,
            ARRAY_FILTER_USE_KEY
        ));
        $history = array_values(array_filter($history, fn (float $amount): bool => $amount > 0));
        if (count($history) < $minHistory) {
            return null;
        }

        $amount = $points[$current];
        $median = self::median($history);
        if ($median <= 0) {
            return null;
        }
        $mad = self::median(array_map(fn (float $value): float => abs($value - $median), $history));
        $spread = max($mad * self::MAD_TO_SIGMA, $median * self::MIN_SPREAD_RATIO);
        $score = ($amount - $median) / $spread;
        $increase = ($amount - $median) * 100 / $median;
        $previous = $points[$current - 1] ?? null;
        $monthOverMonth = $previous !== null && $previous > 0 ? ($amount - $previous) * 100 / $previous : null;

        return [
            'flagged' => $score >= (float) $settings['min_score'] && $increase >= (float) $settings['min_increase_percent'],
            'site_id' => $item['code'],
            'id_pelanggan' => $item['account'],
            'site_name' => $item['site_name'],
            'period' => sprintf('%02d/%d', ($current - 1) % 12 + 1, intdiv($current - 1, 12)),
            'current' => round($amount, 2),
            'median' => round($median, 2),
            'increase_percent' => round($increase, 1),
            'score' => round($score, 1),
            'history_months' => count($history),
            'previous' => $previous === null ? null : round($previous, 2),
            'month_over_month_percent' => $monthOverMonth === null ? null : round($monthOverMonth, 1),
            'over_50_rule' => $monthOverMonth !== null && $monthOverMonth > 50,
        ];
    }

    /** @param list<float> $values */
    public static function median(array $values): float
    {
        sort($values);
        $count = count($values);
        if ($count === 0) {
            return 0.0;
        }
        $middle = intdiv($count, 2);

        return $count % 2 === 1 ? $values[$middle] : ($values[$middle - 1] + $values[$middle]) / 2;
    }
}
