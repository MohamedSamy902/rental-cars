<?php

namespace Tests\Feature;

use App\Models\Contract;
use App\Models\Customer;
use App\Models\Role;
use App\Models\TenantSetting;
use App\Models\User;
use App\Models\Vehicle;
use App\Services\Accounting\AccountingService;
use App\Support\PermissionCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * قائمة اختيار العربية في عقد جديد لازم تُصفّى بنفس منطق recommend،
 * وإلا تظهر عربية ثم تُرفض بعد الاختيار.
 */
class ContractVehicleSearchAvailabilityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        PermissionCatalog::ensureSeeded();
        app(AccountingService::class)->ensureChartOfAccounts();
        TenantSetting::query()->create([
            'center_name' => 'اختبار توفر العربية',
            'print_footer' => 'تذييل',
            'feature_flags' => [],
            'operational' => [],
        ]);
    }

    public function test_unfiltered_vehicles_list_includes_busy_car_that_recommend_excludes(): void
    {
        $adminRole = Role::query()->where('name', 'super_admin')->firstOrFail();
        Sanctum::actingAs(User::factory()->create([
            'role_id' => $adminRole->id,
            'is_active' => true,
        ]));

        $customer = Customer::query()->create([
            'full_name' => 'عميل مشغول',
            'phone' => '01011112222',
            'birth_date' => '1990-01-01',
            'license_number' => 'LIC-BUSY',
            'license_expires_on' => now()->addYear()->toDateString(),
            'status' => 'active',
        ]);
        $busy = Vehicle::query()->create([
            'code' => 'BUSY-1',
            'plate' => 'ب ش 99',
            'brand' => 'هيونداي',
            'model' => 'النترا',
            'year' => 2023,
            'category' => 'اقتصادي',
            'fuel_type' => 'بنزين',
            'odometer' => 10000,
            'daily_rate' => 500,
            'default_deposit' => 2000,
            'is_active' => true,
        ]);
        $free = Vehicle::query()->create([
            'code' => 'FREE-1',
            'plate' => 'ف ر 11',
            'brand' => 'كيا',
            'model' => 'ريو',
            'year' => 2022,
            'category' => 'اقتصادي',
            'fuel_type' => 'بنزين',
            'odometer' => 8000,
            'daily_rate' => 400,
            'default_deposit' => 1500,
            'is_active' => true,
        ]);

        $from = now()->addDay()->startOfDay();
        $to = now()->addDays(10)->endOfDay();

        Contract::query()->create([
            'number' => 'C-BUSY-OVERLAP',
            'customer_id' => $customer->id,
            'vehicle_id' => $busy->id,
            'status' => 'active',
            'starts_at' => $from->copy()->subDay(),
            'planned_ends_at' => $to->copy()->addDay(),
            'frozen_daily_rate' => 500,
            'frozen_agreed_deposit' => 2000,
            'frozen_daily_km_allowance' => 200,
            'frozen_excess_km_rate' => 5,
            'frozen_min_days' => 1,
        ]);

        $fromQ = urlencode($from->toIso8601String());
        $toQ = urlencode($to->toIso8601String());

        $recommendIds = collect(
            $this->getJson("/api/vehicles/recommend?from={$fromQ}&to={$toQ}")
                ->assertOk()
                ->json('data')
        )->pluck('id');

        $this->assertFalse($recommendIds->contains($busy->id), 'Busy car must not appear in recommend');
        $this->assertTrue($recommendIds->contains($free->id), 'Free car must appear in recommend');

        $plainIds = collect(
            $this->getJson('/api/vehicles?per_page=50')
                ->assertOk()
                ->json('data')
        )->pluck('id');

        $this->assertTrue(
            $plainIds->contains($busy->id),
            'Unfiltered /vehicles includes busy cars — UI must not use this for booking search'
        );

        $availableIds = collect(
            $this->getJson("/api/vehicles?status=available&from={$fromQ}&to={$toQ}&per_page=50")
                ->assertOk()
                ->json('data')
        )->pluck('id');

        $this->assertFalse($availableIds->contains($busy->id));
        $this->assertTrue($availableIds->contains($free->id));
    }
}
