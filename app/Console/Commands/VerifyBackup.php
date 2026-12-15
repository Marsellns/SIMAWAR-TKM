<?php

namespace App\Console\Commands;

use App\Services\TelegramNotifier;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use RuntimeException;
use Symfony\Component\Process\Process;
use Throwable;
use ZipArchive;

/**
 * Proves that a `simaster:backup` archive can be restored: ZIP integrity,
 * the SQL checksum and document count from its manifest, and, when a
 * verification database is configured, a real restore into that database
 * with row counts compared per table. The live database is never written.
 */
class VerifyBackup extends Command
{
    protected $signature = 'simaster:verify-backup
        {--path= : Folder backup atau file simaster-data.zip (default: backup terjadwal terbaru)}
        {--notify : Kirim hasil ke Telegram}';

    protected $description = 'Verifikasi backup: ZIP, checksum SQL, dokumen, dan restore uji ke database sementara';

    /** Cache key of the last result, read by /api/metrics. */
    public const RESULT_KEY = 'simawar:backup:verify-result';

    /** Cache key of the time of the last successful verification. */
    public const LAST_OK_KEY = 'simawar:backup:verified-at';

    /**
     * Tables that change while the backup runs (sessions, cache, queue); a
     * different row count in these is expected and reported only as a note.
     */
    private const VOLATILE_TABLES = ['cache', 'cache_locks', 'sessions', 'jobs', 'job_batches', 'failed_jobs'];

    /** @var list<string> */
    private array $notes = [];

    public function handle(TelegramNotifier $telegram): int
    {
        $this->notes = [];
        $backup = null;
        $workDir = null;
        try {
            $zipPath = $this->archivePath();
            $backup = basename(dirname($zipPath));
            $this->line('Backup: '.$zipPath);

            $workDir = storage_path('app/backups/.verify-'.bin2hex(random_bytes(4)));
            File::ensureDirectoryExists($workDir, 0700);
            [$manifest, $sqlPath] = $this->checkArchive($zipPath, $workDir);

            $database = config('backup.verify_database');
            if (filled($database)) {
                $this->restoreAndCount((string) $database, $sqlPath, $manifest['tables']);
            } else {
                $this->notes[] = 'Restore uji dilewati: BACKUP_VERIFY_DATABASE belum diisi.';
            }

            $this->remember(true);
            foreach ($this->notes as $note) {
                $this->line($note);
            }
            $this->info('Backup terverifikasi.');
            $this->notify($telegram, true, $backup, count($manifest['tables']));

            return self::SUCCESS;
        } catch (Throwable $exception) {
            $this->remember(false);
            $this->error('Verifikasi backup gagal: '.$exception->getMessage());
            $this->notify($telegram, false, $backup, null, $exception->getMessage());

            return self::FAILURE;
        } finally {
            if ($workDir !== null) {
                File::deleteDirectory($workDir);
            }
        }
    }

    private function archivePath(): string
    {
        $path = $this->option('path');
        if (filled($path)) {
            $path = is_dir($path) ? rtrim($path, '/\\').'/simaster-data.zip' : $path;
            if (! is_file($path)) {
                throw new RuntimeException('Arsip tidak ditemukan: '.$path);
            }

            return $path;
        }

        $folders = collect(File::directories(storage_path('app/backups/scheduled')))
            ->filter(fn (string $dir): bool => preg_match('/^\d{8}-\d{6}-[0-9a-f]{6}$/', basename($dir)) === 1
                && is_file($dir.'/simaster-data.zip'))
            ->sortBy(fn (string $dir): string => basename($dir));
        if ($folders->isEmpty()) {
            throw new RuntimeException('Belum ada backup terjadwal di storage/app/backups/scheduled.');
        }

        return $folders->last().'/simaster-data.zip';
    }

    /**
     * ZIP consistency, manifest, SQL checksum, and document count.
     *
     * @return array{0: array{sql_sha256: string, document_files: int, tables: array<string, int>}, 1: string}
     */
    private function checkArchive(string $zipPath, string $workDir): array
    {
        $zip = new ZipArchive;
        if ($zip->open($zipPath, ZipArchive::CHECKCONS) !== true) {
            throw new RuntimeException('ZIP rusak atau tidak konsisten.');
        }
        try {
            $manifest = json_decode((string) $zip->getFromName('manifest.json'), true);
            if (! is_array($manifest) || ! is_string($manifest['sql_sha256'] ?? null) || ! is_array($manifest['tables'] ?? null)) {
                throw new RuntimeException('manifest.json tidak ada atau tidak lengkap.');
            }

            $documents = 0;
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $name = (string) $zip->getNameIndex($i);
                if (str_starts_with($name, 'storage/app/') && ! str_ends_with($name, '/')) {
                    $documents++;
                }
            }
            if ($documents !== (int) ($manifest['document_files'] ?? -1)) {
                throw new RuntimeException("Jumlah dokumen {$documents}, manifest mencatat ".($manifest['document_files'] ?? '?').'.');
            }

            $input = $zip->getStream('database.sql');
            if ($input === false) {
                throw new RuntimeException('database.sql tidak ada di arsip.');
            }
            $sqlPath = $workDir.'/database.sql';
            $output = fopen($sqlPath, 'wb');
            stream_copy_to_stream($input, $output);
            fclose($input);
            fclose($output);
        } finally {
            $zip->close();
        }

        if (! hash_equals($manifest['sql_sha256'], hash_file('sha256', $sqlPath))) {
            throw new RuntimeException('Checksum database.sql tidak sama dengan manifest.');
        }
        $this->line('ZIP, checksum SQL, dan '.$documents.' dokumen cocok dengan manifest.');

        return [$manifest, $sqlPath];
    }

    /** @param  array<string, int>  $expected */
    private function restoreAndCount(string $database, string $sqlPath, array $expected): void
    {
        $default = (string) config('database.default');
        $config = config('database.connections.'.$default);
        if (preg_match('/^[A-Za-z0-9_]+$/', $database) !== 1 || ! str_contains($database, 'backup_verify')) {
            throw new RuntimeException('BACKUP_VERIFY_DATABASE harus hanya huruf/angka/underscore dan mengandung "backup_verify".');
        }
        if (strcasecmp($database, (string) $config['database']) === 0) {
            throw new RuntimeException('BACKUP_VERIFY_DATABASE tidak boleh sama dengan database aplikasi.');
        }
        $this->assertSqlStaysInTarget($sqlPath);

        DB::statement('DROP DATABASE IF EXISTS `'.$database.'`');
        DB::statement('CREATE DATABASE `'.$database.'` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
        try {
            $arguments = ['mysql', '--host='.$config['host'], '--port='.($config['port'] ?? 3306),
                '--user='.$config['username'], '--default-character-set=utf8mb4'];
            if (! empty($config['unix_socket'])) {
                $arguments[] = '--socket='.$config['unix_socket'];
            }
            $arguments[] = $database;
            // As in simaster:backup, the password travels in the environment only.
            $process = new Process($arguments, base_path(), ['MYSQL_PWD' => (string) $config['password']]);
            $process->setInput(fopen($sqlPath, 'rb'));
            $process->setTimeout(1800);
            $process->run();
            if (! $process->isSuccessful()) {
                throw new RuntimeException('Restore SQL gagal: '.trim($process->getErrorOutput()));
            }

            config(['database.connections.backup_verify' => [...$config, 'database' => $database]]);
            DB::purge('backup_verify');
            $restored = DB::connection('backup_verify');
            $mismatches = [];
            foreach ($expected as $table => $count) {
                $actual = $restored->getSchemaBuilder()->hasTable($table) ? $restored->table($table)->count() : null;
                if ($actual === (int) $count) {
                    continue;
                }
                $line = $table.': restore '.($actual ?? 'tabel tidak ada').', manifest '.$count;
                if ($actual !== null && in_array($table, self::VOLATILE_TABLES, true)) {
                    $this->notes[] = 'Catatan (tabel sementara): '.$line;
                } else {
                    $mismatches[] = $line;
                }
            }
            if ($mismatches !== []) {
                throw new RuntimeException('Jumlah baris berbeda. Penulisan data saat backup berjalan juga dapat menyebabkannya; periksa: '
                    .implode('; ', array_slice($mismatches, 0, 10)));
            }
            $this->line('Restore uji ke `'.$database.'` berhasil; jumlah baris '.count($expected).' tabel cocok.');
        } finally {
            DB::purge('backup_verify');
            DB::statement('DROP DATABASE IF EXISTS `'.$database.'`');
        }
    }

    /** A dump of one database has no USE or CREATE DATABASE; refuse anything that would switch away. */
    private function assertSqlStaysInTarget(string $sqlPath): void
    {
        $handle = fopen($sqlPath, 'rb');
        try {
            while (($line = fgets($handle)) !== false) {
                if (preg_match('/^\s*(?:\/\*!\d+\s*)?(?:USE\s|CREATE\s+(?:DATABASE|SCHEMA)\b)/i', $line) === 1) {
                    throw new RuntimeException('SQL berisi USE/CREATE DATABASE; restore uji dibatalkan agar database lain tidak tertulis.');
                }
            }
        } finally {
            fclose($handle);
        }
    }

    private function remember(bool $ok): void
    {
        try {
            Cache::forever(self::RESULT_KEY, ['ok' => $ok, 'at' => now()->timestamp]);
            if ($ok) {
                Cache::forever(self::LAST_OK_KEY, now()->timestamp);
            }
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    private function notify(TelegramNotifier $telegram, bool $ok, ?string $backup, ?int $tables, ?string $error = null): void
    {
        if (! $this->option('notify') || ! $telegram->enabled()) {
            return;
        }
        $lines = $ok
            ? ['✅ <b>Backup SIMAWAR terverifikasi</b>', 'Arsip: '.e((string) $backup),
                filled(config('backup.verify_database')) ? 'Restore uji: '.$tables.' tabel cocok dengan manifest.' : 'Restore uji tidak dijalankan (BACKUP_VERIFY_DATABASE kosong).']
            : ['❌ <b>Verifikasi backup SIMAWAR gagal</b>', 'Arsip: '.e($backup ?? '-'), e(mb_strimwidth((string) $error, 0, 1500, '…'))];
        foreach ($this->notes as $note) {
            $lines[] = e($note);
        }
        $telegram->sendMessage(implode("\n", $lines));
    }
}
