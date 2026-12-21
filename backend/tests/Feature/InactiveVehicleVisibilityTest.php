<?php

namespace Tests\Feature;

use App\Models\Contract;
use App\Models\Customer;
use App\Models\Role;
use App\Models\TenantSetting;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\VehicleOwner;
use App\Models\WorkOrder;
use App\Support\PermissionCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class InactiveVehicleVisibilityTest extends TestCase
{
    use RefreshDatabase;

    private VehicleOwner $owner;

    private Vehicle $vehicle;

    protected function setUp(): void
    {
        parent::setUp();
        PermissionCatalog::ensureSeeded();
        TenantSetting::query()->create([
            'center_name' => 'اختبار إيقاف',
            'feature_flags' => [],
            'operational' => [],
        ]);
        Sanctum::actingAs(User::factory()->create([
            'role_id' => Role::query()->where('name', 'super_admin')->firstOrFail()->id,
            'is_active' => true,
        ]));

        $this->owner = VehicleOwner::query()->create([
            'full_name' => 'مالك الإيقاف',
            'phone' => '01001112233',
            'is_active' => true,
        ]);
        $this->vehicle = Vehicle::query()->create([
            'code' => 'OFF-1',
            'plate' => 'و ق ف 1',
            'brand' => 'تويوتا',
            'model' => 'كورولا',
            'year' => 2022,
            'category' => 'اقتصادي',
            'fuel_type' => 'بنزين',
            'odometer' => 2000,
            'daily_rate' => 400,
            'default_deposit' => 500,
            'is_active' => true,
            'owner_id' => $this->owner->id,
            'owner_monthly_amount' => 9000,
            'owner_agreement_starts_on' => '2026-01-01',
            'owner_agreement_ends_on' => '2026-06-01',
        ]);
    }

    public function test_inactive_vehicle_leaves_operational_lists_but_stays_on_owner_and_history(): void
    {
        $customer = Customer::query()->create([
            'full_name' => 'عميل السجل',
            'phone' => '01009998877',
            'birth_date' => '1991-01-01',
            'license_number' => 'LIC-OFF',
            'license_expires_on' => now()->addYear()->toDateString(),
            'status' => 'active',
        ]);
        Contract::query()->create([
            'number' => 'C-OFF-1',
            'customer_id' => $customer->id,
            'vehicle_id' => $this->vehicle->id,
            'status' => 'completed',
            'starts_at' => '2026-03-01T10:00:00+02:00',
            'planned_ends_at' => '2026-03-04T10:00:00+02:00',
            'actual_ends_at' => '2026-03-04T10:00:00+02:00',
            'frozen_daily_rate' => 400,
            'frozen_agreed_deposit' => 500,
            'period_rent' => 1200,
            'final_total' => 1200,
        ]);
        WorkOrder::query()->create([
            'vehicle_id' => $this->vehicle->id,
            'status' => 'closed',
            'opened_on' => '2026-03-10',
            'closed_on' => '2026-03-10',
            'odometer' => 2100,
            'puts_in_maintenance' => false,
        ]);

        $this->putJson('/api/vehicles/'.$this->vehicle->id, ['is_active' => false])
            ->assertOk()
            ->assertJsonPath('data.is_active', false);

        $list = $this->getJson('/api/vehicles?search='.urlencode('و ق ف 1'))->assertOk();
        $this->assertFalse(collect($list->json('data'))->contains(fn ($row) => (int) $row['id'] === $this->vehicle->id));

        $available = $this->getJson('/api/vehicles?status=available&search='.urlencode('OFF-1'))->assertOk();
        $this->assertFalse(collect($available->json('data'))->contains(fn ($row) => (int) $row['id'] === $this->vehicle->id));

        $recommend = $this->getJson('/api/vehicles/recommend')->assertOk();
        $this->assertFalse(collect($recommend->json('data'))->contains(fn ($row) => (int) $row['id'] === $this->vehicle->id));

        $oil = $this->getJson('/api/work-orders?view=oil&tab=oil&search='.urlencode('OFF-1'))->assertOk();
        $this->assertFalse(collect($oil->json('data'))->contains(fn ($row) => (int) ($row['vehicle_id'] ?? 0) === $this->vehicle->id));

        $orders = $this->getJson('/api/work-orders?search='.urlencode('OFF-1'))->assertOk();
        $this->assertTrue(collect($orders->json('data'))->contains(fn ($row) => (int) ($row['vehicle_id'] ?? 0) === $this->vehicle->id));
        $this->assertDatabaseHas('work_orders', ['vehicle_id' => $this->vehicle->id, 'status' => 'closed']);
        $this->assertDatabaseHas('contracts', ['number' => 'C-OFF-1', 'vehicle_id' => $this->vehicle->id]);
        $this->assertDatabaseHas('vehicles', ['id' => $this->vehicle->id, 'is_active' => false, 'deleted_at' => null]);

        $history = $this->getJson('/api/work-orders?vehicle_id='.$this->vehicle->id)->assertOk();
        $this->assertTrue(collect($history->json('data'))->contains(fn ($row) => (int) ($row['vehicle_id'] ?? 0) === $this->vehicle->id));

        $contracts = $this->getJson('/api/contracts?search='.urlencode('و ق ف 1'))->assertOk();
        $this->assertTrue(collect($contracts->json('data'))->contains(fn ($row) => ($row['number'] ?? '') === 'C-OFF-1'));

        $owner = $this->getJson('/api/owners/'.$this->owner->id)->assertOk();
        $this->assertTrue(collect($owner->json('data.vehicles'))->contains(
            fn ($row) => (int) $row['id'] === $this->vehicle->id && $row['is_active'] === false
        ));

        $this->getJson('/api/vehicles/'.$this->vehicle->id)
            ->assertOk()
            ->assertJsonPath('data.is_active', false);

        $this->postJson('/api/work-orders', [
            'vehicle_id' => $this->vehicle->id,
            'odometer' => 2200,
            'next_service_on' => now()->addDays(20)->toDateString(),
            'lines' => [['description' => 'فحص', 'part_source' => 'purchase', 'quantity' => 1, 'unit_price' => 0]],
        ])->assertStatus(422);
    }

    public function test_cannot_deactivate_vehicle_with_open_contract(): void
    {
        $customer = Customer::query()->create([
            'full_name' => 'عميل مفتوح',
            'phone' => '01001230000',
            'birth_date' => '1990-02-02',
            'license_number' => 'LIC-OPEN',
            'license_expires_on' => now()->addYear()->toDateString(),
            'status' => 'active',
        ]);
        Contract::query()->create([
            'number' => 'C-OFF-OPEN',
            'customer_id' => $customer->id,
            'vehicle_id' => $this->vehicle->id,
            'status' => 'approved',
            'starts_at' => now()->addDay(),
            'planned_ends_at' => now()->addDays(3),
            'frozen_daily_rate' => 400,
            'frozen_agreed_deposit' => 500,
        ]);

        $this->putJson('/api/vehicles/'.$this->vehicle->id, ['is_active' => false])
            ->assertStatus(422);

        $this->assertTrue((bool) $this->vehicle->fresh()->is_active);
    }
}
