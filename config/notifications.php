<?php

return [
    /*
    | Peringatan operasional dikirim pagi dan sore pada zona waktu
    | bisnis SIMASTER. Guard per kanal tetap diterapkan agar pemanggilan
    | command secara manual atau dari proses import tidak membuat duplikat.
    */
    'daily_at' => env('NOTIFICATION_DAILY_AT', '08:00'),
    'evening_at' => env('NOTIFICATION_EVENING_AT', '17:00'),
    'timezone' => env('NOTIFICATION_TIMEZONE', 'Asia/Jakarta'),

    /*
    | SLA approval Presales dalam hari kerja (Senin–Jumat). Dokumen yang
    | tertahan pada satu tahap manager selama `presales_reminder_days`
    | mengingatkan manager tahap tersebut; setelah
    | `presales_escalation_days` admin ikut menerima eskalasi.
    */
    'presales_reminder_days' => (int) (env('PRESALES_REMINDER_DAYS') ?: 2),
    'presales_escalation_days' => (int) (env('PRESALES_ESCALATION_DAYS') ?: 5),
];
