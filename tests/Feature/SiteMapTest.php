<?php

namespace Tests\Feature;

use App\Models\CombatSite;
use App\Models\SewaLahanRenewal;
use App\Services\SiteMapService;
use App\Support\LeaseStatus;
use App\Support\OperationalDatasets;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesUsersWithRoles;
use Tests\TestCase;

class SiteMapTest extends TestCase
{
    use CreatesUsersWithRoles, RefreshDatabase;

    public function test_coordinates_accept_upload_key_spellings_and_reject_invalid_points(): void
    {
        $this->assertSame([-6.2, 106.816666], SiteMapService::coordinates(['Latitude' => '-6.2', 'longitude' => 106.816666]));
        $this->assertSame([-6.2, 106.8], SiteMapService::coordinates(['lat' => '-6,2', 'longtitude' => '106,8']));
        $this->assertSame([-6.2, 106.8], SiteMapService::coordinates(['lat' => -6.2, 'lng' => 106.8]));
        $this->assertNull(SiteMapService::coordinates(['latitude' => 0, 'longitude' => 0]));
        $this->assertNull(SiteMapService::coordinates(['latitude' => 95, 'longitude' => 106]));
        $this->assertNull(SiteMapService::coordinates(['latitude' => '-6.2']));
        $this->assertNull(SiteMapService::coordinates(['latitude' => 'n/a', 'longitude' => '106.8']));
    }

    public function test_points_use_the_latest_contract_and_keep_known_coordinates(): void
    {
        $this->seedSites();

        $data = app(SiteMapService::class)->points();

        $this->assertSame(['sewa_lahan' => 2, 'combat' => 1], $data['totals']);
        $this->assertSame(['sewa_lahan' => 1, 'combat' => 1], $data['without_coordinates']);
        $this->assertCount(1, $data['points']);
        $point = $data['points'][0];
        $this->assertSame('MAP-1', $point['site_id']);
        $this->assertSame('sewa_lahan', $point['category']);
        // Coordinates come from the older row; status and end date from the newest contract.
        $this->assertSame(-6.2, $point['lat']);
        $this->assertSame(106.8, $point['lon']);
        $this->assertSame(now()->addDays(30)->toDateString(), $point['end_date']);
        $this->assertSame(LeaseStatus::WITHIN_90_DAYS, $point['lease_status']);
        $this->assertTrue($point['loss']);
        $this->assertFalse($point['bill_anomaly']);
    }

    public function test_map_page_and_data_are_available_to_cross_module_users_only(): void
    {
        $this->seedSites();

        $this->actingAs($this->userWithRole('viewer'))
            ->get(route('infrastruktur.site-map.index'))->assertOk()
            ->assertSee('Site Map')
            ->assertSee('data-site-overview-map', false)
            ->assertSee('leaflet@1.9.4', false)
            ->assertSee('2 sites have no coordinates yet');
        $this->getJson(route('infrastruktur.site-map.data'))->assertOk()
            ->assertJsonCount(1, 'points')
            ->assertJsonPath('points.0.site_id', 'MAP-1');

        $this->actingAs($this->userWithRole('viewer_electricity'))
            ->get(route('infrastruktur.site-map.index'))->assertForbidden();
    }

    private function seedSites(): void
    {
        SewaLahanRenewal::query()->create([
            'site_code' => 'map-1', 'site_name' => 'Site Peta', 'end_date_baru' => now()->subYear()->toDateString(),
            'source_details' => ['latitude' => '-6.2', 'longitude' => '106.8'],
        ]);
        SewaLahanRenewal::query()->create([
            'site_code' => 'MAP-1', 'site_name' => 'Site Peta', 'end_date_baru' => now()->addDays(30)->toDateString(),
            'source_details' => ['ownership' => 'Telkomsel'],
        ]);
        SewaLahanRenewal::query()->create([
            'site_code' => 'MAP-2', 'site_name' => 'Tanpa Koordinat', 'end_date_baru' => now()->addYear()->toDateString(),
            'source_details' => [],
        ]);
        CombatSite::query()->create([
            'site_code' => 'CMB-1', 'site_name' => 'Combat', 'end_date_baru' => now()->addYear()->toDateString(),
            'source_details' => ['latitude' => 0, 'longitude' => 0],
        ]);
        OperationalDatasets::save('pnl', ['site_code' => 'MAP-1', 'site_name' => 'Site Peta', 'bulan' => 11, 'tahun' => 2026, 'revenue' => 100, 'cost' => 500], true, 'Tester');
    }
}
