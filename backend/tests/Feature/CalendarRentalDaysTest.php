<?php

namespace Tests\Feature;

use App\Models\Contract;
use App\Models\Customer;
use App\Models\Role;
use App\Models\TenantSetting;
use App\Models\User;
use App\Models\Vehicle;
use App\Services\Accounting\AccountingService;
use App\Services\Contracts\ContractLedgerMath;
use App\Services\Contracts\ContractPricingService;
use App\Support\PermissionCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class CalendarRentalDaysTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        PermissionCatalog::ensureSeeded();
        app(AccountingService::class)->ensureChartOfAccounts();
        TenantSetting::query()->create([
            'center_name' => 'اختبار عد تقويمي',
            'print_footer' => 'تذييل',
            'feature_flags' => [],
            'operational' => [],
        ]);
    }

    public function test_new_contract_uses_calendar_inclusive_seven_days(): void
    {
        $adminRole = Role::query()->where('name', 'super_admin')->firstOrFail();
        Sanctum::actingAs(User::factory()->create([
            'role_id' => $adminRole->id,
            'password' => Hash::make('password'),
            'is_active' => true,
        ]));

        $customer = Customer::query()->create([
            'full_name' => 'عميل تقويم',
            'phone' => '01099998888',
            'birth_date' => '1990-01-01',
            'license_number' => 'LIC-CAL',
            'license_expires_on' => now()->addYear()->toDateString(),
            'status' => 'active',
        ]);
        $vehicle = Vehicle::query()->create([
            'code' => 'CAL-1',
            'plate' => 'ق و 77',
            'brand' => 'هيونداي',
            'model' => 'النترا',
            'year' => 2023,
            'category' => 'اقتصادي',
            'fuel_type' => 'بنزين',
            'odometer' => 1000,
            'daily_rate' => 1000,
            'default_deposit' => 2000,
            'is_active' => true,
        ]);

        $res = $this->postJson('/api/contracts', [
            'customer_id' => $customer->id,
            'vehicle_id' => $vehicle->id,
            'starts_at' => '2026-11-29T10:00:00',
            'planned_ends_at' => '2026-12-05T10:00:00',
            'daily_rate' => 1000,
            'payment_amount' => 1000,
            'payment_method' => 'cash',
            'balance_due_on' => '2026-12-01',
        ])->assertCreated();

        $id = (int) $res->json('data.id');
        $contract = Contract::query()->findOrFail($id);
        $this->assertSame(ContractPricingService::DAY_BASIS_CALENDAR, $contract->rental_day_basis);

        $ledger = app(ContractLedgerMath::class)->livePeriodRent($contract);
        // ٧ أيام × ١٠٠٠ (شريحة يومي ١–١٠)
        $this->assertSame(7000, $ledger);
    }

    public function test_legacy_contract_keeps_elapsed_24h_six_days(): void
    {
        $customer = Customer::query()->create([
            'full_name' => 'عميل قديم',
            'phone' => '01088887777',
            'birth_date' => '1991-01-01',
            'license_number' => 'LIC-OLD',
            'license_expires_on' => now()->addYear()->toDateString(),
            'status' => 'active',
        ]);
        $vehicle = Vehicle::query()->create([
            'code' => 'OLD-1',
            'plate' => 'ق د 11',
            'brand' => 'كيا',
            'model' => 'ريو',
            'year' => 2021,
            'category' => 'اقتصادي',
            'fuel_type' => 'بنزين',
            'odometer' => 2000,
            'daily_rate' => 1000,
            'default_deposit' => 2000,
            'is_active' => true,
        ]);

        $contract = Contract::query()->create([
            'number' => 'C-OLD-DAYS',
            'customer_id' => $customer->id,
            'vehicle_id' => $vehicle->id,
            'status' => 'active',
            'starts_at' => '2026-11-29 10:00:00',
            'planned_ends_at' => '2026-12-05 10:00:00',
            'rental_day_basis' => ContractPricingService::DAY_BASIS_ELAPSED_24H,
            'rent_basis' => 'daily',
            'frozen_daily_rate' => 1000,
            'frozen_agreed_deposit' => 2000,
            'frozen_daily_km_allowance' => 200,
            'frozen_excess_km_rate' => 5,
            'frozen_min_days' => 1,
        ]);

        $ledger = app(ContractLedgerMath::class)->livePeriodRent($contract);
        // ٦ أيام × ١٠٠٠ — لا يقفز لـ ٧
        $this->assertSame(6000, $ledger);
    }
}
