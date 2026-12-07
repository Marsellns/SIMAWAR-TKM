<?php

namespace Tests\Feature;

use App\Models\ImportRun;
use App\Support\PendingImport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\Concerns\CreatesUsersWithRoles;
use Tests\TestCase;

class UploadPreviewTest extends TestCase
{
    use CreatesUsersWithRoles, RefreshDatabase;

    private const HEADERS = ['site_code', 'site_name', 'nop'];

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(PendingImport::DISK);
        DB::table('site_owners')->insert([
            ['site_code' => 'KEEP', 'site_name' => 'Keep Name', 'nop' => 'BOGOR'],
            ['site_code' => 'SAME', 'site_name' => 'Same Name', 'nop' => 'BOGOR'],
        ]);
    }

    public function test_preview_shows_new_updated_and_unchanged_rows_without_saving_anything(): void
    {
        $this->actingAs($this->userWithRole('admin'));

        $response = $this->post(route('operations.preview', 'site-owner'), ['dataset_file' => $this->ownersFile()]);
        $response->assertSessionHasNoErrors();
        $location = $response->headers->get('Location');
        $this->assertStringContainsString('/operations/site-owner/preview/', $location);

        $this->get($location)->assertOk()
            ->assertSee('Upload Preview')
            ->assertSee('owners.xlsx')
            ->assertSee('Nothing has been saved yet.')
            ->assertSeeInOrder(['KEEP', 'nop', 'BOGOR', 'BEKASI'])
            ->assertSee('NEW1');

        // Nothing changed: the dry run was rolled back and no history was written.
        $this->assertDatabaseHas('site_owners', ['site_code' => 'KEEP', 'nop' => 'BOGOR']);
        $this->assertDatabaseMissing('site_owners', ['site_code' => 'NEW1']);
        $this->assertDatabaseMissing('sites', ['site_id' => 'NEW1']);
        $this->assertSame(0, ImportRun::count());
        $this->assertCount(1, Storage::disk(PendingImport::DISK)->files(PendingImport::DIRECTORY));

        $token = basename($location);
        $pending = PendingImport::find($token, 'site-owner', auth()->id());
        $this->assertSame(['created' => 1, 'updated' => 1, 'unchanged' => 1], $pending['preview']['counts']);
        $this->assertSame(['nop' => ['BOGOR', 'BEKASI']], $pending['preview']['samples']['updated'][0]['changes']);
        $this->assertSame(2, $pending['preview']['samples']['updated'][0]['row']);
    }

    public function test_confirm_imports_the_previewed_file_once_and_records_history(): void
    {
        $this->actingAs($this->userWithRole('admin'));
        $location = $this->post(route('operations.preview', 'site-owner'), ['dataset_file' => $this->ownersFile()])
            ->headers->get('Location');
        $token = basename($location);

        $this->post(route('operations.preview.confirm', ['dataset' => 'site-owner', 'token' => $token]))
            ->assertRedirect(route('data-potensi.site-owner.index'))
            ->assertSessionHas('success', '3 baris disimpan. Data lain tetap tersedia.');

        $this->assertDatabaseHas('site_owners', ['site_code' => 'KEEP', 'nop' => 'BEKASI']);
        $this->assertDatabaseHas('site_owners', ['site_code' => 'NEW1', 'site_name' => 'New Site']);
        $run = ImportRun::sole();
        $this->assertSame('owners.xlsx', $run->file_name);
        $this->assertSame(ImportRun::STATUS_SUCCESS, $run->status);
        $this->assertSame([], Storage::disk(PendingImport::DISK)->files(PendingImport::DIRECTORY));

        // The token cannot be replayed.
        $this->post(route('operations.preview.confirm', ['dataset' => 'site-owner', 'token' => $token]))
            ->assertRedirect(route('operations.create', 'site-owner'))
            ->assertSessionHasErrors('dataset_file');
        $this->assertSame(1, ImportRun::count());
    }

    public function test_cancel_discards_the_file_and_other_admins_cannot_use_the_preview(): void
    {
        $owner = $this->userWithRole('admin');
        $this->actingAs($owner);
        $location = $this->post(route('operations.preview', 'site-owner'), ['dataset_file' => $this->ownersFile()])
            ->headers->get('Location');
        $token = basename($location);

        $other = $this->userWithRole('admin');
        $this->actingAs($other)->get($location)->assertNotFound();
        $this->actingAs($other)->post(route('operations.preview.confirm', ['dataset' => 'site-owner', 'token' => $token]))
            ->assertRedirect(route('operations.create', 'site-owner'));
        $this->assertDatabaseMissing('site_owners', ['site_code' => 'NEW1']);

        // A preview is also bound to its dataset.
        $this->actingAs($owner)->get(route('operations.preview.show', ['dataset' => 'po-hq', 'token' => $token]))->assertNotFound();

        $this->actingAs($owner)->post(route('operations.preview.cancel', ['dataset' => 'site-owner', 'token' => $token]))
            ->assertRedirect(route('operations.create', 'site-owner'));
        $this->assertSame([], Storage::disk(PendingImport::DISK)->files(PendingImport::DIRECTORY));
        $this->actingAs($owner)->get($location)->assertNotFound();
        $this->assertDatabaseMissing('site_owners', ['site_code' => 'NEW1']);
        $this->assertSame(0, ImportRun::count());
    }

    public function test_rejected_file_shows_errors_and_leaves_nothing_behind(): void
    {
        $this->actingAs($this->userWithRole('admin'));

        $this->post(route('operations.preview', 'site-owner'), [
            'dataset_file' => $this->workbook('broken.xlsx', [['site_code' => 'NEW2'], ['site_name' => 'No Site ID']]),
        ])->assertSessionHasErrors('dataset_file');

        $this->assertDatabaseMissing('site_owners', ['site_code' => 'NEW2']);
        $this->assertSame([], Storage::disk(PendingImport::DISK)->files(PendingImport::DIRECTORY));
    }

    public function test_viewer_cannot_preview_uploads(): void
    {
        $this->actingAs($this->userWithRole('viewer'));

        $this->post(route('operations.preview', 'site-owner'), ['dataset_file' => $this->ownersFile()])->assertForbidden();
        $this->assertSame([], Storage::disk(PendingImport::DISK)->files(PendingImport::DIRECTORY));
    }

    public function test_prune_removes_only_abandoned_files(): void
    {
        $disk = Storage::disk(PendingImport::DISK);
        $disk->put(PendingImport::DIRECTORY.'/old.xlsx', 'old');
        $disk->put(PendingImport::DIRECTORY.'/fresh.xlsx', 'fresh');
        touch($disk->path(PendingImport::DIRECTORY.'/old.xlsx'), now()->subDays(2)->getTimestamp());

        $this->assertSame(1, PendingImport::prune());
        $this->assertSame([PendingImport::DIRECTORY.'/fresh.xlsx'], $disk->files(PendingImport::DIRECTORY));
    }

    private function ownersFile(): UploadedFile
    {
        return $this->workbook('owners.xlsx', [
            ['site_code' => 'KEEP', 'site_name' => 'Keep Name', 'nop' => 'BEKASI'],
            ['site_code' => 'NEW1', 'site_name' => 'New Site', 'nop' => 'BEKASI'],
            ['site_code' => 'SAME', 'site_name' => 'Same Name', 'nop' => 'BOGOR'],
        ]);
    }

    private function workbook(string $name, array $records): UploadedFile
    {
        $book = new Spreadsheet;
        $book->getActiveSheet()->fromArray([self::HEADERS, ...array_map(fn ($row) => array_map(fn ($header) => $row[$header] ?? null, self::HEADERS), $records)], null, 'A1', true);
        $path = tempnam(sys_get_temp_dir(), 'upload-preview-');
        try {
            (new Xlsx($book))->save($path);

            return UploadedFile::fake()->createWithContent($name, file_get_contents($path));
        } finally {
            $book->disconnectWorksheets();
            unlink($path);
        }
    }
}
