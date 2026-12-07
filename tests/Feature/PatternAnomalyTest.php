<?php

namespace Tests\Feature;

use App\Services\PatternAnomalyService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\CreatesUsersWithRoles;
use Tests\TestCase;

class PatternAnomalyTest extends TestCase
{
    use CreatesUsersWithRoles, RefreshDatabase;

    public function test_median(): void
    {
        $this->assertSame(2.0, PatternAnomalyService::median([3.0, 1.0, 2.0]));
        $this->assertSame(2.5, PatternAnomalyService::median([4.0, 1.0, 2.0, 3.0]));
        $this->assertSame(0.0, PatternAnomalyService::median([]));
    }

    public function test_pln_accounts_are_judged_against_their_own_history(): void
    {
        $this->seedPln();

        $result = app(PatternAnomalyService::class)->detect('pln');

        // A, B and C have enough recent history; D is too short and E is stale.
        $this->assertSame(3, $result['evaluated']);
        $this->assertSame(['ACC-A', 'ACC-C'], array_column($result['rows'], 'id_pelanggan'));

        [$steadyJump, $quietJump] = $result['rows'];
        $this->assertSame('SITE-A', $steadyJump['site_id']);
        $this->assertSame('11/2026', $steadyJump['period']);
        $this->assertSame(160000.0, $steadyJump['current']);
        $this->assertSame(100000.0, $steadyJump['median']);
        $this->assertSame(60.0, $steadyJump['increase_percent']);
        $this->assertSame(12.0, $steadyJump['score']);
        $this->assertSame(10, $steadyJump['history_months']);
        $this->assertTrue($steadyJump['over_50_rule']);

        // +35% is below the >50% month-over-month rule but far outside C's pattern.
        $this->assertSame(35.0, $quietJump['increase_percent']);
        $this->assertSame(7.0, $quietJump['score']);
        $this->assertSame(35.0, $quietJump['month_over_month_percent']);
        $this->assertFalse($quietJump['over_50_rule']);
    }

    public function test_inbuilding_sites_use_the_same_rule_per_site(): void
    {
        $rows = [];
        foreach (range(1, 10) as $month) {
            $rows[] = ['site_id' => 'IBC-1', 'site_name' => 'Gedung A', 'jumlah_tagihan' => 2000000, 'status' => 'Done', 'bulan' => $month, 'tahun' => 2026];
        }
        $rows[] = ['site_id' => 'ibc-1 ', 'site_name' => 'Gedung A', 'jumlah_tagihan' => 3000000, 'status' => 'Done', 'bulan' => 11, 'tahun' => 2026];
        DB::table('payment_ibc')->insert($rows);

        $result = app(PatternAnomalyService::class)->detect('inbuilding');

        $this->assertSame(1, $result['evaluated']);
        $this->assertCount(1, $result['rows']);
        $this->assertSame('IBC-1', $result['rows'][0]['site_id']);
        $this->assertNull($result['rows'][0]['id_pelanggan']);
        $this->assertSame(50.0, $result['rows'][0]['increase_percent']);
        $this->assertFalse($result['rows'][0]['over_50_rule']);
    }

    public function test_anomaly_page_lists_pattern_anomalies_and_links_only_for_cross_module_users(): void
    {
        $this->seedPln();
        $site360 = route('data-potensi.site-360.index', ['site' => 'SITE-C']);

        $this->actingAs($this->userWithRole('admin'))
            ->get(route('electricity.centralized.anomali.index'))->assertOk()
            ->assertSee('Anomali Pola')
            ->assertSee('ACC-C')
            ->assertSee($site360);

        $this->actingAs($this->userWithRole('viewer_electricity'))
            ->get(route('electricity.centralized.anomali.index'))->assertOk()
            ->assertSee('ACC-C')
            ->assertDontSee($site360);
    }

    private function seedPln(): void
    {
        $series = [
            // Steady around 100k, then 160k: flagged, and also >50% vs October.
            'A' => [[100, 102, 98, 101, 99, 100, 103, 97, 100, 97], 160],
            // Always fluctuating 50k–150k: 160k is not unusual for this account.
            'B' => [[50, 150, 60, 140, 55, 145, 70, 130, 65, 150], 160],
            // Flat 100k, then 135k: only +35% month over month, but unusual.
            'C' => [[100, 100, 100, 100, 100, 100, 100, 100, 100, 100], 135],
        ];
        $rows = [];
        foreach ($series as $name => [$history, $latest]) {
            foreach ([...$history, $latest] as $index => $thousands) {
                $rows[] = $this->pln($name, $index + 1, $thousands);
            }
        }
        // D: only three months of data. E: no data in the last six months.
        foreach ([9 => 100, 10 => 100, 11 => 300] as $month => $thousands) {
            $rows[] = $this->pln('D', $month, $thousands);
        }
        foreach ([1 => 100, 2 => 100, 3 => 100, 4 => 100, 5 => 100, 6 => 100, 7 => 900] as $month => $thousands) {
            $rows[] = $this->pln('E', $month, $thousands);
        }
        DB::table('payment_pln')->insert($rows);
    }

    private function pln(string $name, int $month, int $thousands): array
    {
        return [
            'id_pelanggan' => 'ACC-'.$name, 'site_id' => 'SITE-'.$name, 'site_name' => 'Site '.$name,
            'harga' => $thousands * 1000, 'status' => 'Done', 'bulan' => $month, 'tahun' => 2026,
        ];
    }
}
