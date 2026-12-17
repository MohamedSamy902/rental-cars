<?php

namespace Tests\Feature;

use App\Models\Contract;
use App\Models\Customer;
use App\Models\JournalEntry;
use App\Models\Role;
use App\Models\TenantSetting;
use App\Models\User;
use App\Models\Vehicle;
use App\Services\Accounting\AccountingService;
use App\Services\Contracts\ContractAutoLateCloseCorrectionService;
use App\Services\Contracts\ContractPricingService;
use App\Support\PermissionCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class CorrectAutoLateClosesTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Customer $customer;

    private Vehicle $vehicle;

    protected function setUp(): void
    {
        parent::setUp();
        PermissionCatalog::ensureSeeded();
        app(AccountingService::class)->ensureChartOfAccounts();
        TenantSetting::query()->create([
            'center_name' => 'اختبار تصحيح تأخير',
            'print_footer' => 'تذييل',
            'feature_flags' => [],
            'operational' => [],
        ]);
        $adminRole = Role::query()->where('name', 'super_admin')->firstOrFail();
        $this->admin = User::factory()->create([
            'role_id' => $adminRole->id,
            'password' => Hash::make('password'),
            'is_active' => true,
        ]);
        Sanctum::actingAs($this->admin);
        $this->customer = Customer::query()->create([
            'full_name' => 'عميل تصحيح',
            'phone' => '01033332222',
            'birth_date' => '1990-01-01',
            'license_number' => 'LIC-FIX',
            'license_expires_on' => now()->addYear()->toDateString(),
            'status' => 'active',
        ]);
        $this->vehicle = Vehicle::query()->create([
            'code' => 'FIX-1',
            'plate' => 'ت ص 11',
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

    public function test_bulk_corrects_handover_auto_late_fee_and_credits_surplus(): void
    {
        Carbon::setTestNow('2026-12-01 09:00:00');
        $res = $this->postJson('/api/contracts', [
            'customer_id' => $this->customer->id,
            'vehicle_id' => $this->vehicle->id,
            'starts_at' => '2026-12-01',
            'duration_days' => 2,
            'daily_rate' => 2500,
            'payment_amount' => 5000,
            'payment_method' => 'cash',
            'balance_due_on' => '2026-12-10',
            'deposit_amount' => 0,
        ])->assertCreated();
        $id = (int) $res->json('data.id');

        Carbon::setTestNow('2026-12-01 10:00:00');
        $this->postJson("/api/contracts/{$id}/approve")->assertOk();
        $this->postJson("/api/contracts/{$id}/handover", ['odometer_out' => 1000])->assertOk();

        // Simulate OLD close behavior: auto late fee = 1 * 2500 (and collect it)
        Carbon::setTestNow('2026-12-03 13:25:00');
        // Force old path by sending the fee that the old system would have applied
        $this->postJson("/api/contracts/{$id}/return", [
            'odometer_in' => 1100,
            'period_rent_amount' => 5000,
            'late_fee_amount' => 2500,
            'excess_km_amount' => 0,
            'remaining_collected' => true,
            'remaining_payment_method' => 'cash',
        ])->assertOk();

        // الصفوف القديمة لا تحمل ختم الإقفال الجديد (total_locked_at).
        Contract::query()->whereKey($id)->update(['total_locked_at' => null]);

        $c = Contract::query()->findOrFail($id);
        $this->assertSame(7500, (int) $c->final_total);
        $this->assertSame(2500, (int) $c->late_fee_amount);

        $list = $this->getJson('/api/contracts/auto-late-corrections')->assertOk();
        $this->assertGreaterThanOrEqual(1, (int) $list->json('meta.count'));
        $this->assertTrue(collect($list->json('data'))->contains(fn ($r) => (int) $r['contract_id'] === $id));

        $this->postJson('/api/contracts/auto-late-corrections/apply', [
            'confirm' => 'تصحيح التأخير التلقائي',
            'surplus_action' => 'credit',
            'contract_ids' => [$id],
        ])->assertOk()
            ->assertJsonPath('data.applied.0.removed_auto_late_fee', 2500)
            ->assertJsonPath('data.applied.0.new_final_total', 5000);

        $fixed = Contract::query()->findOrFail($id);
        $this->assertSame(5000, (int) $fixed->final_total);
        $this->assertSame(0, (int) ($fixed->late_fee_amount ?? 0));
        $this->assertSame(5000, (int) $fixed->period_rent);

        $adj = JournalEntry::query()
            ->where('source', 'like', 'contract_close_income_adj:'.$id.':%')
            ->count();
        $this->assertGreaterThanOrEqual(1, $adj);

        $this->customer->refresh();
        // فائض 2500 رصيد دائن للعميل
        $this->assertGreaterThanOrEqual(2500, (int) ($this->customer->credit_balance ?? 0));
    }

    public function test_calendar_inflated_days_are_deflated(): void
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
            'balance_due_on' => '2026-12-15',
            'deposit_amount' => 0,
        ])->assertCreated();
        $id = (int) $res->json('data.id');
        $this->assertSame(ContractPricingService::DAY_BASIS_CALENDAR, Contract::query()->findOrFail($id)->rental_day_basis);

        Carbon::setTestNow('2026-12-05 10:00:00');
        $this->postJson("/api/contracts/{$id}/approve")->assertOk();
        $this->postJson("/api/contracts/{$id}/handover", ['odometer_out' => 1000])->assertOk();

        // Simulate OLD inflate: close as if late fee 0 but days expanded — write inflated values directly then correct
        Carbon::setTestNow('2026-12-08 12:00:00');
        $this->postJson("/api/contracts/{$id}/return", [
            'odometer_in' => 1300,
            'period_rent_amount' => 10000, // inflated 4*2500 style
            'late_fee_amount' => 0,
            'excess_km_amount' => 0,
            'remaining_collected' => true,
        ])->assertOk();

        // Manually mark inflated days like the old calendar path would have stored
        Contract::query()->whereKey($id)->update([
            'total_locked_at' => null,
            'approved_days' => 4,
            'period_rent' => 10000,
            'final_total' => 10000,
            'tagged_late_days' => 1,
        ]);

        $this->postJson("/api/contracts/{$id}/correct-auto-late", [
            'surplus_action' => 'credit',
        ])->assertOk();

        $fixed = Contract::query()->findOrFail($id);
        $this->assertSame(3, (int) $fixed->approved_days);
        $this->assertSame(7500, (int) $fixed->period_rent);
        $this->assertSame(7500, (int) $fixed->final_total);
    }

    public function test_non_matching_contract_is_skipped(): void
    {
        Carbon::setTestNow('2026-12-01 09:00:00');
        $res = $this->postJson('/api/contracts', [
            'customer_id' => $this->customer->id,
            'vehicle_id' => $this->vehicle->id,
            'starts_at' => '2026-12-01',
            'duration_days' => 2,
            'daily_rate' => 2500,
            'payment_amount' => 5000,
            'payment_method' => 'cash',
            'balance_due_on' => '2026-12-10',
            'deposit_amount' => 0,
        ])->assertCreated();
        $id = (int) $res->json('data.id');
        Carbon::setTestNow('2026-12-01 10:00:00');
        $this->postJson("/api/contracts/{$id}/approve")->assertOk();
        $this->postJson("/api/contracts/{$id}/handover", ['odometer_out' => 1000])->assertOk();
        Carbon::setTestNow('2026-12-03 10:00:00');
        $this->postJson("/api/contracts/{$id}/return", [
            'odometer_in' => 1100,
            'period_rent_amount' => 5000,
            'late_fee_amount' => 0,
            'excess_km_amount' => 0,
            'remaining_collected' => true,
        ])->assertOk();

        $this->postJson("/api/contracts/{$id}/correct-auto-late")->assertStatus(422);
    }

    public function test_new_closes_with_manual_late_fee_are_never_candidates(): void
    {
        $this->assertFalse(app(ContractAutoLateCloseCorrectionService::class)->needsCorrection(
            new Contract([
                'status' => 'completed', 'late_fee_amount' => 2500, 'frozen_daily_rate' => 2500,
                'tagged_late_days' => 1, 'total_locked_at' => now(),
                'planned_ends_at' => now()->subDay(), 'actual_ends_at' => now(),
            ])
        ));
    }
}
