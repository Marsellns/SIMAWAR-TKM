<?php

namespace App\Http\Controllers;

use App\Exports\Concerns\HasReadableWorksheetLayout;
use App\Imports\Electricity\ListrikPlnImport;
use App\Models\ImportRun;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class ElectricityCentralizedController extends Controller
{
    public function showUploadFlagging(): View
    {
        return view('electricity.centralized.upload-flagging');
    }

    public function uploadFlagging(Request $request)
    {
        $request->validate([
            'file' => 'required|file|mimes:xls,xlsx|max:20480',
        ]);

        $file = $request->file('file');
        $originalName = $file->getClientOriginalName();
        $extension = strtolower($file->getClientOriginalExtension());

        if (!in_array($extension, ['xls', 'xlsx'])) {
            return back()->with('error', 'Unsupported file format. Only .xls and .xlsx files are allowed.')
                ->withInput();
        }

        $run = ImportRun::begin('Listrik PLN', $file);
        try {
            $import = new ListrikPlnImport();
            \Illuminate\Support\Facades\DB::transaction(fn () => Excel::import($import, $file));

            $stats = $import->getStats();

            $message = "Upload successful. Data processed: {$stats['inserted']} rows inserted";
            if ($stats['skipped'] > 0) {
                $message .= ", {$stats['skipped']} rows skipped (empty ID Pelanggan)";
            }
            if ($stats['errors'] > 0) {
                $message .= ", {$stats['errors']} rows with errors";
            }

            $run?->succeed($stats['inserted'] + $stats['updated'], $stats['skipped'], $message);

            return back()->with('success', $message);
        } catch (\Maatwebsite\Excel\Validators\ValidationException $e) {
            $failures = $e->failures();
            $errorMessages = [];
            foreach ($failures as $failure) {
                $errorMessages[] = "Row {$failure->row()}: " . implode(', ', $failure->errors());
            }
            $run?->fail('Validation failed: ' . implode('; ', array_slice($errorMessages, 0, 5)));
            return back()->with('error', 'Validation failed: ' . implode('; ', array_slice($errorMessages, 0, 5)))
                ->withInput();
        } catch (\Throwable $e) {
            report($e);
            $run?->fail($e);
            return back()->with('error', 'Failed to process the file. Check the file format or contact the administrator.')
                ->withInput();
        }
    }

    public function downloadTemplateFlagging(): BinaryFileResponse
    {
        $headers = [
            'ID Pelanggan',
            'Site ID',
            'Site Name',
            'Alamat',
            'Status Aktif Site',
            'Nama Pelanggan',
            'Daya (VA)',
            'Phasa',
            'Status AMR',
            'Gol Tarif',
            'Unit Layanan PLN',
            'Jenis Bayar',
            'TP Owner',
            'NOP',
            'Update By',
            'Tanggal',
        ];

        $data = [['' => '', '' => '', '' => '', '' => '', '' => '', '' => '', '' => '', '' => '', '' => '', '' => '', '' => '', '' => '', '' => '', '' => '', '' => '']];
        $data[0] = $headers;

        return Excel::download(new class($headers) implements \Maatwebsite\Excel\Concerns\FromArray, \Maatwebsite\Excel\Concerns\WithHeadings, WithEvents {
            use HasReadableWorksheetLayout;

            protected $headings;
            public function __construct(array $headings) { $this->headings = $headings; }
            public function array(): array { return []; }
            public function headings(): array { return $this->headings; }
        }, 'template-listrik-pln.xlsx');
    }
}
