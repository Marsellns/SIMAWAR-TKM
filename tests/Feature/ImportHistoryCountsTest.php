<?php

namespace Tests\Feature;

use App\Models\ImportRun;
use Illuminate\Console\Events\CommandFinished;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputDefinition;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\NullOutput;
use Tests\Concerns\CreatesUsersWithRoles;
use Tests\TestCase;

/** Row totals and CLI runs in Import History. */
class ImportHistoryCountsTest extends TestCase
{
    use CreatesUsersWithRoles, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs($this->userWithRole('admin'));
    }

    public function test_anomali_upload_records_inserted_and_updated_rows(): void
    {
        DB::table('anomali_tagihan_pln')->insert([
            'id_pelanggan' => 'ACC-1', 'site_id' => 'S1', 'bulan' => 8, 'tahun' => 2026,
            'tagihan_sebelumnya' => 1, 'tagihan_saat_ini' => 1, 'selisih' => 0, 'kenaikan_persen' => 0,
        ]);

        $this->post(route('electricity.centralized.anomali.upload'), [
            'anomali_file' => $this->workbook('anomali.xlsx', [
                ['No', 'ID Pelanggan', 'Site ID', 'Site Name', 'Bulan', 'Tahun', 'Sebelumnya', 'Saat ini', 'Kenaikan'],
                [1, 'ACC-1', 'S1', 'Site 1', 'Agustus', 2026, 100, 200, 100],
                [2, 'ACC-2', 'S2', 'Site 2', 8, 2026, 100, 160, 60],
            ]),
        ])->assertSessionHasNoErrors();

        $run = ImportRun::sole();
        $this->assertSame('Anomali Tagihan PLN', $run->module);
        $this->assertSame(ImportRun::STATUS_SUCCESS, $run->status);
        $this->assertSame(2, $run->rows_processed);
        $this->assertSame(0, $run->rows_skipped);
        $this->assertSame('1 rows inserted, 1 rows updated', $run->summary);
    }

    public function test_bongkar_rampung_upload_records_rows(): void
    {
        $this->post(route('electricity.centralized.bongkar-rampung-mandiri.upload'), [
            'boram_file' => $this->workbook('boram.xlsx', [
                ['DAFTAR SITE TIDAK AKTIF'],
                ['No', 'Region', 'ID Pelanggan', 'Site ID', 'Site Name'],
                [1, 'EJ', 'ACC-1', 'S1', 'Site 1'],
                [2, 'EJ', 'ACC-2', 'S2', 'Site 2'],
                [3, 'EJ', 'ACC-3', 'S3', 'Site 3'],
            ]),
        ])->assertSessionHasNoErrors();

        $run = ImportRun::sole();
        $this->assertSame(3, $run->rows_processed);
        $this->assertSame('3 rows inserted, 0 rows updated', $run->summary);
    }

    public function test_payment_upload_counts_a_replaced_duplicate_row_as_skipped(): void
    {
        $header = ['No', 'ID Pelanggan', 'Site ID', 'Site Name', 'Daya', 'Phasa', 'Gol', 'Unit', 'Harga', 'Update By', 'Tanggal'];
        $this->post(route('electricity.centralized.payment.upload'), [
            'status' => 'Done', 'bulan' => 8, 'tahun' => 2026,
            'payment_file' => $this->workbook('payment.xlsx', [
                ['PAYMENT DONE'],
                $header,
                [1, 'ACC-1', 'S1', 'Site 1', 5500, '1', 'B2', 'UID', 1000, 'Ops', '2026-08-10'],
                [2, 'ACC-2', 'S2', 'Site 2', 5500, '1', 'B2', 'UID', 2000, 'Ops', '2026-08-10'],
                // Same account and site as row 1: replaces it.
                [3, 'ACC-1', 'S1', 'Site 1', 5500, '1', 'B2', 'UID', 1500, 'Ops', '2026-08-11'],
            ]),
        ])->assertSessionHasNoErrors();

        $run = ImportRun::sole();
        $this->assertSame(2, $run->rows_processed);
        $this->assertSame(1, $run->rows_skipped);
        $this->assertSame('2 rows inserted, 0 rows updated, 1 rows skipped', $run->summary);
        $this->assertDatabaseHas('payment_pln', ['id_pelanggan' => 'ACC-1', 'harga' => 1500]);
    }

    public function test_listrik_all_upload_records_account_years_and_flagging_months(): void
    {
        $this->post(route('electricity.centralized.listrik-all.upload'), [
            'listrik_all_file' => $this->workbook('listrik-all.xlsx', [
                ['DATA MASTER'],
                [null],
                ['NO', 'ID Pelanggan', 'Site ID', 'Site Name', '', '', 'Gol Tarif', 'PLN UID',
                    'Flagging May 2025', 'Flagging Sept 2025', 'Flagging Agustus 2026'],
                [1, 'ACC-1', 'SITE-A', 'Site A', '', '', 'B2', 'UID', 100, 110, 1000],
                [2, 'ACC-2', 'SITE-A', 'Site A', '', '', 'B2', 'UID', 200, 220, 2000],
            ]),
        ])->assertSessionHasNoErrors();

        $run = ImportRun::sole();
        // Two accounts × two years in listrik_all; 2 + 2 + 1 + 1 Flagging months.
        $this->assertSame(4, $run->rows_processed);
        $this->assertSame('4 rows inserted, 0 rows updated, 6 Flagging account-months written', $run->summary);
        $this->assertDatabaseCount('payment_pln_master_monthly', 6);
    }

    public function test_artisan_dataset_imports_are_recorded_with_their_workbook_and_outcome(): void
    {
        $input = new ArrayInput(
            ['--file' => 'DATASET/02 Infrastruktur management/Simawar 1.xlsx'],
            new InputDefinition([new InputOption('file', null, InputOption::VALUE_REQUIRED)])
        );
        event(new CommandStarting('dataset:import-recurring-tagihan-ipas', $input, new NullOutput));
        event(new CommandFinished('dataset:import-recurring-tagihan-ipas', $input, new NullOutput, 0));

        $failedInput = new ArrayInput([], new InputDefinition([new InputArgument('file', InputArgument::OPTIONAL)]));
        event(new CommandStarting('simawar:import-pnl', $failedInput, new NullOutput));
        event(new CommandFinished('simawar:import-pnl', $failedInput, new NullOutput, 1));

        // Other commands are not imports.
        $other = new ArrayInput([]);
        event(new CommandStarting('migrate', $other, new NullOutput));
        event(new CommandFinished('migrate', $other, new NullOutput, 0));

        [$success, $failed] = ImportRun::query()->orderBy('id')->get()->all();
        $this->assertSame(2, ImportRun::count());

        $this->assertSame('dataset:import-recurring-tagihan-ipas', $success->module);
        $this->assertSame('Simawar 1.xlsx', $success->file_name);
        $this->assertSame(ImportRun::CLI_USER, $success->user_name);
        $this->assertNull($success->user_id);
        $this->assertSame(ImportRun::STATUS_SUCCESS, $success->status);
        $this->assertNull($success->rows_processed);

        $this->assertSame('simawar:import-pnl', $failed->module);
        $this->assertSame('-', $failed->file_name);
        $this->assertSame(ImportRun::STATUS_FAILED, $failed->status);
        $this->assertStringContainsString('exited with code 1', $failed->error_message);
    }

    /** @param  list<list<mixed>>  $rows */
    private function workbook(string $name, array $rows): UploadedFile
    {
        $book = new Spreadsheet;
        $book->getActiveSheet()->fromArray($rows, null, 'A1', true);
        $path = tempnam(sys_get_temp_dir(), 'import-counts-');
        try {
            (new Xlsx($book))->save($path);

            return UploadedFile::fake()->createWithContent($name, file_get_contents($path));
        } finally {
            $book->disconnectWorksheets();
            unlink($path);
        }
    }
}
