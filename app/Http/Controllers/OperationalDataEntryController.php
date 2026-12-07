<?php

namespace App\Http\Controllers;

use App\Exports\Concerns\HasReadableWorksheetLayout;
use App\Imports\OperationalDatasetImport;
use App\Models\ImportRun;
use App\Support\OperationalDatasets;
use App\Support\PendingImport;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\WithColumnFormatting;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Facades\Excel;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Style\NumberFormat;

final class OperationalDataEntryController extends Controller
{
    private const FILE_RULES = ['required', 'file', 'mimes:xlsx,xls,csv', 'max:51200'];

    public function create(string $dataset): View
    {
        $definition = OperationalDatasets::DEFINITIONS[$dataset];

        return view('operations.entry', ['dataset' => $dataset, 'definition' => $definition, 'fields' => OperationalDatasets::fields($dataset)]);
    }

    public function store(Request $request, string $dataset)
    {
        OperationalDatasets::save($dataset, $request->all(), true, $request->user()->name);

        return redirect()->route(OperationalDatasets::DEFINITIONS[$dataset][2])->with('success', 'Data added successfully. The summary follows the saved data.');
    }

    public function upload(Request $request, string $dataset)
    {
        $request->validate(['dataset_file' => self::FILE_RULES]);
        $message = $this->importFile($dataset, $request->file('dataset_file'), $request->user()->name);

        return redirect()->route(OperationalDatasets::DEFINITIONS[$dataset][2])->with('success', $message);
    }

    /**
     * Dry-run the upload: the real import runs inside a transaction that is
     * always rolled back, so the preview shows exactly what would change.
     */
    public function preview(Request $request, string $dataset): RedirectResponse
    {
        $request->validate(['dataset_file' => self::FILE_RULES]);
        $file = $request->file('dataset_file');
        $import = new OperationalDatasetImport($dataset, $request->user()->name);

        DB::beginTransaction();
        try {
            Excel::import($import, $file);
            if ($import->processed === 0) {
                throw ValidationException::withMessages(['dataset_file' => 'The file contains no data.']);
            }
        } catch (ValidationException $exception) {
            $run?->fail($exception);
            throw $exception;
        } catch (\Throwable $exception) {
            report($exception);
            $run?->fail($exception);

            return back()->withErrors(['dataset_file' => 'The file failed to process. Check the headers and the template contents.']);
        } finally {
            DB::rollBack();
        }

        $token = PendingImport::store($file, $dataset, $request->user()->id, [
            'processed' => $import->processed,
            'counts' => $import->counts,
            'samples' => $import->samples,
        ]);

        return redirect()->route('operations.preview.show', ['dataset' => $dataset, 'token' => $token]);
    }

    public function showPreview(Request $request, string $dataset, string $token): View
    {
        $pending = PendingImport::find($token, $dataset, $request->user()->id);
        abort_if($pending === null, 404, 'This upload preview has expired. Upload the file again.');

        return view('operations.preview', [
            'dataset' => $dataset,
            'definition' => OperationalDatasets::DEFINITIONS[$dataset],
            'token' => $token,
            'fileName' => $pending['name'],
            'preview' => $pending['preview'],
            'sampleLimit' => OperationalDatasetImport::SAMPLE_LIMIT,
            'expiresMinutes' => PendingImport::TTL_MINUTES,
        ]);
    }

    public function confirmPreview(Request $request, string $dataset, string $token): RedirectResponse
    {
        $pending = PendingImport::find($token, $dataset, $request->user()->id);
        if ($pending === null) {
            return redirect()->route('operations.create', $dataset)
                ->withErrors(['dataset_file' => 'This upload preview has expired. Upload the file again.']);
        }

        try {
            $message = $this->importFile($dataset, PendingImport::file($pending), $request->user()->name);
        } catch (ValidationException $exception) {
            return redirect()->route('operations.create', $dataset)->withErrors($exception->errors());
        } finally {
            PendingImport::forget($token, $pending);
        }

        return redirect()->route(OperationalDatasets::DEFINITIONS[$dataset][2])->with('success', $message);
    }

    public function cancelPreview(Request $request, string $dataset, string $token): RedirectResponse
    {
        if (PendingImport::find($token, $dataset, $request->user()->id) !== null) {
            PendingImport::forget($token);
        }

        return redirect()->route('operations.create', $dataset)->with('success', 'Upload cancelled. No data was changed.');
    }

    /**
     * Import one file for real and record it in the import history.
     *
     * @throws ValidationException when the file is rejected; nothing is saved
     */
    private function importFile(string $dataset, UploadedFile $file, string $actor): string
    {
        $import = new OperationalDatasetImport($dataset, $actor);
        $run = ImportRun::begin(OperationalDatasets::DEFINITIONS[$dataset][1], $file);
        try {
            DB::transaction(function () use ($import, $file): void {
                Excel::import($import, $file);
                if ($import->processed === 0) {
                    throw ValidationException::withMessages(['dataset_file' => 'The file contains no data.']);
                }
            });
        } catch (ValidationException $exception) {
            $run?->fail($exception);
            throw $exception;
        } catch (\Throwable $exception) {
            report($exception);
            $run?->fail($exception);

            throw ValidationException::withMessages(['dataset_file' => 'The file failed to process. Check the headers and the template contents.']);
        }

        $message = $import->processed.' rows saved. Other data is kept.';
        $run?->succeed($import->processed, null, $message);

        return $message;
    }

    public function template(string $dataset)
    {
        $fields = OperationalDatasets::fields($dataset);
        $headers = array_keys($fields);
        $formats = [];
        foreach (array_values($fields) as $index => $field) {
            if ($field['type'] === 'text') {
                $formats[Coordinate::stringFromColumnIndex($index + 1)] = NumberFormat::FORMAT_TEXT;
            }
        }

        return Excel::download(new class($headers, $formats) implements FromArray, WithColumnFormatting, WithEvents {
            use HasReadableWorksheetLayout;

            public function __construct(private readonly array $headers, private readonly array $formats) {}

            public function array(): array
            {
                return [$this->headers];
            }

            public function columnFormats(): array
            {
                return $this->formats;
            }
        }, 'template-'.$dataset.'.xlsx');
    }
}
