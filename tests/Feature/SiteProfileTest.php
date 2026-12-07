<?php

namespace Tests\Feature;

use App\Models\SewaLahanRenewal;
use App\Models\Site;
use App\Services\SiteProfileService;
use App\Support\LeaseStatus;
use App\Support\OperationalDatasets;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesUsersWithRoles;
use Tests\TestCase;

class SiteProfileTest extends TestCase
{
    use CreatesUsersWithRoles, RefreshDatabase;

    public function test_site_360_gathers_every_module_for_one_site_id(): void
    {
        $this->seedSite();
        $this->actingAs($this->userWithRole('viewer'));

        $this->get(route('data-potensi.site-360.index', ['site' => ' jkt001 ']))->assertOk()
            ->assertSee('Site 360°')
            ->assertSee('JKT001')
            ->assertSee('Rp 800')
            ->assertSee(LeaseStatus::WITHIN_90_DAYS)
            ->assertSee('530000001')
            ->assertSee('Tower')
            ->assertSee('EQ-1')
            ->assertSee('site_name: Jakarta Satu → Jakarta Baru');
    }

    public function test_profile_service_normalizes_site_ids_and_reports_unknown_sites(): void
    {
        $this->seedSite();
        $profiles = app(SiteProfileService::class);

        $profile = $profiles->profile('jkt001');
        $this->assertSame('JKT001', $profile['site_id']);
        $this->assertSame('11/2026', $profile['pnl'][0]['period']);
        $this->assertSame(800.0, $profile['pnl'][0]['profit_loss']);
        $this->assertSame(LeaseStatus::WITHIN_90_DAYS, $profile['sewa_lahan'][0]['lease_status']);
        $this->assertSame([], $profile['combat']);
        $this->assertSame('530000001', $profile['pln_accounts'][0]['id_pelanggan']);
        $this->assertSame(1, $profile['equipment_total']);
        $this->assertNull($profile['inbuilding']);

        $this->assertNull($profiles->profile('UNKNOWN-SITE'));
        $this->assertNull($profiles->profile('   '));
    }

    public function test_search_form_and_unknown_site_messages(): void
    {
        $this->actingAs($this->userWithRole('admin'));

        $this->get(route('data-potensi.site-360.index'))->assertOk()->assertSee('Enter a Site ID');
        $this->get(route('data-potensi.site-360.index', ['site' => 'NOPE']))->assertOk()
            ->assertSee('No module has data for Site ID');
    }

    public function test_module_specific_viewers_cannot_open_site_360(): void
    {
        $this->actingAs($this->userWithRole('viewer_electricity'))
            ->get(route('data-potensi.site-360.index', ['site' => 'JKT001']))
            ->assertForbidden();
    }

    private function seedSite(): void
    {
        OperationalDatasets::save('pnl', ['site_code' => 'JKT001', 'site_name' => 'Jakarta Satu', 'bulan' => 11, 'tahun' => 2026, 'revenue' => 1000, 'cost' => 200], true, 'Tester');
        OperationalDatasets::save('listrik-pln', ['site_id' => 'JKT001', 'id_pelanggan' => '530000001', 'status_aktif_site' => 'Aktif'], true, 'Tester');
        OperationalDatasets::save('asset-tower', ['site_id' => 'JKT001', 'part_name' => 'Tower', 'brand' => 'Brand', 'owner' => 'Telkomsel'], true, 'Tester');
        OperationalDatasets::save('inventory', ['uniq_key' => 'EQ-1', 'site_id' => 'JKT001', 'safe_to_reloc' => 'SAFE'], true, 'Tester');
        SewaLahanRenewal::query()->create([
            'site_code' => 'JKT001',
            'site_name' => 'Jakarta Satu',
            'end_date_baru' => now()->addDays(30)->toDateString(),
            'source_details' => ['ownership' => 'Telkomsel'],
        ]);
        Site::query()->where('site_id', 'JKT001')->firstOrFail()->update(['site_name' => 'Jakarta Baru']);
    }
}
