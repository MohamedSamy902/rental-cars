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

class ContractDurationHandoverTest extends TestCase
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
            'center_name' => 'اختبار مدة من التسليم',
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
            'full_name' => 'عميل مدة',
            'phone' => '01099990000',
            'birth_date' => '1990-01-01',
            'license_number' => 'LIC-DUR',
            'license_expires_on' => now()->addYear()->toDateString(),
            'status' => 'active',
        ]);
        $this->vehicle = Vehicle::query()->create([
            'code' => 'DUR-1',
            'plate' => 'م د 11',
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
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function createByDuration(int $days, string $startDate, array $extra = []): int
    {
        $res = $this->postJson('/api/contracts', array_merge([
            'customer_id' => $this->customer->id,
            'vehicle_id' => $this->vehicle->id,
            'starts_at' => $startDate,
            'duration_days' => $days,
            'daily_rate' => 1000,
            'payment_amount' => 1000,
            'payment_method' => 'cash',
            'balance_due_on' => now()->addDays(5)->toDateString(),
        ], $extra));
        $res->assertCreated();

        return (int) $res->json('data.id');
    }

    private function handover(int $id, int $odo = 1000): void
    {
        $this->postJson("/api/contracts/{$id}/approve")->assertOk();
        $this->postJson("/api/contracts/{$id}/handover", ['odometer_out' => $odo])->assertOk();
    }

    public function test_duration_days_sets_planned_end_and_handover_basis(): void
    {
        Carbon::setTestNow('2026-12-01 09:00:00');
        $id = $this->createByDuration(5, '2026-12-10');

        $contract = Contract::query()->findOrFail($id);
        $this->assertSame(ContractPricingService::DAY_BASIS_HANDOVER_24H, $contract->rental_day_basis);
        $this->assertSame(5, (int) $contract->booked_days);
        $this->assertSame('2026-12-10 00:00:00', $contract->starts_at->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-15 00:00:00', $contract->planned_ends_at->format('Y-m-d H:i:s'));
    }

    public function test_legacy_payload_with_end_date_keeps_calendar_basis(): void
    {
        Carbon::setTestNow('2026-12-01 09:00:00');
        $res = $this->postJson('/api/contracts', [
            'customer_id' => $this->customer->id,
            'vehicle_id' => $this->vehicle->id,
            'starts_at' => '2026-12-10T10:00:00',
            'planned_ends_at' => '2026-12-14T10:00:00',
            'daily_rate' => 1000,
            'payment_amount' => 1000,
            'payment_method' => 'cash',
            'balance_due_on' => now()->addDays(5)->toDateString(),
        ])->assertCreated();

        $contract = Contract::query()->findOrFail((int) $res->json('data.id'));
        $this->assertSame(ContractPricingService::DAY_BASIS_CALENDAR, $contract->rental_day_basis);
        $this->assertNull($contract->booked_days);
    }

    public function test_handover_starts_the_clock_and_moves_end_by_booked_days(): void
    {
        Carbon::setTestNow('2026-12-01 09:00:00');
        $id = $this->createByDuration(5, '2026-12-03');

        Carbon::setTestNow('2026-12-04 14:30:00');
        $this->handover($id);

        $contract = Contract::query()->findOrFail($id);
        $this->assertSame('2026-12-04 14:30:00', $contract->starts_at->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-09 14:30:00', $contract->planned_ends_at->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-03 00:00:00', $contract->scheduled_starts_at->format('Y-m-d H:i:s'));
        $this->assertSame(5, (int) $contract->approved_days);
    }

    public function test_handover_rejected_when_shifted_window_hits_another_booking(): void
    {
        Carbon::setTestNow('2026-12-01 09:00:00');
        $first = $this->createByDuration(5, '2026-12-03');
        $this->createByDuration(3, '2026-12-08', ['payment_amount' => 500]);

        Carbon::setTestNow('2026-12-04 10:00:00');
        $this->postJson("/api/contracts/{$first}/approve")->assertOk();
        $this->postJson("/api/contracts/{$first}/handover", ['odometer_out' => 1000])
            ->assertStatus(422)
            ->assertJsonPath('message', fn ($m) => str_contains((string) $m, 'لا يمكن التسليم الآن'));

        $this->assertSame('approved', Contract::query()->findOrFail($first)->status);
    }

    public function test_early_return_counts_started_24h_days_and_records_when(): void
    {
        Carbon::setTestNow('2026-12-01 09:00:00');
        $id = $this->createByDuration(5, '2026-12-01');
        Carbon::setTestNow('2026-12-01 10:00:00');
        $this->handover($id);

        Carbon::setTestNow('2026-12-03 15:00:00');
        $this->postJson("/api/contracts/{$id}/return", ['odometer_in' => 1100])->assertOk();

        $contract = Contract::query()->findOrFail($id);
        $this->assertSame('2026-12-03 15:00:00', $contract->actual_ends_at->format('Y-m-d H:i:s'));
        $this->assertSame(3, (int) $contract->approved_days);
        $this->assertSame(3000, (int) $contract->period_rent);
        $this->assertSame(0, (int) $contract->tagged_late_days);
        $this->assertNull($contract->late_fee_amount);
        $this->assertSame(3000, (int) $contract->final_total);
    }

    public function test_early_return_rent_override_partial_amount(): void
    {
        Carbon::setTestNow('2026-12-01 09:00:00');
        $id = $this->createByDuration(30, '2026-12-01');
        Carbon::setTestNow('2026-12-01 10:00:00');
        $this->handover($id);

        // استلام بعد 26 يوماً بالضبط — مبلغ يدوي جزئي بين إجمالي الحجز وإيجار الاستخدام
        Carbon::setTestNow('2026-12-27 10:00:00');
        $this->postJson("/api/contracts/{$id}/return", [
            'odometer_in' => 1100,
            'period_rent_amount' => 28500,
        ])->assertOk();

        $contract = Contract::query()->findOrFail($id);
        $this->assertSame(26, (int) $contract->approved_days);
        $this->assertSame(28500, (int) $contract->period_rent);
        $this->assertSame(28500, (int) $contract->final_total);
        $this->assertSame(0, (int) $contract->tagged_late_days);
    }

    public function test_early_return_rent_override_full_total(): void
    {
        Carbon::setTestNow('2026-12-01 09:00:00');
        $id = $this->createByDuration(30, '2026-12-01');
        Carbon::setTestNow('2026-12-01 10:00:00');
        $this->handover($id);

        // حساب إجمالي الحجز الكامل كما يحسبه السيرفس (شريحة حسب المدة)
        $total = app(ContractPricingService::class)->periodRent(
            30,
            app(ContractPricingService::class)->resolveRentBasisFromDays(30),
            1000,
        );

        Carbon::setTestNow('2026-12-16 10:00:00');
        $this->postJson("/api/contracts/{$id}/return", [
            'odometer_in' => 1100,
            'period_rent_amount' => $total,
        ])->assertOk();

        $contract = Contract::query()->findOrFail($id);
        $this->assertSame(15, (int) $contract->approved_days);
        $this->assertSame($total, (int) $contract->period_rent);
        $this->assertSame($total, (int) $contract->final_total);
    }

    public function test_early_return_rent_override_zero(): void
    {
        Carbon::setTestNow('2026-12-01 09:00:00');
        $id = $this->createByDuration(5, '2026-12-01');
        Carbon::setTestNow('2026-12-01 10:00:00');
        $this->handover($id);

        Carbon::setTestNow('2026-12-03 10:00:00');
        $this->postJson("/api/contracts/{$id}/return", [
            'odometer_in' => 1100,
            'period_rent_amount' => 0,
        ])->assertOk();

        $contract = Contract::query()->findOrFail($id);
        $this->assertSame(0, (int) $contract->period_rent);
        $this->assertSame(0, (int) $contract->final_total);
    }

    public function test_late_return_does_not_auto_charge_late_fee(): void
    {
        Carbon::setTestNow('2026-12-01 09:00:00');
        $id = $this->createByDuration(2, '2026-12-01');
        Carbon::setTestNow('2026-12-01 10:00:00');
        $this->handover($id);

        // نهاية متوقعة 3/12 10:00 — استلام 4/12 13:00 = تأخير ساعات/أيام؛ بلا late_fee_amount لا تُفرض زيادة.
        Carbon::setTestNow('2026-12-04 13:00:00');
        $this->postJson("/api/contracts/{$id}/return", ['odometer_in' => 1100])->assertOk();

        $contract = Contract::query()->findOrFail($id);
        $this->assertSame(2, (int) $contract->approved_days);
        $this->assertSame(2000, (int) $contract->period_rent);
        $this->assertSame(2, (int) $contract->tagged_late_days);
        $this->assertSame(0, (int) $contract->late_fee_amount);
        $this->assertSame(2000, (int) $contract->final_total);
    }

    public function test_short_late_hours_keep_booked_rent_without_fee(): void
    {
        Carbon::setTestNow('2026-12-01 09:00:00');
        $id = $this->createByDuration(2, '2026-12-01');
        Carbon::setTestNow('2026-12-01 10:00:00');
        $this->handover($id);

        // نهاية 3/12 10:00 — استلام بعد 3 ساعات و25 دقيقة فقط
        Carbon::setTestNow('2026-12-03 13:25:00');
        $this->postJson("/api/contracts/{$id}/return", [
            'odometer_in' => 1100,
            'late_fee_amount' => 0,
            'period_rent_amount' => 2000,
        ])->assertOk();

        $contract = Contract::query()->findOrFail($id);
        $this->assertSame(2, (int) $contract->approved_days);
        $this->assertSame(2000, (int) $contract->period_rent);
        $this->assertSame(1, (int) $contract->tagged_late_days);
        $this->assertSame(0, (int) $contract->late_fee_amount);
        $this->assertSame(2000, (int) $contract->final_total);
    }

    public function test_late_fee_override_is_final_even_zero(): void
    {
        Carbon::setTestNow('2026-12-01 09:00:00');
        $id = $this->createByDuration(2, '2026-12-01');
        Carbon::setTestNow('2026-12-01 10:00:00');
        $this->handover($id);

        Carbon::setTestNow('2026-12-04 10:00:00');
        $this->postJson("/api/contracts/{$id}/return", [
            'odometer_in' => 1100,
            'late_fee_amount' => 500,
        ])->assertOk();

        $contract = Contract::query()->findOrFail($id);
        $this->assertSame(1, (int) $contract->tagged_late_days);
        $this->assertSame(500, (int) $contract->late_fee_amount);
        $this->assertSame(2500, (int) $contract->final_total);

        $second = $this->createByDuration(2, '2026-12-10');
        Carbon::setTestNow('2026-12-10 10:00:00');
        $this->handover($second, 1100);
        Carbon::setTestNow('2026-12-13 10:00:00');
        $this->postJson("/api/contracts/{$second}/return", [
            'odometer_in' => 1200,
            'late_fee_amount' => 0,
        ])->assertOk();

        $free = Contract::query()->findOrFail($second);
        $this->assertSame(1, (int) $free->tagged_late_days);
        $this->assertSame(0, (int) $free->late_fee_amount);
        $this->assertSame(2000, (int) $free->final_total);
    }
}
