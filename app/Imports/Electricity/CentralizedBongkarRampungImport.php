<?php

namespace App\Imports\Electricity;

use App\Imports\Electricity\Concerns\CountsUpserts;
use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\ToCollection;

class CentralizedBongkarRampungImport implements ToCollection
{
    use CountsUpserts;

    public function collection(Collection $rows): void
    {
        $batch = [];
        foreach ($rows->slice(2) as $row) {
            $r = array_values($row->all());
            $id = trim((string) ($r[2] ?? ''));
            $siteId = trim((string) ($r[3] ?? ''));
            if ($id === '' && $siteId === '') continue;
            $batch[] = [
                'id_pelanggan' => $id,
                'site_id' => $siteId,
                'site_name' => trim((string) ($r[4] ?? '')) ?: null,
                'created_at' => now(),
                'updated_at' => now(),
            ];
        }
        if ($batch === []) throw new \RuntimeException('File Bongkar Rampung tidak berisi data.');
        foreach ($batch as $record) {
            $key = array_intersect_key($record, array_flip(['id_pelanggan', 'site_id']));
            $this->upsertCounted('bongkar_rampung_mandiri', $key, $record);
        }
    }
}
