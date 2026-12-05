<?php

namespace Tests\Feature;

use App\Models\Contract;
use App\Models\Customer;
use App\Models\Role;
use App\Models\TenantSetting;
use App\Models\User;
use App\Models\Vehicle;
use App\Services\Accounting\AccountingService;
use App\Services\Contracts\ContractPricingService;
use App\Support\PermissionCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * تعميم «إيجار المدة النهائي» و«رسوم التأخير» على العقود القديمة (calendar / elapsed).
 */
class LegacyReturnFinalRentTest extends TestCase
{
    use RefreshDatabase;

    private Customer $customer;

    private Vehicle $vehicle;

    protected function setUp(): void
    {
        parent::setUp();
        PermissionCatalog::ensureSeeded();
        app(AccountingService::class)->ensureChartOfAccounts();
        TenantSetting::query()->create([
            'center_name' => 'اختبار عقود قديمة',
            'print_footer' => 'تذييل',
            'feature_flags' => [],
            'operational' => [],
        ]);
        $adminRole = Role::query()->where('name', 'super_admin')->firstOrFail();
        Sanctum::actingAs(User::factory()->create([
            'role_id' => $adminRole->id,
            'password' => Hash::make('password'),
            'is_active' => true,
        ]));
        $this->customer = Customer::query()->create([
            'full_name' => 'عميل تقويمي',
            'phone' => '01088887777',
            'birth_date' => '1990-01-01',
            'license_number' => 'LIC-CAL',
            'license_expires_on' => now()->addYear()->toDateString(),
            'status' => 'active',
        ]);
        $this->vehicle = Vehicle::query()->create([
            'code' => 'CAL-1',
            'plate' => 'ق د 22',
            'brand' => 'كيا',
            'model' => 'سبورتاج',
            'year' => 2022,
            'category' => 'اقتصادي',
            'fuel_type' => 'بنزين',
            'odometer' => 5000,
            'daily_rate' => 1000,
            'default_deposit' => 2000,
            'is_active' => true,
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function createCalendarContract(): int
    {
        $res = $this->postJson('/api/contracts', [
            'customer_id' => $this->customer->id,
            'vehicle_id' => $this->vehicle->id,
            'starts_at' => '2026-12-01T10:00:00',
            'planned_ends_at' => '2026-12-05T10:00:00',
            'daily_rate' => 1000,
            'payment_amount' => 1000,
            'payment_method' => 'cash',
            'balance_due_on' => '2026-12-10',
            'deposit_amount' => 0,
        ])->assertCreated();

        $id = (int) $res->json('data.id');
        $contract = Contract::query()->findOrFail($id);
        $this->assertSame(ContractPricingService::DAY_BASIS_CALENDAR, $contract->rental_day_basis);

        return $id;
    }

    private function handover(int $id, int $odo = 5000): void
    {
        $this->postJson("/api/contracts/{$id}/approve")->assertOk();
        $this->postJson("/api/contracts/{$id}/handover", [
            'odometer_out' => $odo,
        ])->assertOk();
    }

    public function test_calendar_early_return_accepts_period_rent_override(): void
    {
        Carbon::setTestNow('2026-12-01 09:00:00');
        $id = $this->createCalendarContract();
        Carbon::setTestNow('2026-12-01 10:00:00');
        $this->handover($id);

        Carbon::setTestNow('2026-12-03 12:00:00');
        $this->postJson("/api/contracts/{$id}/return", [
            'odometer_in' => 5100,
            'period_rent_amount' => 2500,
        ])->assertOk();

        $contract = Contract::query()->findOrFail($id);
        $this->assertSame(ContractPricingService::DAY_BASIS_CALENDAR, $contract->rental_day_basis);
        $this->assertSame(2500, (int) $contract->period_rent);
        $this->assertSame(2500, (int) $contract->final_total);
    }

    public function test_calendar_late_return_accepts_late_fee_override(): void
    {
        Carbon::setTestNow('2026-12-01 09:00:00');
        $id = $this->createCalendarContract();
        Carbon::setTestNow('2026-12-01 10:00:00');
        $this->handover($id);

        // نهاية مخططة 5/12 — استلام 7/12
        Carbon::setTestNow('2026-12-07 10:00:00');
        $this->postJson("/api/contracts/{$id}/return", [
            'odometer_in' => 5200,
            'period_rent_amount' => 5000,
            'late_fee_amount' => 750,
        ])->assertOk();

        $contract = Contract::query()->findOrFail($id);
        $this->assertSame(5000, (int) $contract->period_rent);
        $this->assertSame(750, (int) $contract->late_fee_amount);
        $this->assertGreaterThan(0, (int) $contract->tagged_late_days);
        $this->assertSame(5750, (int) $contract->final_total);
    }

    public function test_elapsed_early_return_accepts_period_rent_override(): void
    {
        Carbon::setTestNow('2026-12-01 09:00:00');
        $id = $this->createCalendarContract();
        Contract::query()->whereKey($id)->update([
            'rental_day_basis' => ContractPricingService::DAY_BASIS_ELAPSED_24H,
        ]);
        Carbon::setTestNow('2026-12-01 10:00:00');
        $this->handover($id);

        Carbon::setTestNow('2026-12-03 10:00:00');
        $this->postJson("/api/contracts/{$id}/return", [
            'odometer_in' => 5100,
            'period_rent_amount' => 1800,
        ])->assertOk();

        $contract = Contract::query()->findOrFail($id);
        $this->assertSame(ContractPricingService::DAY_BASIS_ELAPSED_24H, $contract->rental_day_basis);
        $this->assertSame(1800, (int) $contract->period_rent);
        $this->assertSame(1800, (int) $contract->final_total);
    }
}
