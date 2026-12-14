<?php

namespace Tests\Feature;

use App\Models\Contract;
use App\Models\Customer;
use App\Models\Employee;
use App\Models\Expense;
use App\Models\InventoryItem;
use App\Models\PayrollLine;
use App\Models\Permission;
use App\Models\PettyCashAccount;
use App\Models\PettyCashMovement;
use App\Models\Role;
use App\Models\TenantSetting;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\VehicleProfitMonthSummary;
use App\Services\Accounting\AccountingService;
use App\Services\Accounting\ProfitabilityService;
use App\Services\Accounting\ProfitabilitySnapshotService;
use App\Services\Contracts\ContractLedgerMath;
use App\Support\PermissionCatalog;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * توحيد أرقام التقارير (مراجعة الحسابات): مرايا العهدة، اللقطات المشتقة، الإجماليات والصلاحيات.
 */
class ReportsAlignmentTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Vehicle $vehicle;

    private Employee $employee;

    private PettyCashAccount $account;

    protected function setUp(): void
    {
        parent::setUp();
        PermissionCatalog::ensureSeeded();
        TenantSetting::query()->create([
            'center_name' => 'اختبار',
            'feature_flags' => ['showroom' => true, 'petty_cash' => true, 'inventory' => true, 'hr' => true],
            'operational' => ['require_handover_signature' => false, 'require_return_signature' => false],
        ]);
        app(AccountingService::class)->ensureChartOfAccounts();

        $this->admin = User::factory()->create([
            'role_id' => Role::query()->where('name', 'super_admin')->value('id'),
            'is_active' => true,
        ]);
        Sanctum::actingAs($this->admin);

        $this->employee = Employee::query()->create(['name' => 'موظف تقارير', 'job_title' => 'فني', 'status' => 'active']);
        $this->admin->update(['employee_id' => $this->employee->id]);
        $this->account = PettyCashAccount::query()->create([
            'employee_id' => $this->employee->id, 'limit_amount' => 10000,
            'opening_balance' => 5000, 'balance' => 5000, 'is_active' => true,
        ]);
        PettyCashMovement::query()->create([
            'petty_cash_account_id' => $this->account->id, 'type' => 'topup', 'source_type' => 'manual_topup',
            'amount' => 5000, 'moved_on' => now()->subDays(3)->toDateString(), 'performed_by' => $this->admin->id,
        ]);
        $this->vehicle = Vehicle::query()->create([
            'code' => 'RPT-1', 'plate' => 'ر ب 111', 'brand' => 'كيا', 'model' => 'سبورتاج', 'year' => 2023,
            'category' => 'SUV', 'fuel_type' => 'بنزين', 'odometer' => 20000, 'daily_rate' => 1000,
            'default_deposit' => 0, 'is_active' => true,
        ]);
    }

    private function petty_work_order_line(int $price): int
    {
        return (int) $this->postJson('/api/work-orders', [
            'vehicle_id' => $this->vehicle->id, 'workshop' => 'ورشة', 'opened_on' => now()->toDateString(),
            'odometer' => 20100, 'puts_in_maintenance' => false, 'labor_cost' => 0,
            'next_service_on' => now()->addMonths(2)->toDateString(),
            'lines' => [[
                'description' => 'قطعة', 'part_source' => 'purchase', 'quantity' => 1, 'unit_price' => $price,
                'from_petty_cash' => true, 'petty_cash_employee_id' => $this->employee->id,
            ]],
        ])->assertCreated()->json('data.id');
    }

    private function petty_inventory_purchase(int $qty, int $unit): void
    {
        $item = InventoryItem::query()->create([
            'name' => 'فلتر', 'code' => 'FLT-'.$qty.$unit, 'category' => 'زيوت', 'unit' => 'قطعة', 'reorder_level' => 1,
        ]);
        $this->postJson('/api/inventory/batches', [
            'inventory_item_id' => $item->id, 'quantity' => $qty, 'unit_cost' => $unit,
            'received_on' => now()->toDateString(), 'from_petty_cash' => true,
            'petty_cash_employee_id' => $this->employee->id,
        ])->assertCreated();
    }

    public function test_profitability_counts_petty_work_order_parts_once(): void
    {
        $this->petty_work_order_line(250);

        $snap = app(ProfitabilityService::class)->computeMonthSnapshotLive(now()->startOfMonth());

        $this->assertSame(250, $snap['maintenance']);
        $this->assertSame(0, $snap['expenses']);
        $this->assertSame(-250, $snap['operating_profit']);
    }

    public function test_inventory_purchase_from_petty_cash_is_not_a_month_expense_until_used(): void
    {
        $this->petty_inventory_purchase(2, 100);

        $month = now();
        $ledger = $this->getJson("/api/accounting/months/{$month->year}/{$month->month}")->assertOk()->json('data');
        $this->assertSame(0, $ledger['summary']['expenses']);

        $overview = $this->getJson('/api/accounting/overview')->assertOk()->json('data.months');
        $card = collect($overview)->first(fn ($m) => $m['year'] === $month->year && $m['month'] === $month->month);
        $this->assertSame(0, $card['expenses']);

        $snap = app(ProfitabilityService::class)->computeMonthSnapshotLive(now()->startOfMonth());
        $this->assertSame(0, $snap['expenses']);

        // مصروف حقيقي من العهدة (ليس مرآة) يبقى مُعدّاً.
        $this->postJson('/api/expenses', [
            'title' => 'مصروف حقيقي', 'amount' => 90, 'spent_on' => now()->toDateString(), 'scope' => 'general',
            'from_petty_cash' => true, 'employee_id' => $this->employee->id,
        ])->assertCreated();
        $ledger = $this->getJson("/api/accounting/months/{$month->year}/{$month->month}")->assertOk()->json('data');
        $this->assertSame(90, $ledger['summary']['expenses']);
    }

    public function test_snapshot_fleet_total_equals_live_including_unattributed_expenses(): void
    {
        Expense::query()->create([
            'title' => 'مصروف عام', 'category' => 'تشغيل', 'amount' => 300, 'spent_on' => now()->toDateString(),
            'payment_method' => 'cash', 'recorded_by' => $this->admin->id,
        ]);
        $monthStart = now()->startOfMonth();
        $svc = app(ProfitabilitySnapshotService::class);
        $svc->rebuildMonth($monthStart);

        $live = app(ProfitabilityService::class)->computeMonthSnapshotLive($monthStart);
        $snap = $svc->tryMonthSnapshot($monthStart);

        $this->assertNotNull($snap);
        $this->assertSame($live['expenses'], $snap['expenses']);
        $this->assertSame($live['operating_profit'], $snap['operating_profit']);
        $this->assertSame([], $svc->diffAgainstLive($monthStart));
        $this->assertArrayNotHasKey(0, $snap['vehicles']);
    }

    public function test_legacy_snapshot_without_unattributed_row_is_not_served(): void
    {
        $monthStart = now()->startOfMonth();
        VehicleProfitMonthSummary::query()->create([
            'year' => (int) $monthStart->format('Y'), 'month' => (int) $monthStart->format('n'),
            'vehicle_id' => $this->vehicle->id, 'label' => 'x', 'revenue' => 1, 'maintenance' => 0,
            'expenses' => 0, 'operating_profit' => 1, 'built_at' => now(),
        ]);

        $this->assertNull(app(ProfitabilitySnapshotService::class)->tryMonthSnapshot($monthStart));
    }

    public function test_backdated_write_invalidates_that_months_snapshot(): void
    {
        $old = Carbon::now()->subMonths(5)->startOfMonth();
        app(ProfitabilitySnapshotService::class)->rebuildMonth($old);
        $this->assertGreaterThan(0, VehicleProfitMonthSummary::query()->where('year', $old->year)->where('month', $old->month)->count());

        Expense::query()->create([
            'title' => 'مصروف قديم', 'category' => 'تشغيل', 'amount' => 120,
            'spent_on' => $old->copy()->addDays(3)->toDateString(),
            'payment_method' => 'cash', 'recorded_by' => $this->admin->id,
        ]);

        $this->assertSame(0, VehicleProfitMonthSummary::query()->where('year', $old->year)->where('month', $old->month)->count());
    }

    public function test_cancelled_contract_has_no_phantom_balance_and_customer_totals_skip_it(): void
    {
        $customer = Customer::query()->create([
            'full_name' => 'عميل ملغي', 'phone' => '01022223333', 'birth_date' => '1990-01-01',
            'license_number' => 'LIC-RPT', 'license_expires_on' => now()->addYear()->toDateString(), 'status' => 'active',
        ]);
        $id = $this->postJson('/api/contracts', [
            'customer_id' => $customer->id, 'vehicle_id' => $this->vehicle->id,
            'starts_at' => now()->toIso8601String(), 'duration_days' => 3, 'daily_rate' => 500, 'deposit' => 0,
            'payment_amount' => 500, 'payment_method' => 'cash', 'balance_due_on' => now()->addDays(3)->toDateString(),
        ])->assertCreated()->json('data.id');
        $this->postJson("/api/contracts/{$id}/cancel", ['reason' => 'اختبار إلغاء'])->assertOk();

        $ledger = app(ContractLedgerMath::class)->forContract(Contract::query()->findOrFail($id));
        $this->assertSame(0, $ledger['total']);
        $this->assertSame(0, $ledger['balance']);

        $totals = app(ContractLedgerMath::class)->customerTotals($customer->id);
        $this->assertSame(['contracts_total' => 0, 'payments_in' => 0, 'open_receivable' => 0], $totals);

        $stmt = $this->getJson("/api/reports/customers/{$customer->id}/statement")->assertOk()->json('data');
        $this->assertSame(0, $stmt['open_receivable']);
    }

    public function test_customer_totals_do_not_offset_one_contracts_surplus_against_anothers_debt(): void
    {
        $customer = Customer::query()->create([
            'full_name' => 'عميل مقاصة', 'phone' => '01033334444', 'birth_date' => '1990-01-01',
            'license_number' => 'LIC-OFF', 'license_expires_on' => now()->addYear()->toDateString(), 'status' => 'active',
        ]);
        $mk = fn (int $days, int $paid, Vehicle $v) => $this->postJson('/api/contracts', [
            'customer_id' => $customer->id, 'vehicle_id' => $v->id,
            'starts_at' => now()->toIso8601String(), 'duration_days' => $days, 'daily_rate' => 1000, 'deposit' => 0,
            'payment_amount' => $paid, 'payment_method' => 'cash', 'balance_due_on' => now()->addDays(3)->toDateString(),
        ])->assertCreated();
        $second = Vehicle::query()->create([
            'code' => 'RPT-2', 'plate' => 'ر ب 222', 'brand' => 'هيونداي', 'model' => 'إلنترا', 'year' => 2023,
            'category' => 'سيدان', 'fuel_type' => 'بنزين', 'odometer' => 100, 'daily_rate' => 1000,
            'default_deposit' => 0, 'is_active' => true,
        ]);
        $mk(2, 2000, $this->vehicle);
        $mk(2, 500, $second);

        $totals = app(ContractLedgerMath::class)->customerTotals($customer->id);
        $this->assertSame(4000, $totals['contracts_total']);
        $this->assertSame(2500, $totals['payments_in']);
        $this->assertSame(1500, $totals['open_receivable']);
    }

    public function test_active_contract_with_live_balance_appears_in_with_balance_tab(): void
    {
        $customer = Customer::query()->create([
            'full_name' => 'عميل متبقي', 'phone' => '01044445555', 'birth_date' => '1990-01-01',
            'license_number' => 'LIC-WB', 'license_expires_on' => now()->addYear()->toDateString(), 'status' => 'active',
        ]);
        $id = $this->postJson('/api/contracts', [
            'customer_id' => $customer->id, 'vehicle_id' => $this->vehicle->id,
            'starts_at' => now()->toIso8601String(), 'duration_days' => 4, 'daily_rate' => 1000, 'deposit' => 0,
            'payment_amount' => 1000, 'payment_method' => 'cash', 'balance_due_on' => now()->addDays(3)->toDateString(),
        ])->assertCreated()->json('data.id');
        $this->postJson("/api/contracts/{$id}/approve")->assertOk();
        $this->postJson("/api/contracts/{$id}/handover", ['odometer_out' => 20000])->assertOk();

        $res = $this->getJson('/api/contracts?tab=with_balance')->assertOk();
        $ids = collect($res->json('data'))->pluck('id')->all();
        $this->assertContains($id, $ids);
        $this->assertSame(1, $res->json('summary.with_balance'));
    }

    public function test_customer_show_hides_money_without_finance_permissions(): void
    {
        $customer = Customer::query()->create([
            'full_name' => 'عميل خصوصية', 'phone' => '01055556666', 'birth_date' => '1990-01-01',
            'license_number' => 'LIC-PRV', 'license_expires_on' => now()->addYear()->toDateString(),
            'status' => 'active', 'credit_balance' => 700,
        ]);
        $role = Role::query()->where('name', 'ops_manager')->firstOrFail();
        $role->permissions()->sync(Permission::query()->where('key', 'customers.view')->pluck('id'));
        Sanctum::actingAs(User::factory()->create(['role_id' => $role->id, 'is_active' => true]));

        $data = $this->getJson("/api/customers/{$customer->id}")->assertOk()->json('data');
        $this->assertNull($data['accounts']);
        $this->assertSame([], $data['credit_ledger']);
        $this->assertArrayNotHasKey('credit_balance', $data);
    }

    public function test_customer_statement_requires_customers_view(): void
    {
        $customer = Customer::query()->create([
            'full_name' => 'عميل كشف', 'phone' => '01066667777', 'birth_date' => '1990-01-01',
            'license_number' => 'LIC-STM', 'license_expires_on' => now()->addYear()->toDateString(), 'status' => 'active',
        ]);
        $role = Role::query()->where('name', 'ops_manager')->firstOrFail();
        $role->permissions()->sync(Permission::query()->where('key', 'reports.view')->pluck('id'));
        Sanctum::actingAs(User::factory()->create(['role_id' => $role->id, 'is_active' => true]));

        $this->getJson("/api/reports/customers/{$customer->id}/statement")->assertStatus(403);
        $this->getJson('/api/reports/petty-cash-balances')->assertStatus(403);
        $this->getJson('/api/reports/summary')->assertOk();
    }

    public function test_month_ledger_masks_employee_names_without_salary_permission(): void
    {
        $role = Role::query()->where('name', 'ops_manager')->firstOrFail();
        $role->permissions()->sync(Permission::query()->where('key', 'accounting.view')->pluck('id'));
        $staff = Employee::query()->create(['name' => 'سري الاسم', 'base_salary' => 9000, 'status' => 'active']);
        $this->postJson('/api/salary-advances', [
            'employee_id' => $staff->id, 'amount' => 500, 'advanced_on' => now()->toDateString(),
        ])->assertCreated();

        Sanctum::actingAs(User::factory()->create(['role_id' => $role->id, 'is_active' => true]));
        $month = now();
        $data = $this->getJson("/api/accounting/months/{$month->year}/{$month->month}")->assertOk()->json('data');

        $this->assertSame(500, $data['summary']['salary_advances']);
        $this->assertSame('موظف', $data['salary_advances'][0]['employee']);
        $this->assertStringNotContainsString('سري الاسم', json_encode($data, JSON_UNESCAPED_UNICODE));
    }

    public function test_dashboard_cache_key_depends_on_permissions(): void
    {
        $a = User::factory()->create(['role_id' => Role::query()->where('name', 'viewer')->value('id'), 'is_active' => true]);
        $before = $a->permissionFingerprint();
        $a->directPermissions()->sync(Permission::query()->where('key', 'settings.update')->pluck('id'));
        $a->unsetRelation('directPermissions');

        $this->assertNotSame($before, $a->permissionFingerprint());
    }

    public function test_future_month_with_only_a_salary_advance_is_listed_on_accounts_cards(): void
    {
        $staff = Employee::query()->create(['name' => 'موظف مستقبل', 'base_salary' => 9000, 'status' => 'active']);
        $future = now()->addMonths(2)->startOfMonth()->addDays(5);
        $this->postJson('/api/salary-advances', [
            'employee_id' => $staff->id, 'amount' => 700, 'advanced_on' => $future->toDateString(),
        ])->assertCreated();

        $months = $this->getJson('/api/accounting/overview')->assertOk()->json('data.months');
        $card = collect($months)->first(fn ($m) => $m['year'] === $future->year && $m['month'] === $future->month);

        $this->assertNotNull($card);
        $this->assertSame(700, $card['salary_advances']);
    }

    public function test_expected_revenue_uses_contract_total_on_dashboard_and_reports(): void
    {
        $customer = Customer::query()->create([
            'full_name' => 'عميل متوقع', 'phone' => '01077778888', 'birth_date' => '1990-01-01',
            'license_number' => 'LIC-EXP', 'license_expires_on' => now()->addYear()->toDateString(), 'status' => 'active',
        ]);
        $id = $this->postJson('/api/contracts', [
            'customer_id' => $customer->id, 'vehicle_id' => $this->vehicle->id,
            'starts_at' => now()->toIso8601String(), 'duration_days' => 12, 'daily_rate' => 1000, 'deposit' => 0,
            'payment_amount' => 1000, 'payment_method' => 'cash', 'balance_due_on' => now()->addDays(3)->toDateString(),
        ])->assertCreated()->json('data.id');
        $this->postJson("/api/contracts/{$id}/approve")->assertOk();
        $this->postJson("/api/contracts/{$id}/handover", ['odometer_out' => 20000])->assertOk();

        $expected = app(ContractLedgerMath::class)->chargeTotal(Contract::query()->findOrFail($id));
        $this->assertSame($expected, $this->getJson('/api/reports/summary')->json('data.expected_revenue_active'));
        $this->assertSame($expected, $this->getJson('/api/dashboard')->json('kpis.expected_revenue'));
    }

    public function test_daily_cash_places_owner_and_payroll_payouts_on_their_actual_day(): void
    {
        $staff = Employee::query()->create(['name' => 'موظف يومي', 'base_salary' => 10000, 'status' => 'active']);
        $run = $this->postJson('/api/payroll/draft', ['year' => 2026, 'month' => 8])->assertCreated()->json('data');
        $this->postJson("/api/payroll/{$run['id']}/approve")->assertOk();
        $lineId = PayrollLine::query()->where('employee_id', $staff->id)->value('id');
        $this->postJson("/api/payroll/lines/{$lineId}/payout", ['amount' => 3000, 'paid_on' => now()->toDateString()])->assertOk();

        $today = $this->getJson('/api/accounting/daily-cash?date='.now()->toDateString())->assertOk()->json('data');
        $this->assertSame(3000, $today['totals']['out']);

        $eom = $this->getJson('/api/accounting/daily-cash?date=2026-08-31')->assertOk()->json('data');
        $this->assertSame(0, $eom['totals']['out']);
    }
}
