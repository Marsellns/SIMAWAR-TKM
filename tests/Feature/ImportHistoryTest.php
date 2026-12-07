<?php

namespace Tests\Feature;

use App\Filament\Pages\ImportHistory;
use App\Models\ImportRun;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Livewire\Livewire;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\Concerns\CreatesUsersWithRoles;
use Tests\TestCase;

class ImportHistoryTest extends TestCase
{
    use CreatesUsersWithRoles, RefreshDatabase;

    public function test_successful_and_failed_uploads_are_recorded_with_user_rows_and_reason(): void
    {
        $admin = $this->userWithRole('admin');
        $this->actingAs($admin);
        $headers = ['site_code', 'site_name', 'nop'];

        $this->post(route('operations.upload', 'site-owner'), [
            'dataset_file' => $this->workbook('owners.xlsx', $headers, [['site_code' => 'HIST-1', 'site_name' => 'History']]),
        ])->assertSessionHasNoErrors()->assertRedirect();

        // The second row has no Site ID, so the whole file is rejected.
        $this->post(route('operations.upload', 'site-owner'), [
            'dataset_file' => $this->workbook('broken.xlsx', $headers, [['site_code' => 'HIST-2'], ['site_name' => 'No ID']]),
        ])->assertSessionHasErrors('dataset_file');

        [$success, $failed] = ImportRun::query()->orderBy('id')->get()->all();

        $this->assertSame('Site Owner', $success->module);
        $this->assertSame('owners.xlsx', $success->file_name);
        $this->assertSame(ImportRun::STATUS_SUCCESS, $success->status);
        $this->assertSame(1, $success->rows_processed);
        $this->assertSame($admin->id, $success->user_id);
        $this->assertSame($admin->name, $success->user_name);
        $this->assertSame('1 baris disimpan. Data lain tetap tersedia.', $success->summary);
        $this->assertNotNull($success->finished_at);
        $this->assertGreaterThanOrEqual(0, $success->duration_ms);

        $this->assertSame('broken.xlsx', $failed->file_name);
        $this->assertSame(ImportRun::STATUS_FAILED, $failed->status);
        $this->assertNull($failed->rows_processed);
        $this->assertStringContainsString('Baris 3', $failed->error_message);
        // The failed file's valid first row was rolled back, but its history was kept.
        $this->assertDatabaseMissing('site_owners', ['site_code' => 'HIST-2']);
    }

    public function test_only_admin_can_open_the_import_history(): void
    {
        $this->actingAs($this->userWithRole('viewer'))->get('/report/import-history')->assertForbidden();

        $admin = $this->userWithRole('admin');
        $this->actingAs($admin)->get('/report/import-history')->assertOk()->assertSee('Import History');

        ImportRun::create([
            'module' => 'Listrik All', 'file_name' => 'listrik-all.xlsx', 'user_name' => $admin->name,
            'status' => ImportRun::STATUS_FAILED, 'error_message' => 'RuntimeException: Sheet tidak ditemukan',
            'started_at' => now(), 'finished_at' => now(), 'duration_ms' => 2500,
        ]);
        Filament::setCurrentPanel(Filament::getPanel('report'));
        Livewire::test(ImportHistory::class)
            ->assertSee('Listrik All')
            ->assertSee('listrik-all.xlsx')
            ->assertSee('Failed')
            ->assertSee('2.5 s')
            ->assertSee('Sheet tidak ditemukan');
    }

    public function test_stale_running_imports_are_shown_as_interrupted(): void
    {
        $recent = new ImportRun(['status' => ImportRun::STATUS_RUNNING, 'started_at' => now()->subMinutes(5)]);
        $stale = new ImportRun(['status' => ImportRun::STATUS_RUNNING, 'started_at' => now()->subHour()]);

        $this->assertSame('running', $recent->displayStatus());
        $this->assertSame('interrupted', $stale->displayStatus());
        $this->assertSame('850 ms', ImportHistory::duration(850));
        $this->assertSame('1:05 min', ImportHistory::duration(65_000));
    }

    private function workbook(string $name, array $headers, array $records): UploadedFile
    {
        $book = new Spreadsheet;
        $book->getActiveSheet()->fromArray([$headers, ...array_map(fn ($row) => array_map(fn ($header) => $row[$header] ?? null, $headers), $records)], null, 'A1', true);
        $path = tempnam(sys_get_temp_dir(), 'import-history-');
        try {
            (new Xlsx($book))->save($path);

            return UploadedFile::fake()->createWithContent($name, file_get_contents($path));
        } finally {
            $book->disconnectWorksheets();
            unlink($path);
        }
    }
}
