<?php

namespace Tests\Feature;

use App\Models\Contract;
use App\Models\Customer;
use App\Models\Employee;
use App\Models\Expense;
use App\Models\InventoryItem;
use App\Models\JournalEntry;
use App\Models\OwnerMonthDue;
use App\Models\PayrollLine;
use App\Models\Permission;
use App\Models\PettyCashAccount;
use App\Models\PettyCashMovement;
use App\Models\Role;
use App\Models\TenantSetting;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\VehicleOwner;
use App\Models\VehicleProfitMonthSummary;
use App\Services\Accounting\AccountingService;
use App\Services\Accounting\ProfitabilityService;
use App\Services\Accounting\ProfitabilitySnapshotService;
use App\Services\Contracts\ContractLedgerMath;
use App\Services\Fleet\VehicleOwnerService;
use App\Support\PermissionCatalog;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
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

    private function activeContract(int $days = 4, int $paid = 1000): Contract
    {
        $customer = Customer::query()->create([
            'full_name' => 'عميل '.uniqid(), 'phone' => '010'.random_int(10000000, 99999999), 'birth_date' => '1990-01-01',
            'license_number' => 'LIC-'.uniqid(), 'license_expires_on' => now()->addYear()->toDateString(), 'status' => 'active',
        ]);
        $id = $this->postJson('/api/contracts', [
            'customer_id' => $customer->id, 'vehicle_id' => $this->vehicle->id,
            'starts_at' => now()->toIso8601String(), 'duration_days' => $days, 'daily_rate' => 1000, 'deposit' => 0,
            'payment_amount' => $paid, 'payment_method' => 'cash', 'balance_due_on' => now()->addDays(3)->toDateString(),
        ])->assertCreated()->json('data.id');
        $this->postJson("/api/contracts/{$id}/approve")->assertOk();
        $this->postJson("/api/contracts/{$id}/handover", ['odometer_out' => 20000])->assertOk();

        return Contract::query()->findOrFail($id);
    }

    public function test_extending_active_contract_realigns_rent_recognition_immediately(): void
    {
        $contract = $this->activeContract(4, 1000);
        $accounting = app(AccountingService::class);
        $recognized = fn () => (int) DB::table('journal_lines')
            ->join('journal_entries', 'journal_entries.id', '=', 'journal_lines.journal_entry_id')
            ->join('accounts', 'accounts.id', '=', 'journal_lines.account_id')
            ->where('accounts.code', '4000')->where('journal_entries.source', 'like', 'rent_recog%:'.$contract->id.':%')
            ->whereNull('journal_lines.deleted_at')->whereNull('journal_entries.deleted_at')
            ->selectRaw('COALESCE(SUM(journal_lines.credit),0) - COALESCE(SUM(journal_lines.debit),0) as v')->value('v');
        $this->assertSame(4000, $recognized());

        $res = $this->postJson("/api/contracts/{$contract->id}/extend", [
            'extension_days' => 2, 'period_rent' => 2000, 'payment_amount' => 2000, 'payment_method' => 'cash',
        ])->assertOk();

        $this->assertSame(6000, $recognized());
        $this->assertSame(0, $accounting->realignContractRentRecognition($contract->fresh()));
        $this->assertArrayHasKey('rounding_drift', json_decode((string) DB::table('audit_logs')
            ->where('action', 'extended')->where('record_id', $contract->id)->value('after'), true));
        $this->assertSame(6, (int) $res->json('data.approved_days'));
    }

    public function test_manual_payment_is_contract_only(): void
    {
        $contract = $this->activeContract();
        $this->postJson('/api/accounting/payments', [
            'amount' => 50, 'method' => 'cash', 'direction' => 'in',
            'link_type' => 'customer', 'link_id' => $contract->customer_id,
        ])->assertStatus(422);
    }

    public function test_correct_return_can_settle_the_surplus_it_creates(): void
    {
        $contract = $this->activeContract(2, 2000);
        $this->postJson("/api/contracts/{$contract->id}/return", [
            'odometer_in' => 20100, 'returned_at' => now()->addDays(2)->toIso8601String(),
            'excess_km_amount' => 500, 'remaining_collected' => true, 'remaining_payment_method' => 'cash',
        ])->assertOk();
        $customer = Customer::query()->findOrFail($contract->customer_id);
        $this->assertSame(0, (int) $customer->credit_balance);

        // بلا surplus_action: الفائض لا يُسوّى تلقائياً ويُسجَّل غير مُسوّى.
        $this->postJson("/api/contracts/{$contract->id}/correct-return", ['excess_km_amount' => 0])->assertOk();
        $this->assertSame(0, (int) $customer->fresh()->credit_balance);
        $log = DB::table('audit_logs')->where('action', 'return_corrected')->where('record_id', $contract->id)->first();
        $this->assertSame(500, json_decode((string) $log->after, true)['surplus_settlement']['unsettled_surplus']);

        $this->postJson("/api/contracts/{$contract->id}/correct-return", ['excess_km_amount' => 0, 'surplus_action' => 'credit'])->assertOk();
        $this->assertSame(500, (int) $customer->fresh()->credit_balance);

        // مرة ثانية: لا ائتمان مزدوج.
        $this->postJson("/api/contracts/{$contract->id}/correct-return", ['excess_km_amount' => 0, 'surplus_action' => 'credit'])->assertOk();
        $this->assertSame(500, (int) $customer->fresh()->credit_balance);
    }

    public function test_overview_exposes_real_contract_receivable_separately_from_monthly_gap(): void
    {
        $this->activeContract(4, 1000);

        $data = $this->getJson('/api/accounting/overview')->assertOk()->json('data');

        $this->assertSame(1, $data['contracts_receivable']['count']);
        $this->assertSame(3000, $data['contracts_receivable']['total']);
    }

    public function test_owner_reversal_and_purge_do_not_invent_entries_for_unjournaled_dues(): void
    {
        $owner = VehicleOwner::query()->create([
            'full_name' => 'مالك وهمي', 'phone' => '01099990000', 'national_id' => '29001010101012',
        ]);
        OwnerMonthDue::query()->create([
            'owner_id' => $owner->id, 'vehicle_id' => $this->vehicle->id, 'year_month' => '2026-09', 'amount' => 3000,
        ]);

        $result = app(VehicleOwnerService::class)->purgeAccrualLedger(null, null);

        $this->assertSame(1, $result['dues_cleared']);
        $this->assertSame(0, JournalEntry::query()->where('source', 'like', 'owner_accrual_purge:%')->count());
    }

    public function test_vehicle_tier_rates_follow_tenant_factors_when_not_stored(): void
    {
        $tenant = TenantSetting::query()->firstOrFail();
        $tenant->update(['operational' => [...($tenant->operational ?? []), 'showroom_half_monthly_factor' => 12, 'showroom_monthly_factor' => 20]]);

        $row = $this->getJson("/api/vehicles/{$this->vehicle->id}")->assertOk()->json('data');

        $this->assertSame(12000, (int) $row['half_monthly_rate']);
        $this->assertSame(20000, (int) $row['monthly_rate']);
    }

    public function test_inventory_receipt_by_transfer_credits_the_bank_account(): void
    {
        $item = InventoryItem::query()->create([
            'name' => 'زيت', 'code' => 'OIL-BANK', 'category' => 'زيوت', 'unit' => 'لتر', 'reorder_level' => 1,
        ]);
        $id = $this->postJson('/api/inventory/batches', [
            'inventory_item_id' => $item->id, 'quantity' => 2, 'unit_cost' => 150,
            'received_on' => now()->toDateString(), 'payment_method' => 'transfer',
        ])->assertCreated()->json('data.id');

        $entry = JournalEntry::query()->where('source', 'inventory_receipt:'.$id)->firstOrFail();
        $creditCode = DB::table('journal_lines')
            ->join('accounts', 'accounts.id', '=', 'journal_lines.account_id')
            ->where('journal_entry_id', $entry->id)->where('credit', '>', 0)->value('accounts.code');
        $this->assertSame('1100', $creditCode);
    }

    public function test_vehicle_dossier_revenue_uses_live_total_of_active_contracts(): void
    {
        $this->activeContract(4, 1000);

        $totals = $this->getJson("/api/vehicles/{$this->vehicle->id}/dossier")->assertOk()->json('data.totals');

        $this->assertSame(4000, (int) $totals['revenue_amount']);
    }
}
