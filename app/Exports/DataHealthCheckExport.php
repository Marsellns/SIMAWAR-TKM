<?php

namespace App\Exports;

use App\Exports\Concerns\HasReadableWorksheetLayout;
use Maatwebsite\Excel\Concerns\Exportable;
use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithTitle;

/** Every row one Data Health quality check found (up to the export limit). */
class DataHealthCheckExport implements FromArray, WithHeadings, WithEvents, WithTitle
{
    use Exportable;
    use HasReadableWorksheetLayout;

    /** @param  list<array<string, mixed>>  $rows */
    public function __construct(
        private readonly array $rows,
        private readonly string $title,
    ) {
    }

    public function array(): array
    {
        return array_map(fn (array $row): array => array_values($row), $this->rows);
    }

    public function headings(): array
    {
        return array_keys($this->rows[0] ?? ['result' => null]);
    }

    public function title(): string
    {
        // Excel sheet names: at most 31 characters, without : \ / ? * [ ].
        return mb_substr(str_replace([':', '\\', '/', '?', '*', '[', ']'], ' ', $this->title), 0, 31);
    }
}
