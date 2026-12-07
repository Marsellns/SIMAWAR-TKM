<?php

namespace Tests\Feature;

use App\Console\Commands\BackupForDeployment;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

class ScheduledBackupTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = storage_path('framework/testing/backup-rotation-'.bin2hex(random_bytes(4)));
        File::ensureDirectoryExists($this->root);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->root);
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    public function test_rotation_removes_only_expired_backup_folders(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-20 01:00:00'));
        foreach ([
            '20261130-010000-aaaaaa', // expired
            '20261205-010000-bbbbbb', // expired (15 days)
            '20261207-010000-cccccc', // within 14 days
            '20261220-010000-dddddd', // created by this run
            'manual-keep',            // not a backup folder name
            '20261101-010000-XYZ',    // malformed suffix: never touched
        ] as $folder) {
            File::ensureDirectoryExists($this->root.'/'.$folder);
            File::put($this->root.'/'.$folder.'/simaster-data.zip', 'zip');
        }
        // Even an old folder is kept when it is the archive of this run.
        File::ensureDirectoryExists($this->root.'/20261001-010000-eeeeee');

        $removed = BackupForDeployment::pruneScheduledBackups($this->root, 14, '20261001-010000-eeeeee');

        $this->assertSame(2, $removed);
        $this->assertSame([
            '20261001-010000-eeeeee', '20261101-010000-XYZ', '20261207-010000-cccccc',
            '20261220-010000-dddddd', 'manual-keep',
        ], collect(File::directories($this->root))->map(fn ($path) => basename($path))->sort()->values()->all());
    }

    public function test_keep_days_requires_the_scheduled_folder(): void
    {
        $this->artisan('simaster:backup', ['--keep-days' => 3])->assertFailed();
    }
}
