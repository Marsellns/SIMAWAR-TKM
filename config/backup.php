<?php

return [
    /*
    | Backup terjadwal `simaster:backup --scheduled`. Arsip disimpan di
    | storage/app/backups/scheduled dan hanya folder itu yang dirotasi;
    | backup manual saat deploy (storage/app/backups/<timestamp>) tidak
    | pernah dihapus otomatis. Aktif secara default di production.
    */
    // An empty value in .env means "use the default", not "disabled".
    'schedule_enabled' => in_array(env('BACKUP_SCHEDULE_ENABLED'), [null, ''], true)
        ? env('APP_ENV') === 'production'
        : filter_var(env('BACKUP_SCHEDULE_ENABLED'), FILTER_VALIDATE_BOOL),
    'daily_at' => env('BACKUP_DAILY_AT') ?: '01:00',
    'retention_days' => (int) (env('BACKUP_RETENTION_DAYS') ?: 14),
    'failure_email' => env('BACKUP_FAILURE_EMAIL') ?: env('SIMASTER_INITIAL_ADMIN_EMAIL'),

    /*
    | Verifikasi `simaster:verify-backup` setelah backup terjadwal: cek ZIP,
    | checksum SQL, dan jumlah dokumen. Bila `verify_database` diisi, SQL
    | juga di-restore ke database sementara itu lalu jumlah baris tiap tabel
    | dicocokkan dengan manifest, kemudian database sementara dihapus.
    | Nama database wajib mengandung "backup_verify" dan berbeda dari
    | DB_DATABASE, karena isinya dihapus pada setiap verifikasi.
    */
    'verify_enabled' => filter_var(env('BACKUP_VERIFY_ENABLED', false), FILTER_VALIDATE_BOOL),
    'verify_at' => env('BACKUP_VERIFY_AT') ?: '02:30',
    'verify_database' => env('BACKUP_VERIFY_DATABASE') ?: null,
];
