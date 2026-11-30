<?php

namespace Tests\Feature;

use App\Models\Contract;
use App\Models\Customer;
use App\Models\MediaFile;
use App\Models\Role;
use App\Models\TenantSetting;
use App\Models\User;
use App\Models\Vehicle;
use App\Support\PermissionCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ShowroomCatalogTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        PermissionCatalog::ensureSeeded();
        TenantSetting::query()->create([
            'center_name' => 'شركة آر بي إم للتأجير',
            'feature_flags' => ['showroom' => true],
            'operational' => [
                'print_phone' => '01125253888',
                'showroom_half_monthly_factor' => 15,
                'showroom_monthly_factor' => 22,
            ],
        ]);
        $admin = Role::query()->where('name', 'super_admin')->firstOrFail();
        Sanctum::actingAs(User::factory()->create(['role_id' => $admin->id, 'is_active' => true]));
    }

    public function test_showroom_rates_use_commercial_day_factors_and_phone(): void
    {
        Vehicle::query()->create([
            'code' => 'SHR-1',
            'plate' => 'أ ب ج 9999',
            'brand' => 'نيسان',
            'model' => 'صني',
            'year' => 2018,
            'category' => 'سيدان',
            'fuel_type' => 'بنزين',
            'transmission' => 'مانيوال',
            'odometer' => 1000,
            'daily_rate' => 1475,
            'default_deposit' => 4700,
            'is_active' => true,
        ]);

        $res = $this->getJson('/api/showroom')->assertOk();
        $res->assertJsonPath('data.center_name', 'شركة آر بي إم للتأجير');
        $res->assertJsonPath('data.center_phone', '01125253888');
        $res->assertJsonPath('data.min_rental_days', 5);

        $row = collect($res->json('data.vehicles'))->firstWhere('brand', 'نيسان');
        $this->assertNotNull($row);
        $this->assertSame('نيسان', $row['brand']);
        $this->assertSame('صني', $row['model']);
        $this->assertSame(1475, $row['daily_rate']);
        $this->assertSame(1475 * 15, $row['half_monthly_rate']);
        $this->assertSame(1475 * 22, $row['monthly_rate']);
        $this->assertSame(4700, $row['default_deposit']);
        $this->assertArrayHasKey('primary_photo_url', $row);
    }

    public function test_showroom_includes_primary_photo_and_period_filters_free_fleet(): void
    {
        $free = Vehicle::query()->create([
            'code' => 'SHR-FREE',
            'plate' => 'ف م 1',
            'brand' => 'تويوتا',
            'model' => 'يارس',
            'year' => 2022,
            'category' => 'اقتصادي',
            'fuel_type' => 'بنزين',
            'odometer' => 1000,
            'daily_rate' => 800,
            'default_deposit' => 2000,
            'is_active' => true,
        ]);
        $busy = Vehicle::query()->create([
            'code' => 'SHR-BUSY',
            'plate' => 'ف م 2',
            'brand' => 'هيونداي',
            'model' => 'إلنترا',
            'year' => 2021,
            'category' => 'سيدان',
            'fuel_type' => 'بنزين',
            'odometer' => 2000,
            'daily_rate' => 900,
            'default_deposit' => 2500,
            'is_active' => true,
        ]);
        $primary = MediaFile::query()->create([
            'disk' => 'local',
            'path' => 'media/vehicle_photos/showroom-primary.png',
            'original_name' => 'showroom-primary.png',
            'mime_type' => 'image/png',
            'kind' => 'image',
            'collection' => 'vehicle_photos',
            'purpose' => 'primary',
            'size_bytes' => 12,
            'attachable_type' => Vehicle::class,
            'attachable_id' => $free->id,
        ]);
        $customer = Customer::query()->create([
            'full_name' => 'عميل معرض',
            'phone' => '01001112233',
            'birth_date' => '1990-01-01',
            'license_number' => 'LIC-SHR',
            'license_expires_on' => now()->addYears(2)->toDateString(),
            'status' => 'active',
        ]);
        Contract::query()->create([
            'number' => 'C-SHR-BUSY',
            'customer_id' => $customer->id,
            'vehicle_id' => $busy->id,
            'status' => 'approved',
            'starts_at' => '2026-07-05T10:00:00+02:00',
            'planned_ends_at' => '2026-07-12T10:00:00+02:00',
            'frozen_daily_rate' => 900,
            'frozen_agreed_deposit' => 2500,
        ]);

        $withPhoto = collect($this->getJson('/api/showroom')->assertOk()->json('data.vehicles'))
            ->firstWhere('id', $free->id);
        $this->assertNotNull($withPhoto);
        $this->assertSame(url('/api/media/'.$primary->id.'/file'), $withPhoto['primary_photo_url']);

        $periodIds = collect(
            $this->getJson('/api/showroom?from=2026-07-01&to=2026-07-15')
                ->assertOk()
                ->json('data.vehicles')
        )->pluck('id');
        $this->assertTrue($periodIds->contains($free->id));
        $this->assertFalse($periodIds->contains($busy->id));
    }

    public function test_repair_demo_vehicles_fixes_mg_sunny(): void
    {
        $v = Vehicle::query()->create([
            'code' => 'MG-035',
            'plate' => 'س ص ع 3500',
            'brand' => 'MG',
            'model' => 'صني',
            'year' => 2018,
            'category' => 'اقتصادي',
            'fuel_type' => 'بنزين',
            'odometer' => 1000,
            'daily_rate' => 1475,
            'default_deposit' => 4700,
            'is_active' => true,
            'notes' => 'بذرة ميجا — حالة خاصة',
        ]);

        $this->artisan('fleet:repair-demo-vehicles')->assertSuccessful();

        $v->refresh();
        $this->assertNotSame('صني', $v->model);
        $this->assertTrue(\App\Support\FleetCatalog::modelBelongsToBrand($v->brand, $v->model));
    }
}
