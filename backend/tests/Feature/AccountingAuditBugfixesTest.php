<?php

namespace Tests\Feature;

use App\Console\Commands\RemediatePayrollOwnerMonthAttributionCommand;
use App\Models\Account;
use App\Models\Contract;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Models\OwnerPayout;
use App\Models\Payment;
use App\Models\Role;
use App\Models\TenantSetting;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\WorkOrder;
use App\Services\Accounting\AccountingService;
use App\Services\Accounting\ProfitabilityService;
use App\Services\Accounting\ReportQueryService;
use App\Services\Contracts\ContractLedgerMath;
use App\Services\Dashboard\DashboardRevenueTrendService;
use App\Services\Dashboard\HomeDailyCashService;
use App\Support\PermissionCatalog;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use ReflectionMethod;
use Tests\TestCase;

class AccountingAuditBugfixesTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        PermissionCatalog::ensureSeeded();
        app(AccountingService::class)->ensureChartOfAccounts();
        TenantSetting::query()->create([
            'center_name' => 'اختبار إصلاحات',
            'feature_flags' => [],
            'operational' => [],
        ]);
        $adminRole = Role::query()->where('name', 'super_admin')->firstOrFail();
        $this->admin = User::factory()->create([
            'role_id' => $adminRole->id,
            'is_active' => true,
        ]);
        Sanctum::actingAs($this->admin);
    }

    public function test_open_charge_total_includes_operating_insurance(): void
    {
        $contract = new \App\Models\Contract([
            'status' => 'active',
            'final_total' => null,
            'period_rent' => null,
            'approved_days' => 10,
            'rent_basis' => 'daily',
            'frozen_daily_rate' => 500,
            'frozen_operating_insurance_fee' => 2000,
            'other_fees' => 100,
            'delivery_service_fee' => 50,
            'discount' => 0,
            'prepaid_excess_km_amount' => 0,
            'excess_km_amount' => 0,
            'damage_fee' => 0,
        ]);

        $total = app(ContractLedgerMath::class)->chargeTotal($contract);
        $this->assertSame(5000 + 2000 + 100 + 50, $total);
    }

    public function test_daily_cash_totals_ignore_display_limit(): void
    {
        $day = now()->toDateString();
        for ($i = 0; $i < 45; $i++) {
            Payment::query()->create([
                'amount' => 100,
                'paid_at' => $day.' 12:00:00',
                'method' => 'cash',
                'direction' => 'in',
                'reference' => 'LIM-'.$i,
                'link_type' => 'contract',
                'link_id' => 1,
            ]);
        }

        $payload = app(HomeDailyCashService::class)->forUser($this->admin, now(), HomeDailyCashService::LIMIT);
        $this->assertSame(4500, $payload['totals']['in']);
        $this->assertSame(45, $payload['totals']['count']);
        $this->assertCount(HomeDailyCashService::LIMIT, $payload['entries']);
    }

    public function test_payment_method_balances_exclude_deposit_and_credit_memos(): void
    {
        Payment::query()->create([
            'amount' => 800,
            'paid_at' => now(),
            'method' => 'cash',
            'direction' => 'in',
            'reference' => 'CASH-1',
            'link_type' => 'contract',
            'link_id' => 1,
        ]);
        Payment::query()->create([
            'amount' => 500,
            'paid_at' => now(),
            'method' => 'deposit',
            'direction' => 'in',
            'reference' => 'DEP-1',
            'link_type' => 'contract',
            'link_id' => 1,
        ]);
        Payment::query()->create([
            'amount' => 300,
            'paid_at' => now(),
            'method' => 'credit',
            'direction' => 'in',
            'reference' => 'CR-1',
            'link_type' => 'contract',
            'link_id' => 1,
        ]);

        $rows = app(ReportQueryService::class)->paymentMethodBalances();
        $cash = collect($rows)->firstWhere('method', 'cash');
        $deposit = collect($rows)->firstWhere('method', 'deposit');
        $credit = collect($rows)->firstWhere('method', 'credit');

        $this->assertSame(800, (int) ($cash['in'] ?? 0));
        $this->assertTrue($deposit === null || (int) $deposit['in'] === 0);
        $this->assertTrue($credit === null || (int) $credit['in'] === 0);
    }

    public function test_profitability_uses_received_money_net_of_refunds_and_attributes_wo_once(): void
    {
        $vehicle = Vehicle::query()->create([
            'code' => 'AUD-1', 'plate' => 'AUD 1', 'brand' => 'هيونداي', 'model' => 'إلينترا',
            'year' => 2022, 'category' => 'اقتصادي', 'fuel_type' => 'بنزين',
            'odometer' => 1000, 'daily_rate' => 500, 'default_deposit' => 1000, 'is_active' => true,
        ]);
        $customer = \App\Models\Customer::query()->create([
            'full_name' => 'عميل ربحية', 'phone' => '01000003333', 'national_id' => '29001010100033',
            'birth_date' => '1990-01-01', 'license_number' => 'LIC-AUD-1', 'license_expires_on' => '2030-01-01',
        ]);
        $contract = Contract::query()->create([
            'number' => 'CNT-AUD-1', 'customer_id' => $customer->id, 'vehicle_id' => $vehicle->id,
            'status' => 'completed', 'starts_at' => '2026-11-02 10:00:00', 'planned_ends_at' => '2026-11-22 10:00:00',
            'actual_ends_at' => '2026-11-22 10:00:00', 'period_rent' => 10000, 'approved_days' => 20,
            'frozen_daily_rate' => 500, 'final_total' => 10000,
        ]);

        // مستحق 10000، المستلم 6000 فقط ثم مردود 1000 → المستلم صافياً 5000.
        Payment::query()->create([
            'amount' => 6000, 'paid_at' => '2026-11-05 10:00:00', 'method' => 'cash', 'direction' => 'in',
            'reference' => 'AUD-IN', 'link_type' => 'contract', 'link_id' => $contract->id,
        ]);
        Payment::query()->create([
            'amount' => 1000, 'paid_at' => '2026-11-20 10:00:00', 'method' => 'cash', 'direction' => 'out',
            'reference' => 'AUD-REF', 'link_type' => 'contract', 'link_id' => $contract->id,
        ]);
        // تأمين نقدي لا يدخل الإيراد.
        Payment::query()->create([
            'amount' => 2000, 'paid_at' => '2026-11-05 11:00:00', 'method' => 'deposit', 'direction' => 'in',
            'reference' => 'AUD-DEP', 'link_type' => 'deposit', 'link_id' => 1,
        ]);

        WorkOrder::query()->create([
            'vehicle_id' => $vehicle->id,
            'status' => 'closed',
            'opened_on' => '2026-10-20',
            'closed_on' => '2026-11-05',
            'odometer' => 12000,
            'puts_in_maintenance' => false,
            'parts_cost' => 400,
            'labor_cost' => 100,
        ]);

        $novSnap = app(ProfitabilityService::class)->computeMonthSnapshotLive(Carbon::parse('2026-11-01'));
        $octSnap = app(ProfitabilityService::class)->computeMonthSnapshotLive(Carbon::parse('2026-10-01'));

        $this->assertSame(5000, $novSnap['revenue']);
        $this->assertSame(500, $novSnap['maintenance']);
        $this->assertSame(4500, $novSnap['operating_profit']);
        $this->assertSame(0, $octSnap['maintenance']);
    }

    public function test_remediate_detects_incoherent_owner_attribution(): void
    {
        $cmd = app(RemediatePayrollOwnerMonthAttributionCommand::class);
        $method = new ReflectionMethod($cmd, 'ownerAttributionIncoherent');
        $method->setAccessible(true);

        Carbon::setTestNow(Carbon::parse('2026-12-05 12:00:00', 'Africa/Cairo'));
        $earned = ['2026-10' => 10000, '2026-11' => 10000];

        $payouts = collect([
            new OwnerPayout(['for_month' => '2026-12', 'kind' => 'draw', 'amount' => 5000]),
        ]);
        $this->assertTrue($method->invoke($cmd, $payouts, $earned));

        // Over-attributed to older month while newer stays open.
        $overOld = collect([
            new OwnerPayout(['for_month' => '2026-10', 'kind' => 'settlement', 'amount' => 20000]),
        ]);
        $this->assertTrue($method->invoke($cmd, $overOld, $earned));

        $coherent = collect([
            new OwnerPayout(['for_month' => '2026-10', 'kind' => 'settlement', 'amount' => 3000]),
        ]);
        $this->assertFalse($method->invoke($cmd, $coherent, ['2026-10' => 10000]));
        Carbon::setTestNow();
    }

    public function test_salary_advances_reduce_net_operating_and_appear_in_daily_cash(): void
    {
        $employee = \App\Models\Employee::query()->create([
            'name' => 'موظف سلفة',
            'base_salary' => 10000,
            'status' => 'active',
        ]);
        \App\Models\SalaryAdvance::query()->create([
            'employee_id' => $employee->id,
            'amount' => 2000,
            'advanced_on' => now()->toDateString(),
            'method' => 'cash',
        ]);

        $year = (int) now()->format('Y');
        $month = (int) now()->format('n');
        $overview = $this->getJson('/api/accounting/overview')->assertOk()->json('data.months');
        $current = collect($overview)->first(
            fn (array $m) => (int) $m['year'] === $year && (int) $m['month'] === $month
        );
        $this->assertNotNull($current);
        $this->assertSame(2000, (int) ($current['salary_advances'] ?? 0));
        $this->assertSame(
            (int) ($current['net_collected'] ?? 0)
            - (int) ($current['expenses'] ?? 0)
            - (int) ($current['payroll_paid'] ?? 0)
            - (int) ($current['owners_paid'] ?? 0)
            - 2000,
            (int) $current['net_operating'],
        );

        $daily = app(HomeDailyCashService::class)->forUser($this->admin, now());
        $this->assertSame(2000, $daily['totals']['out']);
        $this->assertTrue(collect($daily['entries'])->contains(fn ($e) => ($e['source'] ?? '') === 'salary_advance'));
    }

    public function test_owner_overdue_follows_open_dues_not_draws(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-05 12:00:00', 'Africa/Cairo'));
        $owner = \App\Models\VehicleOwner::query()->create([
            'full_name' => 'مالك متأخر',
            'phone' => '01099998888',
        ]);
        Vehicle::query()->create([
            'code' => 'OV-1', 'plate' => 'OV 1', 'brand' => 'كيا', 'model' => 'سيراتو',
            'year' => 2021, 'category' => 'اقتصادي', 'fuel_type' => 'بنزين',
            'odometer' => 1000, 'daily_rate' => 700, 'default_deposit' => 1000, 'is_active' => true,
            'owner_id' => $owner->id, 'owner_monthly_amount' => 10000,
            'owner_since' => '2026-11-01',
            'owner_agreement_starts_on' => '2026-11-01',
            'owner_agreement_ends_on' => '2027-11-01',
        ]);
        // Draw only on current month — prior November still fully open.
        OwnerPayout::query()->create([
            'owner_id' => $owner->id,
            'amount' => 5000,
            'paid_on' => '2026-12-31',
            'for_month' => '2026-12',
            'kind' => 'draw',
            'payment_method' => 'cash',
        ]);
        $balance = app(\App\Services\Fleet\VehicleOwnerService::class)->balance($owner);
        $this->assertSame(10000, (int) $balance['overdue']);
        Carbon::setTestNow();
    }

    public function test_income_statement_excludes_legacy_owner_accrual_from_operating_net(): void
    {
        $expenseOwner = Account::query()->where('code', '5200')->firstOrFail();
        $payable = Account::query()->where('code', '2100')->firstOrFail();
        $cash = Account::query()->where('code', '1000')->firstOrFail();
        $income = Account::query()->where('code', '4000')->firstOrFail();

        $rent = JournalEntry::query()->create([
            'entry_date' => now()->toDateString(),
            'narration' => 'إيجار',
            'source' => 'test_rent_acc',
        ]);
        JournalLine::query()->create([
            'journal_entry_id' => $rent->id, 'account_id' => $cash->id, 'debit' => 30000, 'credit' => 0,
        ]);
        JournalLine::query()->create([
            'journal_entry_id' => $rent->id, 'account_id' => $income->id, 'debit' => 0, 'credit' => 30000,
        ]);

        $accrual = JournalEntry::query()->create([
            'entry_date' => now()->toDateString(),
            'narration' => 'استحقاق إرث',
            'source' => 'owner_accrual:99:2026-11',
        ]);
        JournalLine::query()->create([
            'journal_entry_id' => $accrual->id, 'account_id' => $expenseOwner->id, 'debit' => 10000, 'credit' => 0,
        ]);
        JournalLine::query()->create([
            'journal_entry_id' => $accrual->id, 'account_id' => $payable->id, 'debit' => 0, 'credit' => 10000,
        ]);

        $payout = JournalEntry::query()->create([
            'entry_date' => now()->toDateString(),
            'narration' => 'صرف مالك',
            'source' => 'owner_payout:1',
        ]);
        JournalLine::query()->create([
            'journal_entry_id' => $payout->id, 'account_id' => $expenseOwner->id, 'debit' => 10000, 'credit' => 0,
        ]);
        JournalLine::query()->create([
            'journal_entry_id' => $payout->id, 'account_id' => $cash->id, 'debit' => 0, 'credit' => 10000,
        ]);

        $res = $this->getJson('/api/reports/income-statement')->assertOk()->json('data');
        $this->assertSame(10000, (int) $res['expense_total']);
        $this->assertSame(10000, (int) $res['owner_accrual_total']);
        $this->assertSame(20000, (int) $res['net']);
    }

    public function test_dashboard_revenue_trend_counts_only_received_money(): void
    {
        $today = now()->toDateString();
        Payment::query()->create([
            'amount' => 1500, 'paid_at' => $today.' 10:00:00', 'method' => 'cash', 'direction' => 'in',
            'reference' => 'TR-IN', 'link_type' => 'contract', 'link_id' => 1,
        ]);
        // تأمين نقدي ومذكرة رصيد لا يدخلان الإيراد.
        Payment::query()->create([
            'amount' => 900, 'paid_at' => $today.' 11:00:00', 'method' => 'deposit', 'direction' => 'in',
            'reference' => 'TR-DEP', 'link_type' => 'deposit', 'link_id' => 1,
        ]);
        // إيراد مستحق لم يُستلم (قيد بلا دفعة) لا يدخل الرسم.
        $income = Account::query()->where('code', '4000')->firstOrFail();
        $ar = Account::query()->where('code', '1200')->firstOrFail();
        $entry = JournalEntry::query()->create([
            'entry_date' => $today, 'narration' => 'مستحق لم يُستلم', 'source' => 'trend-accrued-'.uniqid(),
        ]);
        JournalLine::query()->create(['journal_entry_id' => $entry->id, 'account_id' => $ar->id, 'debit' => 8000, 'credit' => 0]);
        JournalLine::query()->create(['journal_entry_id' => $entry->id, 'account_id' => $income->id, 'debit' => 0, 'credit' => 8000]);

        $series = app(DashboardRevenueTrendService::class)->series(now());
        $this->assertCount(7, $series['week']);
        $this->assertSame(1500, (int) collect($series['week'])->sum('value'));

        $dash = $this->getJson('/api/dashboard')->assertOk()->json();
        $this->assertSame(1500, (int) collect($dash['revenue_trend']['week'])->sum('value'));
    }

    public function test_dashboard_revenue_trend_handles_refund_only_day(): void
    {
        Payment::query()->create([
            'amount' => 700, 'paid_at' => now()->toDateString().' 12:00:00', 'method' => 'cash', 'direction' => 'out',
            'reference' => 'TR-REF', 'link_type' => 'contract', 'link_id' => 1,
        ]);

        $series = app(DashboardRevenueTrendService::class)->series(now());
        $this->assertSame(-700, (int) collect($series['week'])->sum('value'));
        $this->getJson('/api/dashboard')->assertOk();
    }

    public function test_expenses_enter_month_while_deposit_and_violations_stay_out_of_net(): void
    {
        $today = now()->toDateString();
        $year = (int) now()->format('Y');
        $month = (int) now()->format('n');

        \App\Models\Expense::query()->create([
            'title' => 'مصروف تشغيل اختبار',
            'category' => 'تشغيل',
            'amount' => 1200,
            'spent_on' => $today,
            'payment_method' => 'cash',
            'from_petty_cash' => false,
        ]);

        // Stock usage has no Expense row — counted via inventory_usage journals only.
        $maint = Account::query()->where('code', '5300')->firstOrFail();
        $inv = Account::query()->where('code', '1400')->firstOrFail();
        $usage = JournalEntry::query()->create([
            'entry_date' => $today,
            'narration' => 'صرف مخزون',
            'source' => 'inventory_usage:wol:audit-'.uniqid(),
        ]);
        JournalLine::query()->create([
            'journal_entry_id' => $usage->id, 'account_id' => $maint->id, 'debit' => 400, 'credit' => 0,
        ]);
        JournalLine::query()->create([
            'journal_entry_id' => $usage->id, 'account_id' => $inv->id, 'debit' => 0, 'credit' => 400,
        ]);

        // WO petty journal must NOT double-count when an Expense mirror already exists.
        \App\Models\Expense::query()->create([
            'title' => 'مرآة صرف أمر شغل',
            'category' => 'صيانة',
            'amount' => 250,
            'spent_on' => $today,
            'payment_method' => 'petty_cash',
            'from_petty_cash' => true,
        ]);
        $cash = Account::query()->where('code', '1000')->firstOrFail();
        $wol = JournalEntry::query()->create([
            'entry_date' => $today,
            'narration' => 'صيانة أمر شغل',
            'source' => 'custody_spend:wol:audit-'.uniqid(),
        ]);
        JournalLine::query()->create([
            'journal_entry_id' => $wol->id, 'account_id' => $maint->id, 'debit' => 250, 'credit' => 0,
        ]);
        JournalLine::query()->create([
            'journal_entry_id' => $wol->id, 'account_id' => $cash->id, 'debit' => 0, 'credit' => 250,
        ]);

        Payment::query()->create([
            'amount' => 5000,
            'paid_at' => $today.' 10:00:00',
            'method' => 'cash',
            'direction' => 'in',
            'reference' => 'CASH-EXP',
            'link_type' => 'contract',
            'link_id' => 1,
        ]);
        Payment::query()->create([
            'amount' => 3000,
            'paid_at' => $today.' 11:00:00',
            'method' => 'deposit',
            'direction' => 'in',
            'reference' => 'DEP-OUT',
            'link_type' => 'deposit',
            'link_id' => 1,
        ]);

        $vehicle = Vehicle::query()->create([
            'code' => 'VX-1', 'plate' => 'VX 1', 'brand' => 'نيسان', 'model' => 'صني',
            'year' => 2020, 'category' => 'اقتصادي', 'fuel_type' => 'بنزين',
            'odometer' => 1000, 'daily_rate' => 400, 'default_deposit' => 1000, 'is_active' => true,
        ]);
        \App\Models\Violation::query()->create([
            'vehicle_id' => $vehicle->id,
            'amount' => 8888,
            'occurred_at' => $today.' 12:00:00',
            'status' => 'open',
            'notes' => 'مخالفة متابعة فقط',
        ]);

        $ledger = app(\App\Services\Accounting\MonthLedgerService::class)->build($year, $month);
        $summary = $ledger['summary'];

        // 1200 expense + 400 inventory_usage + 250 WO mirror (wol journal ignored) = 1850
        $this->assertSame(1850, (int) $summary['expenses']);
        $this->assertSame(5000, (int) $summary['payments_in']);
        $this->assertSame(8888, (int) $summary['violations_tracked']);
        $this->assertSame(
            (int) $summary['net_collected']
            - (int) $summary['expenses']
            - (int) $summary['payroll_paid']
            - (int) ($summary['salary_advances'] ?? 0)
            - (int) $summary['owners_paid'],
            (int) $summary['net_operating'],
        );
        $this->assertSame(
            (int) $summary['net_collected'] - 1850,
            (int) $summary['net_operating'],
        );
    }

    public function test_owner_accrual_net_handles_credit_heavy_lines(): void
    {
        $expense = Account::query()->where('code', '5200')->firstOrFail();
        $payable = Account::query()->where('code', '2100')->firstOrFail();
        $entry = JournalEntry::query()->create([
            'entry_date' => now()->toDateString(),
            'narration' => 'عكس استحقاق',
            'source' => 'owner_accrual:99:2026-10',
        ]);
        JournalLine::query()->create([
            'journal_entry_id' => $entry->id, 'account_id' => $payable->id, 'debit' => 4000, 'credit' => 0,
        ]);
        JournalLine::query()->create([
            'journal_entry_id' => $entry->id, 'account_id' => $expense->id, 'debit' => 0, 'credit' => 4000,
        ]);
        $accrual = JournalEntry::query()->create([
            'entry_date' => now()->toDateString(),
            'narration' => 'استحقاق',
            'source' => 'owner_accrual:99:2026-11',
        ]);
        JournalLine::query()->create([
            'journal_entry_id' => $accrual->id, 'account_id' => $expense->id, 'debit' => 1500, 'credit' => 0,
        ]);
        JournalLine::query()->create([
            'journal_entry_id' => $accrual->id, 'account_id' => $payable->id, 'debit' => 0, 'credit' => 1500,
        ]);

        $this->assertSame(1500 - 4000, app(AccountingService::class)->ownerAccrualExpenseNet());
    }

    public function test_income_statement_reports_unreceived_rent_as_receivables(): void
    {
        $income = Account::query()->where('code', '4000')->firstOrFail();
        $ar = Account::query()->where('code', '1200')->firstOrFail();
        $cash = Account::query()->where('code', '1000')->firstOrFail();
        $day = now()->toDateString();

        $rent = JournalEntry::query()->create(['entry_date' => $day, 'narration' => 'إيجار', 'source' => 'rent_recog:1:'.now()->format('Y-m')]);
        JournalLine::query()->create(['journal_entry_id' => $rent->id, 'account_id' => $ar->id, 'debit' => 5000, 'credit' => 0]);
        JournalLine::query()->create(['journal_entry_id' => $rent->id, 'account_id' => $income->id, 'debit' => 0, 'credit' => 5000]);
        $pay = JournalEntry::query()->create(['entry_date' => $day, 'narration' => 'قبض', 'source' => 'payment:1']);
        JournalLine::query()->create(['journal_entry_id' => $pay->id, 'account_id' => $cash->id, 'debit' => 3000, 'credit' => 0]);
        JournalLine::query()->create(['journal_entry_id' => $pay->id, 'account_id' => $ar->id, 'debit' => 0, 'credit' => 3000]);

        $res = $this->getJson('/api/reports/income-statement')->assertOk()->json('data');
        $this->assertSame(5000, (int) $res['income_total']);
        $this->assertSame(2000, (int) $res['receivables_outstanding']);
    }

    public function test_income_statement_after_accrual_purge_counts_only_cash_payouts(): void
    {
        $expense = Account::query()->where('code', '5200')->firstOrFail();
        $payable = Account::query()->where('code', '2100')->firstOrFail();
        $cash = Account::query()->where('code', '1000')->firstOrFail();
        $day = now()->toDateString();

        $mk = function (string $source, int $account, int $debit, int $credit) use ($day) {
            $entry = JournalEntry::query()->create(['entry_date' => $day, 'narration' => $source, 'source' => $source]);
            JournalLine::query()->create(['journal_entry_id' => $entry->id, 'account_id' => $account, 'debit' => $debit, 'credit' => $credit]);

            return $entry;
        };

        // استحقاق قديم 10000 ثم عكسه بأمر التنظيف، ثم صرف نقدي فعلي 4000.
        $mk('owner_accrual:7:2026-10', $expense->id, 10000, 0);
        $mk('owner_accrual:7:2026-10:p', $payable->id, 0, 10000);
        $mk('owner_accrual_purge:1:2026-10', $expense->id, 0, 10000);
        $mk('owner_accrual_purge:1:2026-10:p', $payable->id, 10000, 0);
        $mk('owner_payout:1', $expense->id, 4000, 0);
        $mk('owner_payout:1:c', $cash->id, 0, 4000);

        $res = $this->getJson('/api/reports/income-statement')->assertOk()->json('data');

        $expenseRow = collect($res['expenses'])->firstWhere('code', '5200');
        $this->assertSame(4000, (int) ($expenseRow['amount'] ?? 0));
        $this->assertSame(4000, (int) $res['expense_total']);
        $this->assertSame(0, (int) $res['owner_accrual_total']);
    }
}
