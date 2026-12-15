<?php

namespace Tests\Feature;

use App\Support\ElectricityReadViews;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ElectricityReadViewsCollationTest extends TestCase
{
    use RefreshDatabase;

    /**
     * mysqldump connects with the server's default utf8mb4 collation and runs
     * SHOW CREATE VIEW; a view whose UNION depends on the connection collation
     * makes every backup fail.
     */
    public function test_every_view_can_be_described_with_another_connection_collation(): void
    {
        DB::table('anomali_tagihan_inbuilding')->insert([
            'site_id' => 'IBC-1', 'periode_sebelumnya' => '2026-07', 'periode_saat_ini' => '2026-08',
            'tagihan_sebelumnya' => 100, 'tagihan_saat_ini' => 200, 'selisih' => 100, 'kenaikan_persen' => 100,
        ]);
        DB::table('payment_ibc')->insert([
            ['site_id' => 'IBC-2', 'bulan' => 7, 'tahun' => 2026, 'jumlah_tagihan' => 100],
            ['site_id' => 'IBC-2', 'bulan' => 8, 'tahun' => 2026, 'jumlah_tagihan' => 300],
        ]);

        DB::statement('SET NAMES utf8mb4 COLLATE utf8mb4_general_ci');
        try {
            foreach (ElectricityReadViews::VIEWS as $view) {
                $this->assertNotEmpty(DB::select("SHOW CREATE VIEW {$view}"), $view);
            }
        } finally {
            DB::statement('SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci');
        }

        // The application's connection reads the same periods as before.
        $rows = DB::table('anomali_tagihan_inbuilding_effective')->orderBy('site_id')->get();
        $this->assertSame([['IBC-1', '2026-07', '2026-08'], ['IBC-2', '2026-07', '2026-08']], $rows->map(
            fn ($row) => [$row->site_id, $row->periode_sebelumnya, $row->periode_saat_ini]
        )->all());
    }
}
