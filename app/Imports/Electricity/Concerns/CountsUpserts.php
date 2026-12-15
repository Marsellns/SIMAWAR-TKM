<?php

namespace App\Imports\Electricity\Concerns;

use Illuminate\Support\Facades\DB;

/**
 * Upsert one record and count whether it created or changed a row, so the
 * importer can report its row totals to Import History.
 *
 * The write itself is unchanged from the importers' original updateOrInsert:
 * an existing row keeps its created_at.
 */
trait CountsUpserts
{
    public int $inserted = 0;

    public int $updated = 0;

    /** Rows of the file that were not written (see each importer for why). */
    public int $skipped = 0;

    public function processed(): int
    {
        return $this->inserted + $this->updated;
    }

    /**
     * @param  array<string, mixed>  $key
     * @param  array<string, mixed>  $record
     */
    protected function upsertCounted(string $table, array $key, array $record): void
    {
        DB::table($table)->updateOrInsert($key, function (bool $exists) use ($record): array {
            if ($exists) {
                unset($record['created_at']);
                $this->updated++;
            } else {
                $this->inserted++;
            }

            return $record;
        });
    }

    /** Row totals as a sentence for Import History. */
    public function summary(): string
    {
        $summary = "{$this->inserted} rows inserted, {$this->updated} rows updated";
        if ($this->skipped > 0) {
            $summary .= ", {$this->skipped} rows skipped";
        }

        return $summary;
    }
}
