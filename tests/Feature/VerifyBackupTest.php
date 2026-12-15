<?php

namespace Tests\Feature;

use App\Console\Commands\VerifyBackup;
use App\Services\PrometheusMetricsService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;
use ZipArchive;

class VerifyBackupTest extends TestCase
{
    private const SCRATCH = 'testing_backup_verify';

    private string $root;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = storage_path('framework/testing/verify-backup-'.bin2hex(random_bytes(4)));
        File::ensureDirectoryExists($this->root);
        config(['backup.verify_database' => null, 'services.telegram.bot_token' => '', 'services.telegram.chat_ids' => '']);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->root);
        parent::tearDown();
    }

    public function test_archive_checks_pass_without_a_restore_database(): void
    {
        $this->artisan('simaster:verify-backup', ['--path' => $this->backup()])
            ->expectsOutputToContain('ZIP, checksum SQL, dan 1 dokumen cocok')
            ->expectsOutputToContain('Restore uji dilewati')
            ->assertSuccessful();

        $this->assertTrue(Cache::get(VerifyBackup::RESULT_KEY)['ok']);
        $this->assertNotNull(Cache::get(VerifyBackup::LAST_OK_KEY));
    }

    public function test_a_changed_sql_file_fails_the_checksum(): void
    {
        $this->artisan('simaster:verify-backup', ['--path' => $this->backup(tamper: true)])
            ->expectsOutputToContain('Checksum database.sql tidak sama')
            ->assertFailed();

        $this->assertFalse(Cache::get(VerifyBackup::RESULT_KEY)['ok']);
        $this->assertNull(Cache::get(VerifyBackup::LAST_OK_KEY));
    }

    public function test_a_missing_document_fails(): void
    {
        $this->artisan('simaster:verify-backup', ['--path' => $this->backup(documents: 2)])
            ->expectsOutputToContain('Jumlah dokumen 1, manifest mencatat 2')
            ->assertFailed();
    }

    public function test_restore_matches_row_counts_and_drops_the_scratch_database(): void
    {
        config(['backup.verify_database' => self::SCRATCH]);

        // sessions differs (volatile table): reported as a note, not a failure.
        $this->artisan('simaster:verify-backup', ['--path' => $this->backup(tables: ['items' => 3, 'sessions' => 2])])
            ->expectsOutputToContain('jumlah baris 2 tabel cocok')
            ->expectsOutputToContain('Catatan (tabel sementara): sessions: restore 1, manifest 2')
            ->assertSuccessful();

        $this->assertFalse($this->scratchExists());
    }

    public function test_a_different_row_count_in_a_data_table_fails(): void
    {
        config(['backup.verify_database' => self::SCRATCH]);

        $this->artisan('simaster:verify-backup', ['--path' => $this->backup(tables: ['items' => 4, 'sessions' => 1])])
            ->expectsOutputToContain('items: restore 3, manifest 4')
            ->assertFailed();

        $this->assertFalse($this->scratchExists());
    }

    public function test_it_refuses_unsafe_restore_targets_and_sql_that_switches_database(): void
    {
        // A table in the application database that an unsafe restore would lose.
        DB::statement('CREATE TABLE IF NOT EXISTS `verify_backup_sentinel` (`id` int)');
        try {
            foreach (['testing', 'scratch_copy'] as $database) {
                config(['backup.verify_database' => $database]);
                $this->artisan('simaster:verify-backup', ['--path' => $this->backup()])
                    ->expectsOutputToContain('mengandung "backup_verify"')
                    ->assertFailed();
            }

            config(['backup.verify_database' => self::SCRATCH]);
            $database = DB::connection()->getDatabaseName();
            $this->artisan('simaster:verify-backup', ['--path' => $this->backup(sql: "USE `{$database}`;\nDROP TABLE `verify_backup_sentinel`;\n")])
                ->expectsOutputToContain('SQL berisi USE/CREATE DATABASE')
                ->assertFailed();

            $this->assertTrue(DB::connection()->getSchemaBuilder()->hasTable('verify_backup_sentinel'));
            $this->assertFalse($this->scratchExists());
        } finally {
            DB::statement('DROP TABLE IF EXISTS `verify_backup_sentinel`');
        }
    }

    public function test_the_latest_scheduled_backup_is_used_and_the_result_is_sent_and_exposed(): void
    {
        config([
            'services.telegram.bot_token' => '123:abc', 'services.telegram.chat_ids' => '-100',
            'services.metrics.token' => 'metrics-token-0123456789abcdef',
        ]);
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true])]);
        $scheduled = storage_path('app/backups/scheduled');
        $folder = $scheduled.'/29991231-235959-abcdef';
        File::ensureDirectoryExists($folder);
        try {
            File::copy($this->backup(), $folder.'/simaster-data.zip');

            $this->artisan('simaster:verify-backup', ['--notify' => true])
                ->expectsOutputToContain('29991231-235959-abcdef')
                ->assertSuccessful();
        } finally {
            File::deleteDirectory($folder);
        }

        Http::assertSent(fn ($request) => str_contains((string) $request['text'], 'Backup SIMAWAR terverifikasi')
            && str_contains((string) $request['text'], '29991231-235959-abcdef'));

        $metrics = app(PrometheusMetricsService::class)->render();
        $this->assertStringContainsString("simawar_backup_verify_ok 1\n", $metrics);
        $this->assertMatchesRegularExpression('/^simawar_backup_last_verified_timestamp_seconds \d+$/m', $metrics);
    }

    /** A small archive in the format simaster:backup writes. */
    private function backup(array $tables = ['items' => 3, 'sessions' => 1], bool $tamper = false, int $documents = 1, ?string $sql = null): string
    {
        $sql ??= "CREATE TABLE `items` (`id` int NOT NULL, PRIMARY KEY (`id`));\n"
            ."INSERT INTO `items` VALUES (1),(2),(3);\n"
            ."CREATE TABLE `sessions` (`id` varchar(10) NOT NULL);\n"
            ."INSERT INTO `sessions` VALUES ('a');\n";
        $folder = $this->root.'/'.bin2hex(random_bytes(3));
        File::ensureDirectoryExists($folder);
        $path = $folder.'/simaster-data.zip';

        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::CREATE);
        $zip->addFromString('database.sql', $tamper ? $sql.'-- changed' : $sql);
        $zip->addFromString('storage/app/private/documents/bapss.pdf', '%PDF-1.4');
        $zip->addFromString('manifest.json', json_encode([
            'sql_sha256' => hash('sha256', $sql), 'document_files' => $documents, 'tables' => $tables,
        ]));
        $zip->close();

        return $path;
    }

    private function scratchExists(): bool
    {
        return DB::table('information_schema.schemata')->where('schema_name', self::SCRATCH)->exists();
    }
}
