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

class LateReturnNoAutoChargeTest extends TestCase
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
            'center_name' => 'اختبار تأخير',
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
            'full_name' => 'عميل تأخير',
            'phone' => '01077776666',
            'birth_date' => '1990-01-01',
            'license_number' => 'LIC-LATE',
            'license_expires_on' => now()->addYear()->toDateString(),
            'status' => 'active',
        ]);
        $this->vehicle = Vehicle::query()->create([
            'code' => 'LATE-1',
            'plate' => 'ل ت 11',
            'brand' => 'هيونداي',
            'model' => 'توسان',
            'year' => 2022,
            'category' => 'اقتصادي',
            'fuel_type' => 'بنزين',
            'odometer' => 1000,
            'daily_rate' => 2500,
            'default_deposit' => 0,
            'is_active' => true,
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** @return int contract id */
    private function openCalendarContract(string $starts, string $ends, int $payment): int
    {
        $res = $this->postJson('/api/contracts', [
            'customer_id' => $this->customer->id,
            'vehicle_id' => $this->vehicle->id,
            'starts_at' => $starts,
            'planned_ends_at' => $ends,
            'daily_rate' => 2500,
            'payment_amount' => $payment,
            'payment_method' => 'cash',
            'balance_due_on' => Carbon::parse($ends)->addDays(3)->toDateString(),
            'deposit_amount' => 0,
        ])->assertCreated();

        $id = (int) $res->json('data.id');
        $this->assertSame(ContractPricingService::DAY_BASIS_CALENDAR, Contract::query()->findOrFail($id)->rental_day_basis);

        Carbon::setTestNow(Carbon::parse($starts));
        $this->postJson("/api/contracts/{$id}/approve")->assertOk();
        $this->postJson("/api/contracts/{$id}/handover", ['odometer_out' => 1000])->assertOk();

        return $id;
    }

    public function test_calendar_same_day_late_hours_keep_period_rent(): void
    {
        Carbon::setTestNow('2026-12-05 19:00:00');
        $id = $this->openCalendarContract('2026-12-05T19:46:00', '2026-12-07T19:46:00', 7500);

        Carbon::setTestNow('2026-12-07 23:12:00');
        $this->postJson("/api/contracts/{$id}/return", [
            'odometer_in' => 1100,
            'period_rent_amount' => 7500,
            'late_fee_amount' => 0,
            'excess_km_amount' => 0,
        ])->assertOk();

        $contract = Contract::query()->findOrFail($id);
        $this->assertSame(7500, (int) $contract->period_rent);
        $this->assertSame(0, (int) $contract->late_fee_amount);
        $this->assertSame(7500, (int) $contract->final_total);
        $this->assertSame(0, (int) $contract->tagged_late_days);
    }

    public function test_calendar_next_day_late_tags_without_inflating_rent(): void
    {
        Carbon::setTestNow('2026-12-08 09:00:00');
        $id = $this->openCalendarContract('2026-12-08T10:00:00', '2026-12-10T10:00:00', 7500);

        Carbon::setTestNow('2026-12-11 12:00:00');
        $this->postJson("/api/contracts/{$id}/return", [
            'odometer_in' => 1200,
            'period_rent_amount' => 7500,
            'late_fee_amount' => 0,
            'excess_km_amount' => 0,
        ])->assertOk();

        $contract = Contract::query()->findOrFail($id);
        $this->assertSame(7500, (int) $contract->period_rent);
        $this->assertSame(0, (int) $contract->late_fee_amount);
        $this->assertSame(7500, (int) $contract->final_total);
        $this->assertGreaterThan(0, (int) $contract->tagged_late_days);
    }
}
