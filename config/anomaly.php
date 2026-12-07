<?php

return [
    /*
    | Anomali Pola: tagihan terbaru tiap rekening PLN / site Inbuilding
    | dibandingkan median tagihannya sendiri pada bulan-bulan sebelumnya.
    | Ini tambahan atas aturan kenaikan >50% dibanding bulan sebelumnya;
    | tabel, Excel, dan email aturan lama tidak berubah.
    */
    'pattern' => [
        // Jumlah bulan riwayat sebelum bulan terbaru yang dipakai sebagai pembanding.
        'window_months' => (int) (env('PATTERN_ANOMALY_WINDOW_MONTHS') ?: 12),
        // Minimal bulan riwayat agar sebuah rekening/site dinilai.
        'min_history_months' => (int) (env('PATTERN_ANOMALY_MIN_HISTORY') ?: 6),
        // Skor robust (kelipatan MAD) minimal agar dianggap anomali.
        'min_score' => (float) (env('PATTERN_ANOMALY_MIN_SCORE') ?: 3.5),
        // Kenaikan minimal terhadap median riwayat, dalam persen.
        'min_increase_percent' => (float) (env('PATTERN_ANOMALY_MIN_INCREASE') ?: 25),
        // Bulan terbaru sebuah rekening harus berada dalam N bulan dari periode data terbaru.
        'max_staleness_months' => 2,
    ],
];
