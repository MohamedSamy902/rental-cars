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

class VehicleReservedAnytimeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        PermissionCatalog::ensureSeeded();
        TenantSetting::query()->create([
            'center_name' => 'اختبار محجوز',
            'feature_flags' => [],
            'operational' => [],
        ]);
        $admin = Role::query()->where('name', 'super_admin')->firstOrFail();
        Sanctum::actingAs(User::factory()->create(['role_id' => $admin->id, 'is_active' => true]));
    }

    public function test_future_approved_booking_shows_reserved_not_available(): void
    {
        $customer = Customer::query()->create([
            'full_name' => 'عميل مستقبلي',
            'phone' => '01003334455',
            'birth_date' => '1990-01-01',
            'license_number' => 'LIC-FUT',
            'license_expires_on' => now()->addYears(2)->toDateString(),
            'status' => 'active',
        ]);
        $vehicle = Vehicle::query()->create([
            'code' => 'FUT-1',
            'plate' => 'م ح 9001',
            'brand' => 'نيسان',
            'model' => 'صني',
            'year' => 2022,
            'category' => 'اقتصادي',
            'fuel_type' => 'بنزين',
            'odometer' => 1000,
            'daily_rate' => 400,
            'default_deposit' => 1000,
            'is_active' => true,
        ]);

        Contract::query()->create([
            'number' => 'C-FUT-1',
            'customer_id' => $customer->id,
            'vehicle_id' => $vehicle->id,
            'status' => 'approved',
            'starts_at' => now()->addDays(3),
            'planned_ends_at' => now()->addDays(10),
            'frozen_daily_rate' => 400,
            'frozen_agreed_deposit' => 1000,
        ]);

        $available = collect(
            $this->getJson('/api/vehicles?status=available&per_page=50')->assertOk()->json('data')
        )->pluck('id');
        $this->assertFalse($available->contains($vehicle->id));

        $reserved = collect(
            $this->getJson('/api/vehicles?status=reserved&per_page=50')->assertOk()->json('data')
        )->keyBy('id');
        $this->assertTrue($reserved->has($vehicle->id));
        $this->assertSame('reserved', $reserved->get($vehicle->id)['status']);
    }

    public function test_pending_booking_also_counts_as_reserved(): void
    {
        $customer = Customer::query()->create([
            'full_name' => 'عميل معلّق',
            'phone' => '01006667788',
            'birth_date' => '1990-01-01',
            'license_number' => 'LIC-PEND',
            'license_expires_on' => now()->addYears(2)->toDateString(),
            'status' => 'active',
        ]);
        $vehicle = Vehicle::query()->create([
            'code' => 'PEND-1',
            'plate' => 'م ح 9002',
            'brand' => 'هيونداي',
            'model' => 'أكسنت',
            'year' => 2021,
            'category' => 'اقتصادي',
            'fuel_type' => 'بنزين',
            'odometer' => 2000,
            'daily_rate' => 350,
            'default_deposit' => 1000,
            'is_active' => true,
        ]);

        Contract::query()->create([
            'number' => 'C-PEND-1',
            'customer_id' => $customer->id,
            'vehicle_id' => $vehicle->id,
            'status' => 'pending',
            'starts_at' => now()->addDay(),
            'planned_ends_at' => now()->addDays(5),
            'frozen_daily_rate' => 350,
            'frozen_agreed_deposit' => 1000,
        ]);

        $row = collect(
            $this->getJson('/api/vehicles?status=reserved&per_page=50')->assertOk()->json('data')
        )->firstWhere('id', $vehicle->id);
        $this->assertNotNull($row);
        $this->assertSame('reserved', $row['status']);
    }
}
