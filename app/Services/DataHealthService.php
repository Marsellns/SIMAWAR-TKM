<?php

namespace App\Services;

use App\Support\ReportDataVersion;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;

/**
 * Data Health: is each source up to date, and do the stored rows agree with
 * their masters? Every check only reads the database and reports what it
 * finds with example rows; nothing is corrected automatically.
 *
 * Results are cached per report data version and day, so an upload or edit
 * (which changes the version) is reflected on the next read.
 */
class DataHealthService
{
    public const STATUS_OK = 'ok';

    public const STATUS_LATE = 'late';

    public const STATUS_EMPTY = 'empty';

    /** Same rule as the electricity dashboards for inactive sites. */
    private const ACTIVE_SITE = "(status_aktif_site IS NULL OR LOWER(TRIM(status_aktif_site)) NOT IN ('tidak aktif', 'inactive', 'off air'))";

    /** key => [English label, Indonesian label, unit (Indonesian), what it means] */
    public const CHECKS = [
        'payment_pln_unknown_account' => [
            'Payment PLN accounts missing from the Listrik PLN master',
            'Rekening Payment PLN tidak ada di master Listrik PLN',
            'rekening',
            'These payments have no master row, so they have no NOP and are left out of NOP filters and per-site views.',
        ],
        'payment_ibc_unknown_site' => [
            'Payment IBC sites missing from the Listrik Inbuilding master',
            'Site Payment IBC tidak ada di master Listrik Inbuilding',
            'site',
            'Payments are counted in the amount but left out of the Inbuilding coverage percentage.',
        ],
        'listrik_pln_missing_nop' => [
            'Active Listrik PLN accounts without NOP',
            'Rekening Listrik PLN aktif tanpa NOP',
            'rekening',
            'These accounts do not appear when a dashboard is filtered by NOP.',
        ],
        'pnl_site_missing_nop' => [
            'P&L sites in the latest period without a Site Owner NOP',
            'Site P&L periode terbaru tanpa NOP Site Owner',
            'site',
            'These sites do not appear when P&L is filtered by NOP.',
        ],
        'duplicate_payment_pln' => [
            'Duplicate Payment PLN rows (account, site, month)',
            'Duplikat Payment PLN (rekening, site, bulan)',
            'kunci',
            'The same account, site and month is stored more than once (the table has no unique key), so totals count it more than once.',
        ],
        'duplicate_payment_ibc' => [
            'Duplicate Payment IBC invoices (site, month, invoice)',
            'Duplikat invoice Payment IBC (site, bulan, invoice)',
            'kunci',
            'The same invoice is stored more than once, so totals count it more than once.',
        ],
        'invalid_period' => [
            'Rows with an invalid or future month',
            'Baris dengan bulan tidak valid atau di masa depan',
            'baris',
            'Month outside 1–12, empty year, or a month after the current one. These rows are left out of, or distort, monthly charts.',
        ],
    ];

    /**
     * @return array{
     *     generated_at: string,
     *     current_period: string,
     *     periodic: list<array{key: string, label: string, table: string, latest: ?string, lag_months: ?int, max_lag_months: int, status: string}>,
     *     snapshots: list<array{key: string, label: string, rows: int, updated_at: ?string, age_days: ?int, max_age_days: ?int, status: string}>,
     *     quality: list<array{key: string, label: string, label_id: string, unit: string, description: string, count: int, sample: list<array<string, mixed>>}>
     * }
     */
    public function report(?CarbonInterface $now = null): array
    {
        $now = CarbonImmutable::instance($now ?? now())->setTimezone($this->timezone());
        $settings = config('data_health');

        return Cache::remember(
            'data-health.v1.'.ReportDataVersion::current().'.'.$now->format('Y-m-d').'.'.md5(json_encode($settings)),
            3600,
            fn (): array => $this->compute($now, $settings)
        );
    }

    /**
     * Numbers for the digest and /api/metrics: late datasets, and quality
     * checks that found something.
     *
     * @return array{data_late: int, data_quality: int}
     */
    public function counts(?CarbonInterface $now = null): array
    {
        $report = $this->report($now);

        return [
            'data_late' => count($this->late($report)),
            'data_quality' => count($this->findings($report)),
        ];
    }

    /** Periodic datasets and snapshots that are late. */
    public function late(array $report): array
    {
        return array_values(array_filter(
            [...$report['periodic'], ...$report['snapshots']],
            fn (array $item): bool => $item['status'] === self::STATUS_LATE
        ));
    }

    /** Quality checks that found at least one row. */
    public function findings(array $report): array
    {
        return array_values(array_filter($report['quality'], fn (array $check): bool => $check['count'] > 0));
    }

    /**
     * Every row of one quality check (up to the export limit), for download.
     *
     * @return list<array<string, mixed>>
     */
    public function rows(string $check, ?CarbonInterface $now = null): array
    {
        if (! isset(self::CHECKS[$check])) {
            throw new InvalidArgumentException("Unknown data health check [{$check}].");
        }
        $now = CarbonImmutable::instance($now ?? now())->setTimezone($this->timezone());
        $query = $this->checkQuery($check, $this->periodIndex($now));

        return $query === null ? [] : $this->toArrays($query->limit(max(1, (int) config('data_health.export_rows', 5000)))->get());
    }

    private function compute(CarbonImmutable $now, array $settings): array
    {
        $current = $this->periodIndex($now);

        $periodic = [];
        foreach ($settings['periodic'] as $key => $dataset) {
            $periodic[] = $this->periodic($key, $dataset, $current);
        }

        $snapshots = [];
        foreach ($settings['snapshots'] as $table => $snapshot) {
            $snapshots[] = $this->snapshot($table, $snapshot, $now);
        }

        $sampleRows = max(1, (int) ($settings['sample_rows'] ?? 20));
        $quality = [];
        foreach (self::CHECKS as $key => [$label, $labelId, $unit, $description]) {
            $query = $this->checkQuery($key, $current);
            $quality[] = [
                'key' => $key,
                'label' => $label,
                'label_id' => $labelId,
                'unit' => $unit,
                'description' => $description,
                'count' => $query === null ? 0 : DB::query()->fromSub($query, 'finding')->count(),
                'sample' => $query === null ? [] : $this->toArrays((clone $query)->limit($sampleRows)->get()),
            ];
        }

        return [
            'generated_at' => $now->toIso8601String(),
            'current_period' => $this->periodLabel($current),
            'periodic' => $periodic,
            'snapshots' => $snapshots,
            'quality' => $quality,
        ];
    }

    private function periodic(string $key, array $dataset, int $current): array
    {
        $item = [
            'key' => $key,
            'label' => $dataset['label'],
            'table' => $dataset['table'],
            'latest' => null,
            'lag_months' => null,
            'max_lag_months' => max(0, (int) $dataset['max_lag_months']),
            'status' => self::STATUS_EMPTY,
        ];
        if (! Schema::hasTable($dataset['table'])) {
            return $item;
        }

        // Future months are reported by the invalid_period check; they must
        // not make an overdue dataset look up to date.
        $latest = DB::table($dataset['table'])
            ->when($dataset['where'] ?? null, fn (Builder $query, string $where) => $query->whereRaw($where))
            ->whereNotNull('tahun')->whereBetween('bulan', [1, 12])
            ->whereRaw('tahun * 12 + bulan - 1 <= ?', [$current])
            ->selectRaw('MAX(tahun * 12 + bulan - 1) AS period')
            ->value('period');
        if ($latest === null) {
            return $item;
        }

        $lag = $current - (int) $latest;

        return [
            ...$item,
            'latest' => $this->periodLabel((int) $latest),
            'lag_months' => $lag,
            'status' => $lag > $item['max_lag_months'] ? self::STATUS_LATE : self::STATUS_OK,
        ];
    }

    private function snapshot(string $table, array $snapshot, CarbonImmutable $now): array
    {
        $maxAge = $snapshot['max_age_days'] ?? null;
        $item = [
            'key' => $table,
            'label' => $snapshot['label'],
            'rows' => 0,
            'updated_at' => null,
            'age_days' => null,
            'max_age_days' => $maxAge === null ? null : (int) $maxAge,
            'status' => self::STATUS_EMPTY,
        ];
        if (! Schema::hasTable($table)) {
            return $item;
        }

        $stats = DB::table($table)->selectRaw('COUNT(*) AS row_count, MAX(updated_at) AS updated_at')->first();
        if ((int) $stats->row_count === 0) {
            return $item;
        }

        $updatedAt = $stats->updated_at === null ? null
            : CarbonImmutable::parse($stats->updated_at, (string) config('app.timezone'))->setTimezone($this->timezone());
        $age = $updatedAt === null ? null : (int) $updatedAt->startOfDay()->diffInDays($now->startOfDay());

        return [
            ...$item,
            'rows' => (int) $stats->row_count,
            'updated_at' => $updatedAt?->toIso8601String(),
            'age_days' => $age,
            'status' => $item['max_age_days'] !== null && ($age === null || $age > $item['max_age_days'])
                ? self::STATUS_LATE : self::STATUS_OK,
        ];
    }

    /** One finding per row; null when a table it needs does not exist. */
    private function checkQuery(string $check, int $current): ?Builder
    {
        $tables = match ($check) {
            'payment_pln_unknown_account' => ['payment_pln', 'listrik_pln'],
            'payment_ibc_unknown_site' => ['payment_ibc', 'listrik_inbuilding'],
            'listrik_pln_missing_nop' => ['listrik_pln'],
            'pnl_site_missing_nop' => ['site_monthly_metrics', 'sites', 'site_owners'],
            'duplicate_payment_pln' => ['payment_pln'],
            'duplicate_payment_ibc' => ['payment_ibc'],
            'invalid_period' => ['payment_pln', 'payment_ibc', 'site_monthly_metrics'],
        };
        foreach ($tables as $table) {
            if (! Schema::hasTable($table)) {
                return null;
            }
        }

        return match ($check) {
            // Normalised keys are compared through a de-duplicated derived
            // table, which MySQL indexes, instead of a per-row function scan.
            'payment_pln_unknown_account' => DB::table('payment_pln as p')
                ->leftJoinSub(
                    DB::table('listrik_pln')->selectRaw('DISTINCT UPPER(TRIM(id_pelanggan)) AS account'),
                    'master', 'master.account', '=', DB::raw('UPPER(TRIM(p.id_pelanggan))')
                )
                ->whereNull('master.account')
                ->selectRaw('UPPER(TRIM(p.id_pelanggan)) AS id_pelanggan, MAX(p.site_id) AS site_id, MAX(p.site_name) AS site_name')
                ->selectRaw('COUNT(*) AS payment_rows, MIN(p.tahun * 100 + p.bulan) AS first_period, MAX(p.tahun * 100 + p.bulan) AS last_period')
                ->groupByRaw('UPPER(TRIM(p.id_pelanggan))')
                ->orderByDesc('last_period')->orderBy('id_pelanggan'),

            'payment_ibc_unknown_site' => DB::table('payment_ibc as p')
                ->leftJoinSub(
                    DB::table('listrik_inbuilding')->selectRaw('DISTINCT UPPER(TRIM(site_id)) AS site'),
                    'master', 'master.site', '=', DB::raw('UPPER(TRIM(p.site_id))')
                )
                ->whereNull('master.site')
                ->selectRaw('UPPER(TRIM(p.site_id)) AS site_id, MAX(p.site_name) AS site_name')
                ->selectRaw('COUNT(*) AS payment_rows, MIN(p.tahun * 100 + p.bulan) AS first_period, MAX(p.tahun * 100 + p.bulan) AS last_period')
                ->groupByRaw('UPPER(TRIM(p.site_id))')
                ->orderByDesc('last_period')->orderBy('site_id'),

            'listrik_pln_missing_nop' => DB::table('listrik_pln')
                ->whereRaw("(nop IS NULL OR TRIM(nop) = '')")
                ->whereRaw(self::ACTIVE_SITE)
                ->select(['id_pelanggan', 'site_id', 'site_name', 'status_aktif_site', 'unit_layanan_pln'])
                ->orderBy('site_id')->orderBy('id_pelanggan'),

            'pnl_site_missing_nop' => DB::table('site_monthly_metrics as m')
                ->join('sites as s', 's.id', '=', 'm.site_id')
                ->leftJoinSub(
                    DB::table('site_owners')->whereRaw("nop IS NOT NULL AND TRIM(nop) <> ''")
                        ->selectRaw('DISTINCT UPPER(TRIM(site_code)) AS code'),
                    'owner', 'owner.code', '=', DB::raw('UPPER(TRIM(s.site_id))')
                )
                ->whereNull('owner.code')
                ->whereRaw('m.tahun * 12 + m.bulan - 1 = (SELECT MAX(tahun * 12 + bulan - 1) FROM site_monthly_metrics WHERE tahun * 12 + bulan - 1 <= ?)', [$current])
                ->selectRaw('s.site_id, MAX(s.site_name) AS site_name, MAX(m.tahun * 100 + m.bulan) AS period')
                ->groupBy('s.site_id')
                ->orderBy('s.site_id'),

            'duplicate_payment_pln' => DB::table('payment_pln')
                ->selectRaw('UPPER(TRIM(id_pelanggan)) AS id_pelanggan, UPPER(TRIM(site_id)) AS site_id, tahun * 100 + bulan AS period')
                ->selectRaw('COUNT(*) AS copies, SUM(harga) AS total_harga')
                ->groupByRaw('UPPER(TRIM(id_pelanggan)), UPPER(TRIM(site_id)), tahun, bulan')
                ->havingRaw('COUNT(*) > 1')
                ->orderByDesc('period')->orderBy('id_pelanggan'),

            // Several invoices in one month are expected; only the same
            // invoice number twice is a duplicate. Rows without an invoice
            // are period totals by design and are summed, not flagged.
            'duplicate_payment_ibc' => DB::table('payment_ibc')
                ->whereRaw("invoice IS NOT NULL AND TRIM(invoice) <> ''")
                ->selectRaw('UPPER(TRIM(site_id)) AS site_id, tahun * 100 + bulan AS period, UPPER(TRIM(invoice)) AS invoice')
                ->selectRaw('COUNT(*) AS copies, SUM(jumlah_tagihan) AS total_tagihan')
                ->groupByRaw('UPPER(TRIM(site_id)), tahun, bulan, UPPER(TRIM(invoice))')
                ->havingRaw('COUNT(*) > 1')
                ->orderByDesc('period')->orderBy('site_id'),

            'invalid_period' => $this->invalidPeriods(DB::table('payment_pln as t'), 'payment_pln', 't.site_id', $current)
                ->unionAll($this->invalidPeriods(DB::table('payment_ibc as t'), 'payment_ibc', 't.site_id', $current))
                ->unionAll($this->invalidPeriods(
                    DB::table('site_monthly_metrics as t')->leftJoin('sites as s', 's.id', '=', 't.site_id'),
                    'site_monthly_metrics', 's.site_id', $current
                )),
        };
    }

    private function invalidPeriods(Builder $query, string $table, string $siteColumn, int $current): Builder
    {
        return $query
            ->whereRaw('(t.bulan IS NULL OR t.bulan NOT BETWEEN 1 AND 12 OR t.tahun IS NULL OR t.tahun * 12 + t.bulan - 1 > ?)', [$current])
            ->selectRaw('? AS source_table, t.id AS row_id, '.$siteColumn.' AS site_id, t.bulan, t.tahun', [$table]);
    }

    /** @return list<array<string, mixed>> */
    private function toArrays(iterable $rows): array
    {
        $result = [];
        foreach ($rows as $row) {
            $result[] = (array) $row;
        }

        return $result;
    }

    private function periodIndex(CarbonImmutable $date): int
    {
        return $date->year * 12 + $date->month - 1;
    }

    /** "2026-08" for a month index. */
    private function periodLabel(int $index): string
    {
        return sprintf('%04d-%02d', intdiv($index, 12), $index % 12 + 1);
    }

    private function timezone(): string
    {
        return (string) config('notifications.timezone', 'Asia/Jakarta');
    }
}
