<?php

namespace Tests\Feature;

use App\Models\Contract;
use App\Models\Customer;
use App\Models\Role;
use App\Models\TenantSetting;
use App\Models\User;
use App\Models\Vehicle;
use App\Support\PermissionCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class VehiclesIndexPeriodFiltersTest extends TestCase
{
    use RefreshDatabase;

    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();
        PermissionCatalog::ensureSeeded();
        TenantSetting::query()->create([
            'center_name' => 'اختبار فترة أسطول',
            'feature_flags' => [],
            'operational' => [],
        ]);
        $admin = Role::query()->where('name', 'super_admin')->firstOrFail();
        Sanctum::actingAs(User::factory()->create(['role_id' => $admin->id, 'is_active' => true]));
        $this->customer = Customer::query()->create([
            'full_name' => 'عميل فترة',
            'phone' => '01005554433',
            'birth_date' => '1990-01-01',
            'license_number' => 'LIC-PERIOD',
            'license_expires_on' => now()->addYears(2)->toDateString(),
            'status' => 'active',
        ]);
    }

    private function vehicle(string $code, string $plate): Vehicle
    {
        return Vehicle::query()->create([
            'code' => $code,
            'plate' => $plate,
            'brand' => 'تويوتا',
            'model' => 'كورولا',
            'year' => 2023,
            'category' => 'اقتصادي',
            'fuel_type' => 'بنزين',
            'odometer' => 1000,
            'daily_rate' => 500,
            'default_deposit' => 1000,
            'is_active' => true,
        ]);
    }

    public function test_period_filters_available_reserved_and_rented(): void
    {
        $free = $this->vehicle('PER-FREE', 'ف ر 1');
        $reserved = $this->vehicle('PER-RES', 'ف ر 2');
        $rented = $this->vehicle('PER-REN', 'ف ر 3');
        $busyOtherWindow = $this->vehicle('PER-OTHER', 'ف ر 4');

        Contract::query()->create([
            'number' => 'C-PER-RES',
            'customer_id' => $this->customer->id,
            'vehicle_id' => $reserved->id,
            'status' => 'approved',
            'starts_at' => '2026-04-05T10:00:00+02:00',
            'planned_ends_at' => '2026-04-12T10:00:00+02:00',
            'frozen_daily_rate' => 500,
            'frozen_agreed_deposit' => 1000,
        ]);
        Contract::query()->create([
            'number' => 'C-PER-REN',
            'customer_id' => $this->customer->id,
            'vehicle_id' => $rented->id,
            'status' => 'active',
            'starts_at' => '2026-04-01T10:00:00+02:00',
            'planned_ends_at' => '2026-04-20T10:00:00+02:00',
            'frozen_daily_rate' => 500,
            'frozen_agreed_deposit' => 1000,
        ]);
        Contract::query()->create([
            'number' => 'C-PER-OTHER',
            'customer_id' => $this->customer->id,
            'vehicle_id' => $busyOtherWindow->id,
            'status' => 'approved',
            'starts_at' => '2026-05-01T10:00:00+02:00',
            'planned_ends_at' => '2026-05-10T10:00:00+02:00',
            'frozen_daily_rate' => 500,
            'frozen_agreed_deposit' => 1000,
        ]);

        $from = '2026-04-01';
        $to = '2026-04-15';

        $available = collect(
            $this->getJson("/api/vehicles?status=available&from={$from}&to={$to}&per_page=50")
                ->assertOk()
                ->json('data')
        )->pluck('id');
        $this->assertTrue($available->contains($free->id));
        $this->assertTrue($available->contains($busyOtherWindow->id), 'محجوز خارج الفترة يبقى متاحاً');
        $this->assertFalse($available->contains($reserved->id));
        $this->assertFalse($available->contains($rented->id));

        $reservedIds = collect(
            $this->getJson("/api/vehicles?status=reserved&from={$from}&to={$to}&per_page=50")
                ->assertOk()
                ->json('data')
        )->pluck('id');
        $this->assertTrue($reservedIds->contains($reserved->id));
        $this->assertFalse($reservedIds->contains($busyOtherWindow->id));
        $this->assertFalse($reservedIds->contains($rented->id));

        $rentedIds = collect(
            $this->getJson("/api/vehicles?status=rented&from={$from}&to={$to}&per_page=50")
                ->assertOk()
                ->json('data')
        )->pluck('id');
        $this->assertTrue($rentedIds->contains($rented->id));
        $this->assertFalse($rentedIds->contains($reserved->id));
    }

    public function test_period_without_status_defaults_to_available_in_window(): void
    {
        $free = $this->vehicle('PER-DEF-FREE', 'ف د 1');
        $busy = $this->vehicle('PER-DEF-BUSY', 'ف د 2');

        Contract::query()->create([
            'number' => 'C-PER-DEF',
            'customer_id' => $this->customer->id,
            'vehicle_id' => $busy->id,
            'status' => 'approved',
            'starts_at' => '2026-06-05T10:00:00+02:00',
            'planned_ends_at' => '2026-06-12T10:00:00+02:00',
            'frozen_daily_rate' => 500,
            'frozen_agreed_deposit' => 1000,
        ]);

        $ids = collect(
            $this->getJson('/api/vehicles?from=2026-06-01&to=2026-06-15&per_page=50')
                ->assertOk()
                ->json('data')
        )->pluck('id');

        $this->assertTrue($ids->contains($free->id));
        $this->assertFalse($ids->contains($busy->id));
    }

    public function test_sort_plate_asc(): void
    {
        $this->vehicle('S1', 'ب ب 2');
        $this->vehicle('S2', 'ا ا 1');

        $ids = collect(
            $this->getJson('/api/vehicles?sort=plate_asc&per_page=50')
                ->assertOk()
                ->json('data')
        )->pluck('plate')->all();

        $filtered = array_values(array_intersect($ids, ['ا ا 1', 'ب ب 2']));
        $this->assertSame(['ا ا 1', 'ب ب 2'], $filtered);
    }
}
