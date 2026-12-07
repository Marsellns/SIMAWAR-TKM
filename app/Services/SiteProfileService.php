<?php

namespace App\Services;

use App\Models\Bapss;
use App\Models\CombatSite;
use App\Models\DataAssetTower;
use App\Models\EquipmentRelocationInventory;
use App\Models\ListrikInbuilding;
use App\Models\ListrikPln;
use App\Models\Read\AnomaliTagihanInbuilding;
use App\Models\Read\AnomaliTagihanPln;
use App\Models\Read\PaymentIbc;
use App\Models\Read\PaymentPln;
use App\Models\SewaLahanRenewal;
use App\Models\Site;
use App\Models\SiteMonthlyMetric;
use App\Models\SiteOwner;
use App\Support\LeaseStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Spatie\Activitylog\Models\Activity;

/**
 * Everything SIMAWAR knows about one Site ID, gathered from every module.
 * Site IDs are matched case- and space-insensitively, like the modules do.
 */
class SiteProfileService
{
    private const ANOMALY_THRESHOLD = 50;

    public static function normalize(string $siteId): string
    {
        return strtoupper(trim($siteId));
    }

    /** @return array<string, mixed>|null null when no module knows this Site ID */
    public function profile(string $siteId): ?array
    {
        $code = self::normalize($siteId);
        if ($code === '') {
            return null;
        }

        $site = $this->bySite(Site::query(), 'site_id', $code)->first();
        $owner = $this->bySite(SiteOwner::query(), 'site_code', $code)->first();
        $metrics = $site
            ? SiteMonthlyMetric::query()->where('site_id', $site->id)->orderByDesc('tahun')->orderByDesc('bulan')->limit(12)->get()
            : collect();

        $profile = [
            'site_id' => $code,
            'site_name' => $owner?->site_name ?: $site?->site_name,
            'identity' => $owner ? $owner->only(['site_class', 'alamat', 'city', 'nop', 'coverage_type', 'status_mla', 'pln_connection', 'capacity', 'id_pel', 'tower_height', 'site_owner']) : [],
            'pnl' => $metrics->map(fn (SiteMonthlyMetric $metric): array => [
                'period' => sprintf('%02d/%d', $metric->bulan, $metric->tahun),
                'revenue' => (float) $metric->revenue,
                'cost' => (float) $metric->cost,
                'profit_loss' => (float) $metric->profit_loss,
                'is_anomaly' => (bool) $metric->is_anomaly,
            ])->all(),
            'sewa_lahan' => $this->leases(SewaLahanRenewal::query(), $code, 'tahun_renewal'),
            'combat' => $this->leases(CombatSite::query(), $code, 'tahun_justi_dirnet'),
            'pln_accounts' => $this->bySite(ListrikPln::query(), 'site_id', $code)->orderBy('id_pelanggan')->get()
                ->map(fn (ListrikPln $account): array => $account->only(['id_pelanggan', 'status_aktif_site', 'daya_va', 'phasa', 'gol_tarif', 'jenis_bayar', 'tp_owner']))
                ->all(),
            'pln_payments' => $this->bySite(PaymentPln::query(), 'site_id', $code)->orderByDesc('tahun')->orderByDesc('bulan')->limit(12)->get()
                ->map(fn ($payment): array => [
                    'period' => sprintf('%02d/%d', $payment->bulan, $payment->tahun),
                    'id_pelanggan' => $payment->id_pelanggan,
                    'amount' => (float) $payment->harga,
                    'status' => $payment->status,
                ])->all(),
            'pln_anomalies' => $this->bySite(AnomaliTagihanPln::query(), 'site_id', $code)
                ->where('kenaikan_persen', '>', self::ANOMALY_THRESHOLD)->orderByDesc('tahun')->orderByDesc('bulan')->limit(5)->get()
                ->map(fn ($row): array => [
                    'period' => sprintf('%02d/%d', $row->bulan, $row->tahun),
                    'previous' => (float) $row->tagihan_sebelumnya,
                    'current' => (float) $row->tagihan_saat_ini,
                    'increase' => (float) $row->kenaikan_persen,
                ])->all(),
            'inbuilding' => ($inbuilding = $this->bySite(ListrikInbuilding::query(), 'site_id', $code)->first())
                ? $inbuilding->only(['status', 'nama_bm', 'telkomsel_tp', 'daya', 'harga_per_kwh'])
                : null,
            'ibc_payments' => $this->bySite(PaymentIbc::query(), 'site_id', $code)->orderByDesc('tahun')->orderByDesc('bulan')->limit(12)->get()
                ->map(fn ($payment): array => [
                    'period' => sprintf('%02d/%d', $payment->bulan, $payment->tahun),
                    'invoice' => $payment->invoice,
                    'amount' => (float) $payment->jumlah_tagihan,
                    'status' => $payment->status,
                ])->all(),
            'ibc_anomalies' => $this->bySite(AnomaliTagihanInbuilding::query(), 'site_id', $code)
                ->where('kenaikan_persen', '>', self::ANOMALY_THRESHOLD)->orderByDesc('periode_saat_ini')->limit(5)->get()
                ->map(fn ($row): array => [
                    'period' => (string) $row->periode_saat_ini,
                    'previous' => (float) $row->tagihan_sebelumnya,
                    'current' => (float) $row->tagihan_saat_ini,
                    'increase' => (float) $row->kenaikan_persen,
                ])->all(),
            'assets' => $this->bySite(DataAssetTower::query(), 'site_id', $code)->orderBy('part_name')->limit(50)->get()
                ->map(fn (DataAssetTower $asset): array => $asset->only(['part_name', 'brand', 'owner', 'site_company', 'ownership_status', 'tower_height']))
                ->all(),
            'equipment_total' => $this->bySite(EquipmentRelocationInventory::query(), 'site_id', $code)->count(),
            'equipment' => $this->bySite(EquipmentRelocationInventory::query(), 'site_id', $code)->orderBy('equipment_group')->limit(20)->get()
                ->map(fn (EquipmentRelocationInventory $item): array => $item->only(['uniq_key', 'equipment_group', 'equipment_type', 'board_name', 'utilization_status', 'safe_to_reloc']))
                ->all(),
            'bapss' => $this->bySite(Bapss::query(), 'site_code', $code)->get()
                ->map(fn (Bapss $document): array => [
                    'tgl_bapss' => $document->tgl_bapss?->format('Y-m-d'),
                    'tgl_dismantle' => $document->tgl_dismantle?->format('Y-m-d'),
                    'remark' => $document->remark,
                    'has_pdf' => filled($document->pdf_bapss) || filled($document->pdf_ba_dismantle),
                ])->all(),
            'activity' => $this->activity($site, $metrics->pluck('id')->all()),
        ];

        $sections = ['identity', 'pnl', 'sewa_lahan', 'combat', 'pln_accounts', 'pln_payments', 'ibc_payments', 'assets', 'equipment', 'bapss'];
        $known = $site !== null || $profile['inbuilding'] !== null
            || collect($sections)->contains(fn (string $section): bool => $profile[$section] !== []);

        return $known ? $profile : null;
    }

    private function bySite(Builder $query, string $column, string $code): Builder
    {
        return $query->whereRaw('UPPER(TRIM('.$query->getModel()->qualifyColumn($column).')) = ?', [$code]);
    }

    private function leases(Builder $query, string $code, string $yearColumn): array
    {
        return $this->bySite($query, 'site_code', $code)->get()
            ->map(function (Model $lease) use ($yearColumn): array {
                $end = $lease->end_date_baru ?? $lease->end_date_lama;

                return [
                    'year' => $lease->{$yearColumn},
                    'status_dokumen' => $lease->status_dokumen,
                    'status_perpanjangan' => $lease->status_perpanjangan,
                    'no_pks' => $lease->no_pks_baru ?: $lease->no_pks_lama,
                    'start_date' => ($lease->start_date_baru ?? $lease->start_date_lama)?->format('Y-m-d'),
                    'end_date' => $end?->format('Y-m-d'),
                    'price' => $lease->harga_baru ?? $lease->harga_lama,
                    'lease_status' => LeaseStatus::fromEndDate($end),
                ];
            })
            ->sortBy('end_date')
            ->values()
            ->all();
    }

    /** Latest audited changes of the site and its P&L rows. */
    private function activity(?Site $site, array $metricIds): array
    {
        if ($site === null) {
            return [];
        }

        return Activity::query()
            ->with('causer')
            ->where(function (Builder $query) use ($site, $metricIds): void {
                $query->where(fn (Builder $inner) => $inner->where('subject_type', Site::class)->where('subject_id', $site->id));
                if ($metricIds !== []) {
                    $query->orWhere(fn (Builder $inner) => $inner->where('subject_type', SiteMonthlyMetric::class)->whereIn('subject_id', $metricIds));
                }
            })
            ->latest('id')
            ->limit(10)
            ->get()
            ->map(fn (Activity $activity): array => [
                'at' => $activity->created_at,
                'user' => $activity->causer?->name,
                'event' => $activity->event,
                'subject' => class_basename((string) $activity->subject_type),
                'changes' => \App\Filament\Pages\ActivityLog::summarize($activity),
            ])
            ->all();
    }
}
