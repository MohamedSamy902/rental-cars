<?php

namespace Tests\Feature;

use App\Models\Contract;
use App\Models\Customer;
use App\Models\Payment;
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
 * مصفوفة إقفال الاستلام: في الموعد · مبكر · متأخر · تحصيل متبقي · فائض · بدون زيادة تلقائية.
 */
class ReturnCloseScenariosTest extends TestCase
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
            'center_name' => 'اختبار إقفال',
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
            'full_name' => 'عميل إقفال',
            'phone' => '01055554444',
            'birth_date' => '1990-01-01',
            'license_number' => 'LIC-CLOSE',
            'license_expires_on' => now()->addYear()->toDateString(),
            'status' => 'active',
        ]);
        $this->vehicle = Vehicle::query()->create([
            'code' => 'CLS-1',
            'plate' => 'ص ق 11',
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
    private function openHandover(int $days, int $payment, string $startDate = '2026-12-01'): int
    {
        Carbon::setTestNow($startDate.' 09:00:00');
        $res = $this->postJson('/api/contracts', [
            'customer_id' => $this->customer->id,
            'vehicle_id' => $this->vehicle->id,
            'starts_at' => $startDate,
            'duration_days' => $days,
            'daily_rate' => 2500,
            'payment_amount' => $payment,
            'payment_method' => 'cash',
            'balance_due_on' => Carbon::parse($startDate)->addDays(10)->toDateString(),
            'deposit_amount' => 0,
        ])->assertCreated();
        $id = (int) $res->json('data.id');
        Carbon::setTestNow($startDate.' 10:00:00');
        $this->postJson("/api/contracts/{$id}/approve")->assertOk();
        $this->postJson("/api/contracts/{$id}/handover", ['odometer_out' => 1000])->assertOk();

        return $id;
    }

    public function test_on_time_keeps_booked_rent_without_late_fee(): void
    {
        $id = $this->openHandover(2, 5000);
        // نهاية متوقعة 3/12 10:00
        Carbon::setTestNow('2026-12-03 10:00:00');
        $this->postJson("/api/contracts/{$id}/return", [
            'odometer_in' => 1100,
            'period_rent_amount' => 5000,
            'late_fee_amount' => 0,
            'excess_km_amount' => 0,
            'remaining_collected' => true,
            'remaining_payment_method' => 'cash',
        ])->assertOk();

        $c = Contract::query()->findOrFail($id);
        $this->assertSame(5000, (int) $c->period_rent);
        $this->assertSame(0, (int) ($c->late_fee_amount ?? 0));
        $this->assertSame(5000, (int) $c->final_total);
        $this->assertSame(0, (int) $c->tagged_late_days);
    }

    public function test_early_with_full_rent_override_keeps_booked_total(): void
    {
        $id = $this->openHandover(5, 12500);
        Carbon::setTestNow('2026-12-03 12:00:00'); // استخدام ~2 يوم وساعات من 5
        $this->postJson("/api/contracts/{$id}/return", [
            'odometer_in' => 1200,
            'period_rent_amount' => 12500, // المشغّل يثبت الإجمالي الكامل
            'excess_km_amount' => 0,
            'surplus_action' => 'credit',
        ])->assertOk();

        $c = Contract::query()->findOrFail($id);
        $this->assertSame(12500, (int) $c->period_rent);
        $this->assertSame(12500, (int) $c->final_total);
        $this->assertLessThan(5, (int) $c->approved_days);
    }

    public function test_early_lowered_rent_refunds_surplus(): void
    {
        $id = $this->openHandover(5, 12500);
        Carbon::setTestNow('2026-12-03 12:00:00');
        $this->postJson("/api/contracts/{$id}/return", [
            'odometer_in' => 1200,
            'period_rent_amount' => 7500,
            'excess_km_amount' => 0,
            'surplus_action' => 'refund',
            'surplus_payment_method' => 'cash',
        ])->assertOk();

        $c = Contract::query()->findOrFail($id);
        $this->assertSame(7500, (int) $c->period_rent);
        $this->assertSame(7500, (int) $c->final_total);
        $refund = (int) Payment::query()
            ->where('link_type', 'contract')
            ->where('link_id', $id)
            ->where('direction', 'out')
            ->sum('amount');
        $this->assertSame(5000, $refund);
    }

    public function test_short_late_hours_no_auto_fee_keeps_rent(): void
    {
        $id = $this->openHandover(2, 5000);
        Carbon::setTestNow('2026-12-03 13:25:00'); // +3س25د
        $this->postJson("/api/contracts/{$id}/return", [
            'odometer_in' => 1100,
            'period_rent_amount' => 5000,
            'late_fee_amount' => 0,
            'excess_km_amount' => 0,
            'remaining_collected' => true,
        ])->assertOk();

        $c = Contract::query()->findOrFail($id);
        $this->assertSame(5000, (int) $c->period_rent);
        $this->assertSame(0, (int) $c->late_fee_amount);
        $this->assertSame(5000, (int) $c->final_total);
        $this->assertSame(1, (int) $c->tagged_late_days);
    }

    public function test_late_manual_fee_adds_to_final_and_can_collect_remaining(): void
    {
        $id = $this->openHandover(2, 5000);
        Carbon::setTestNow('2026-12-04 11:00:00');
        $this->postJson("/api/contracts/{$id}/return", [
            'odometer_in' => 1100,
            'period_rent_amount' => 5000,
            'late_fee_amount' => 1000,
            'excess_km_amount' => 0,
            'remaining_collected' => true,
            'remaining_payment_method' => 'cash',
        ])->assertOk();

        $c = Contract::query()->findOrFail($id);
        $this->assertSame(5000, (int) $c->period_rent);
        $this->assertSame(1000, (int) $c->late_fee_amount);
        $this->assertSame(6000, (int) $c->final_total);
        $paidIn = (int) Payment::query()
            ->where('link_type', 'contract')
            ->where('link_id', $id)
            ->where('direction', 'in')
            ->sum('amount');
        $this->assertSame(6000, $paidIn);
    }

    public function test_late_without_fee_key_defaults_to_zero(): void
    {
        $id = $this->openHandover(2, 5000);
        Carbon::setTestNow('2026-12-04 11:00:00');
        $this->postJson("/api/contracts/{$id}/return", [
            'odometer_in' => 1100,
            'period_rent_amount' => 5000,
            'excess_km_amount' => 0,
            'remaining_collected' => true,
        ])->assertOk();

        $c = Contract::query()->findOrFail($id);
        $this->assertSame(0, (int) $c->late_fee_amount);
        $this->assertSame(5000, (int) $c->final_total);
    }

    public function test_calendar_late_does_not_inflate_rent(): void
    {
        Carbon::setTestNow('2026-12-05 09:00:00');
        $res = $this->postJson('/api/contracts', [
            'customer_id' => $this->customer->id,
            'vehicle_id' => $this->vehicle->id,
            'starts_at' => '2026-12-05T10:00:00',
            'planned_ends_at' => '2026-12-07T10:00:00',
            'daily_rate' => 2500,
            'payment_amount' => 7500,
            'payment_method' => 'cash',
            'balance_due_on' => '2026-12-12',
            'deposit_amount' => 0,
        ])->assertCreated();
        $id = (int) $res->json('data.id');
        $this->assertSame(ContractPricingService::DAY_BASIS_CALENDAR, Contract::query()->findOrFail($id)->rental_day_basis);

        Carbon::setTestNow('2026-12-05 10:00:00');
        $this->postJson("/api/contracts/{$id}/approve")->assertOk();
        $this->postJson("/api/contracts/{$id}/handover", ['odometer_out' => 1000])->assertOk();

        Carbon::setTestNow('2026-12-08 12:00:00');
        $this->postJson("/api/contracts/{$id}/return", [
            'odometer_in' => 1300,
            'period_rent_amount' => 7500,
            'late_fee_amount' => 0,
            'excess_km_amount' => 0,
            'remaining_collected' => true,
        ])->assertOk();

        $c = Contract::query()->findOrFail($id);
        $this->assertSame(7500, (int) $c->period_rent);
        $this->assertSame(0, (int) $c->late_fee_amount);
        $this->assertSame(7500, (int) $c->final_total);
        $this->assertGreaterThan(0, (int) $c->tagged_late_days);
    }

    public function test_remaining_deferred_keeps_balance_due(): void
    {
        $id = $this->openHandover(2, 2000); // مدفوع جزئي
        Carbon::setTestNow('2026-12-03 10:00:00');
        $this->postJson("/api/contracts/{$id}/return", [
            'odometer_in' => 1100,
            'period_rent_amount' => 5000,
            'late_fee_amount' => 0,
            'excess_km_amount' => 0,
            'remaining_collected' => false,
            'balance_due_on' => '2026-12-20',
        ])->assertOk();

        $c = Contract::query()->findOrFail($id);
        $this->assertSame(5000, (int) $c->final_total);
        $this->assertSame('2026-12-20', optional($c->balance_due_on)?->toDateString() ?? (string) $c->balance_due_on);
        $paidIn = (int) Payment::query()
            ->where('link_type', 'contract')
            ->where('link_id', $id)
            ->where('direction', 'in')
            ->sum('amount');
        $this->assertSame(2000, $paidIn);
    }
}
