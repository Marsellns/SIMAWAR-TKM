<?php

/*
| Data Health: kesegaran dan kualitas data operasional.
|
| Semua pemeriksaan hanya membaca database. Tidak ada data yang diubah atau
| dikoreksi otomatis; hasilnya muncul di halaman Data Health, ringkasan
| Telegram pagi/sore, laporan eksekutif, dan /api/metrics.
*/

$monthly = (int) (env('DATA_HEALTH_MAX_LAG_MONTHS') ?: 2);

return [
    /*
    | Dataset bulanan. Periode terbaru = bulan/tahun terbesar yang tidak di
    | masa depan. Dataset dianggap terlambat bila selisihnya dengan bulan
    | berjalan lebih dari `max_lag_months` (2 = pada Desember, data Oktober
    | masih wajar, data September terlambat). Dataset kosong ditampilkan
    | sebagai "belum ada data", bukan terlambat.
    */
    'periodic' => [
        'pnl' => [
            'label' => 'Profit & Loss',
            'table' => 'site_monthly_metrics',
            'max_lag_months' => (int) (env('DATA_HEALTH_PNL_MAX_LAG_MONTHS') ?: $monthly),
        ],
        'payment_pln' => [
            'label' => 'Payment PLN (Centralized)',
            'table' => 'payment_pln',
            'max_lag_months' => (int) (env('DATA_HEALTH_PAYMENT_PLN_MAX_LAG_MONTHS') ?: $monthly),
        ],
        'flagging' => [
            'label' => 'Flagging Listrik All',
            'table' => 'payment_pln_master_monthly',
            // Bulan Flagging dianggap tersedia bila ada pembayaran positif.
            'where' => 'is_paid = 1 AND amount > 0',
            'max_lag_months' => (int) (env('DATA_HEALTH_FLAGGING_MAX_LAG_MONTHS') ?: $monthly),
        ],
        'payment_ibc' => [
            'label' => 'Payment IBC (Inbuilding)',
            'table' => 'payment_ibc',
            'max_lag_months' => (int) (env('DATA_HEALTH_PAYMENT_IBC_MAX_LAG_MONTHS') ?: $monthly),
        ],
    ],

    /*
    | Tabel snapshot tanpa periode: ditampilkan sebagai informasi "terakhir
    | diperbarui" (MAX(updated_at)). Isi `max_age_days` hanya bila tabel itu
    | memang wajib diperbarui berkala; null berarti tidak pernah dianggap
    | terlambat.
    */
    'snapshots' => [
        'listrik_pln' => ['label' => 'Master Listrik PLN', 'max_age_days' => null],
        'listrik_inbuilding' => ['label' => 'Master Listrik Inbuilding', 'max_age_days' => null],
        'sewa_lahan_renewals' => ['label' => 'Sewa Lahan', 'max_age_days' => null],
        'combat_sites' => ['label' => 'Combat', 'max_age_days' => null],
        'recurring_ipas' => ['label' => 'Recurring IPAS', 'max_age_days' => null],
        'recurring_tagihan_ipas' => ['label' => 'Recurring Tagihan IPAS', 'max_age_days' => null],
        'jaknet_contracts' => ['label' => 'Jaknet', 'max_age_days' => null],
        'data_site_unlocks' => ['label' => 'Data Site Unlock', 'max_age_days' => null],
        'bapss' => ['label' => 'BAPSS', 'max_age_days' => null],
        'site_owners' => ['label' => 'Site Owner', 'max_age_days' => null],
        'data_asset_towers' => ['label' => 'Asset Tower', 'max_age_days' => null],
        'po_hq' => ['label' => 'PO HQ', 'max_age_days' => null],
        'equipment_relocation_inventory' => ['label' => 'Inventaris Equipment', 'max_age_days' => null],
    ],

    /* Contoh baris per pemeriksaan kualitas yang ditampilkan dan dikirim. */
    'sample_rows' => 20,

    /* Batas baris pada unduhan Excel satu pemeriksaan. */
    'export_rows' => 5000,
];
