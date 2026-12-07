<?php

namespace App\Imports;

use App\Support\OperationalDatasets;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use Maatwebsite\Excel\Concerns\ToCollection;
use Maatwebsite\Excel\Concerns\WithChunkReading;
use Maatwebsite\Excel\Concerns\WithHeadingRow;
use PhpOffice\PhpSpreadsheet\Shared\Date;

final class OperationalDatasetImport implements ToCollection, WithChunkReading, WithHeadingRow
{
    /** Rows kept per outcome for the upload preview; counts are always complete. */
    public const SAMPLE_LIMIT = 100;

    public int $processed = 0;

    /** @var array{created: int, updated: int, unchanged: int} */
    public array $counts = ['created' => 0, 'updated' => 0, 'unchanged' => 0];

    /** @var array{created: list<array>, updated: list<array>} */
    public array $samples = ['created' => [], 'updated' => []];

    private array $seen = [];

    public function __construct(private readonly string $dataset, private readonly string $actor) {}

    public function chunkSize(): int
    {
        return 500;
    }

    public function collection(Collection $rows): void
    {
        foreach ($rows as $row) {
            $data = $row->all();
            if (collect($data)->filter(fn ($value) => $value !== null && $value !== '')->isEmpty()) {
                continue;
            }
            if (in_array($this->dataset, ['site-owner', 'pnl'], true) && isset($data['site_id'])) {
                $data['site_code'] = $data['site_id'];
            }
            foreach (OperationalDatasets::fields($this->dataset) as $name => $field) {
                if (! isset($data[$name]) || $data[$name] === '') {
                    if (! $field['required']) {
                        unset($data[$name]);
                    }

                    continue;
                }
                if ($field['type'] === 'text' && is_scalar($data[$name])) {
                    $data[$name] = (string) $data[$name];
                }
                if ($field['type'] === 'date' && is_numeric($data[$name])) {
                    $data[$name] = Date::excelToDateTimeObject($data[$name])->format('Y-m-d');
                }
            }
            $identity = [];
            foreach (OperationalDatasets::DEFINITIONS[$this->dataset][3] as $field) {
                $identity[] = strtoupper(trim((string) ($data[$field] ?? '')));
            }
            $key = json_encode($identity);
            if (isset($this->seen[$key])) {
                throw ValidationException::withMessages(['dataset_file' => 'Identitas data berulang di file Excel. Periksa baris '.($this->processed + 2).'.']);
            }
            $this->seen[$key] = true;
            try {
                $result = OperationalDatasets::save($this->dataset, $data, false, $this->actor);
            } catch (ValidationException $exception) {
                throw ValidationException::withMessages(['dataset_file' => 'Baris '.($this->processed + 2).': '.implode(' ', $exception->validator->errors()->all())]);
            }
            $this->record($result, $this->processed + 2, $identity);
            $this->processed++;
        }
    }

    /** @param array{action: string, changes: array} $result */
    private function record(array $result, int $row, array $identity): void
    {
        $action = $result['action'];
        $this->counts[$action]++;
        if (! isset($this->samples[$action]) || count($this->samples[$action]) >= self::SAMPLE_LIMIT) {
            return;
        }
        $this->samples[$action][] = [
            'row' => $row,
            'identity' => implode(' / ', array_filter($identity, fn (string $part): bool => $part !== '')),
            'changes' => array_map(
                fn (array $pair): array => [self::display($pair[0]), self::display($pair[1])],
                $result['changes']
            ),
        ];
    }

    private static function display(mixed $value): string
    {
        $text = match (true) {
            $value === null || $value === '' => '(empty)',
            is_bool($value) => $value ? '1' : '0',
            $value instanceof \DateTimeInterface => $value->format('Y-m-d'),
            is_scalar($value) => (string) $value,
            default => json_encode($value, JSON_UNESCAPED_UNICODE) ?: '-',
        };

        return mb_strimwidth($text, 0, 120, '…', 'UTF-8');
    }
}
