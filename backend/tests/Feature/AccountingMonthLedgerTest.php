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
use App\Support\PermissionCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AccountingMonthLedgerTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        PermissionCatalog::ensureSeeded();
        app(AccountingService::class)->ensureChartOfAccounts();
        TenantSetting::query()->create([
            'center_name' => 'اختبار',
            'feature_flags' => [],
            'operational' => ['require_handover_signature' => false, 'block_expired_license' => false, 'block_expired_vehicle_docs' => false],
        ]);
        $admin = Role::query()->where('name', 'super_admin')->firstOrFail();
        Sanctum::actingAs(User::factory()->create(['role_id' => $admin->id, 'is_active' => true, 'name' => 'مدير الحسابات']));
    }

    public function test_month_ledger_breaks_down_money_and_records_lock_trail(): void
    {
        $customer = Customer::query()->create([
            'full_name' => 'عميل الشهر', 'phone' => '01000000001', 'birth_date' => '1990-01-01',
            'license_number' => 'L-9', 'license_expires_on' => now()->addYear()->toDateString(), 'status' => 'active',
        ]);
        $vehicle = Vehicle::query()->create([
            'code' => 'M-1', 'plate' => 'MON 1', 'brand' => 'تويوتا', 'model' => 'كورولا', 'year' => 2023,
            'category' => 'اقتصادي', 'fuel_type' => 'بنزين', 'odometer' => 5000, 'daily_rate' => 1000,
            'default_deposit' => 2000, 'is_active' => true,
        ]);

        $id = $this->postJson('/api/contracts', [
            'payment_amount' => 1,
            'payment_method' => 'cash',
            'customer_id' => $customer->id,
            'vehicle_id' => $vehicle->id,
            'starts_at' => now()->startOfDay()->toIso8601String(),
            'planned_ends_at' => now()->startOfDay()->addHours(20)->toIso8601String(),
            'daily_rate' => 1000,
            'deposit' => 2000,
        ])->assertCreated()->json('data.id');
        $this->postJson("/api/contracts/{$id}/approve")->assertOk();
        $this->postJson("/api/contracts/{$id}/deposit", ['method' => 'cash', 'receipt_number' => 'R-9'])->assertCreated();
        $this->postJson("/api/contracts/{$id}/handover", ['odometer_out' => 5000, 'signature_data' => 'sig-'.str_repeat('x', 40)])->assertOk();
        $this->postJson("/api/contracts/{$id}/return", ['odometer_in' => 5100, 'damage_fee' => 300, 'signature_data' => 'sig-'.str_repeat('x', 40)])->assertOk();
        $this->postJson("/api/contracts/{$id}/deposit/deduct", ['amount' => 300, 'reason' => 'خدش'])->assertOk();

        $this->postJson('/api/expenses', [
            'title' => 'غسيل', 'category' => 'تشغيل', 'amount' => 250,
            'spent_on' => now()->toDateString(), 'payment_method' => 'cash',
        ])->assertCreated();

        $year = (int) now()->format('Y');
        $month = (int) now()->format('n');
        $ledger = $this->getJson("/api/accounting/months/{$year}/{$month}")->assertOk()->json('data');

        $this->assertGreaterThan(0, $ledger['summary']['rent_revenue']);
        $this->assertSame(300, $ledger['summary']['fees_revenue']);
        $this->assertSame(250, $ledger['summary']['expenses']);
        $this->assertArrayNotHasKey('deposits_received', $ledger['summary']);
        $this->assertArrayNotHasKey('deposits', $ledger);
        $income = (int) $ledger['summary']['rent_revenue'] + 300;
        $collected = (int) $ledger['summary']['payments_in'];
        $this->assertSame(1, $collected); // دفعة الإنشاء فقط — خصم التأمين ليس نقداً
        $this->assertSame(max(0, $income - $collected), (int) $ledger['summary']['uncollected']);
        $this->assertSame(
            $collected - 250,
            $ledger['summary']['net_operating'],
        );

        $overview = $this->getJson('/api/accounting/overview')->assertOk()->json('data.months');
        $current = collect($overview)->first(
            fn (array $m) => (int) $m['year'] === $year && (int) $m['month'] === $month
        );
        $this->assertNotNull($current);
        $this->assertSame($ledger['summary']['rent_revenue'], $current['rent_revenue']);
        $this->assertSame($ledger['summary']['fees_revenue'], $current['fees_revenue']);
        $this->assertSame($ledger['summary']['expenses'], $current['expenses']);
        $this->assertSame($ledger['summary']['net_operating'], $current['net_operating']);

        $this->assertSame('عميل الشهر', $ledger['rents'][0]['customer']);
        $this->assertSame('أضرار', $ledger['fees'][0]['kind']);
        $this->assertSame([], $ledger['audit']);

        $this->postJson('/api/accounting/lock-month', compact('year', 'month'))->assertStatus(422);
        $this->postJson('/api/accounting/reopen-month', ['year' => $year, 'month' => $month, 'reason' => 'تصحيح قيد'])->assertStatus(422);

        $this->getJson("/api/contracts/{$id}")
            ->assertOk()
            ->assertJsonPath('data.number', fn ($n) => is_string($n) && $n !== '')
            ->assertJsonPath('data.ledger.deposit_held', 1700)
            ->assertJsonCount(2, 'data.inspections')
            ->assertJsonPath('data.payments', fn ($rows) => collect($rows)->contains(
                fn ($p) => ($p['method'] ?? '') === 'deposit' && ($p['link_type'] ?? '') === 'contract'
            ))
            ->assertJsonPath('data.payments', fn ($rows) => collect($rows)->every(
                fn ($p) => ($p['link_type'] ?? '') !== 'deposit'
            ));
    }

    public function test_invalid_month_is_rejected(): void
    {
        $this->getJson('/api/accounting/months/2026/13')->assertStatus(422);
    }

    public function test_month_ledger_shows_one_net_rent_row_after_top_up_and_reversal(): void
    {
        Carbon::setTestNow('2026-12-02 10:00:00');
        $customer = Customer::query()->create([
            'full_name' => 'عميل الصافي', 'phone' => '01000000021', 'birth_date' => '1990-01-01',
            'license_number' => 'L-21', 'license_expires_on' => now()->addYear()->toDateString(), 'status' => 'active',
        ]);
        $vehicle = Vehicle::query()->create([
            'code' => 'M-21', 'plate' => 'NET 21', 'brand' => 'كيا', 'model' => 'سبورتاج', 'year' => 2024,
            'category' => 'اقتصادي', 'fuel_type' => 'بنزين', 'odometer' => 1000, 'daily_rate' => 1000,
            'default_deposit' => 0, 'is_active' => true,
        ]);
        $id = $this->postJson('/api/contracts', [
            'payment_amount' => 1000,
            'payment_method' => 'cash',
            'customer_id' => $customer->id,
            'vehicle_id' => $vehicle->id,
            'starts_at' => '2026-12-02',
            'duration_days' => 2,
            'daily_rate' => 1000,
            'deposit_amount' => 0,
        ])->assertCreated()->json('data.id');
        $this->postJson("/api/contracts/{$id}/approve")->assertOk();
        $this->postJson("/api/contracts/{$id}/handover", ['odometer_out' => 1000])->assertOk();

        $contract = Contract::query()->findOrFail($id);
        $accounting = app(AccountingService::class);
        $recognized = $accounting->rentRecognizedNet($id, 2026, 12);
        $this->assertGreaterThan(0, $recognized);
        $accounting->postRentRecognition($contract, 2026, 12, $recognized + 800);
        $accounting->postRentRecognition($contract->fresh(), 2026, 12, $recognized);

        $ledger = $this->getJson('/api/accounting/months/2026/12')->assertOk()->json('data');
        $rows = collect($ledger['rents'])->where('contract_id', $id)->values();
        $this->assertCount(1, $rows);
        $this->assertSame($recognized, (int) $rows[0]['amount']);
        $this->assertGreaterThan(0, (int) $rows[0]['amount']);
        $this->assertSame(
            (int) collect($ledger['rents'])->sum('amount'),
            (int) $ledger['summary']['rent_revenue'],
        );
        Carbon::setTestNow();
    }

    public function test_return_override_becomes_the_amount_used_for_balance_and_month_rent(): void
    {
        Carbon::setTestNow('2026-12-01 09:00:00');
        $customer = Customer::query()->create([
            'full_name' => 'عميل التعديل', 'phone' => '01000000022', 'birth_date' => '1990-01-01',
            'license_number' => 'L-22', 'license_expires_on' => now()->addYear()->toDateString(), 'status' => 'active',
        ]);
        $vehicle = Vehicle::query()->create([
            'code' => 'M-22', 'plate' => 'NET 22', 'brand' => 'تويوتا', 'model' => 'كورولا', 'year' => 2023,
            'category' => 'اقتصادي', 'fuel_type' => 'بنزين', 'odometer' => 2000, 'daily_rate' => 2500,
            'default_deposit' => 0, 'is_active' => true,
        ]);
        $id = $this->postJson('/api/contracts', [
            'payment_amount' => 20000,
            'payment_method' => 'cash',
            'customer_id' => $customer->id,
            'vehicle_id' => $vehicle->id,
            'starts_at' => '2026-12-01',
            'duration_days' => 8,
            'daily_rate' => 2500,
            'deposit_amount' => 0,
        ])->assertCreated()->json('data.id');
        $this->postJson("/api/contracts/{$id}/approve")->assertOk();
        Carbon::setTestNow('2026-12-01 10:00:00');
        $this->postJson("/api/contracts/{$id}/handover", ['odometer_out' => 2000])->assertOk();

        Carbon::setTestNow('2026-12-09 10:00:00');
        $this->postJson("/api/contracts/{$id}/return", [
            'odometer_in' => 2400,
            'period_rent_amount' => 15000,
            'late_fee_amount' => 0,
            'excess_km_amount' => 0,
            'surplus_action' => 'credit',
        ])->assertOk();

        $contract = Contract::query()->findOrFail($id);
        $this->assertSame(15000, (int) $contract->period_rent);
        $this->assertSame(15000, (int) $contract->final_total);
        $this->assertSame(15000, app(ContractLedgerMath::class)->displayPeriodRent($contract));
        $this->assertSame(15000, app(AccountingService::class)->rentRecognizedNet($id, 2026, 12));
        $this->assertSame(0, app(ContractLedgerMath::class)->forContract($contract)['balance']);

        $ledger = $this->getJson('/api/accounting/months/2026/12')->assertOk()->json('data');
        $rows = collect($ledger['rents'])->where('contract_id', $id)->values();
        $this->assertCount(1, $rows);
        $this->assertSame(15000, (int) $rows[0]['amount']);

        $this->getJson("/api/contracts/{$id}")
            ->assertOk()
            ->assertJsonPath('data.display_period_rent', 15000)
            ->assertJsonPath('data.ledger.contract_total', 15000);
        Carbon::setTestNow();
    }
}
