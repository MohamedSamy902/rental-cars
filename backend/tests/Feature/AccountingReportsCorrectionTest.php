<?php

namespace Tests\Feature;

use App\Models\Contract;
use App\Models\Customer;
use App\Models\Employee;
use App\Models\Expense;
use App\Models\PayrollRun;
use App\Models\Role;
use App\Models\TenantSetting;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\WorkOrder;
use App\Services\Accounting\AccountingService;
use App\Services\Accounting\ProfitabilityService;
use App\Services\Contracts\ContractLedgerMath;
use App\Support\PermissionCatalog;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AccountingReportsCorrectionTest extends TestCase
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
            'center_name' => 'اختبار تصحيح الأرقام',
            'feature_flags' => [],
            'operational' => [],
        ]);
        $adminRole = Role::query()->where('name', 'super_admin')->firstOrFail();
        $this->admin = User::factory()->create([
            'role_id' => $adminRole->id,
            'is_active' => true,
        ]);
        Sanctum::actingAs($this->admin);

        $this->customer = Customer::query()->create([
            'full_name' => 'عميل تصحيح',
            'phone' => '01022223333',
            'birth_date' => '1990-01-01',
            'license_number' => 'LIC-FIX',
            'license_expires_on' => now()->addYears(2)->toDateString(),
            'status' => 'active',
        ]);
        $this->vehicle = Vehicle::query()->create([
            'code' => 'FIX-1',
            'plate' => 'ص ح ح 1',
            'brand' => 'كيا',
            'model' => 'سيراتو',
            'year' => 2024,
            'category' => 'اقتصادي',
            'fuel_type' => 'بنزين',
            'odometer' => 1000,
            'daily_rate' => 1200,
            'half_monthly_rate' => 18000,
            'monthly_rate' => 37000,
            'default_deposit' => 5000,
            'is_active' => true,
        ]);
    }

    public function test_outstanding_filter_uses_live_tier_rent_not_stale_period_rent(): void
    {
        $contract = $this->activeMonthlyContract(['period_rent' => 36000]);
        $live = app(ContractLedgerMath::class)->chargeTotal($contract);
        $this->assertSame(37000, $live);

        $list = $this->getJson('/api/contracts?tab=with_balance&per_page=100')->assertOk()->json();
        $ids = collect($list['data'])->pluck('id')->all();
        $this->assertContains($contract->id, $ids);
        $row = collect($list['data'])->firstWhere('id', $contract->id);
        $this->assertSame(37000, (int) ($row['ledger']['balance'] ?? 0));
        $this->assertGreaterThanOrEqual(1, (int) ($list['summary']['with_balance'] ?? 0));
    }

    public function test_expected_revenue_and_vehicle_dossier_use_live_rent(): void
    {
        $contract = $this->activeMonthlyContract(['period_rent' => null]);

        $this->getJson('/api/reports/summary')
            ->assertOk()
            ->assertJsonPath('data.expected_revenue_active', 37000);

        $dossier = $this->getJson('/api/vehicles/'.$this->vehicle->id.'/dossier')->assertOk()->json('data');
        $row = collect($dossier['contracts'])->firstWhere('id', $contract->id);
        $this->assertSame(37000, (int) ($row['display_period_rent'] ?? 0));
        $this->assertSame(37000, (int) ($row['charge_total'] ?? 0));
        $this->assertSame(37000, (int) ($dossier['totals']['revenue_amount'] ?? 0));

        $print = $this->getJson('/api/contracts/'.$contract->id.'/print')->assertOk()->json('data.contract');
        $this->assertSame(37000, (int) ($print['display_period_rent'] ?? 0));
        $this->assertSame(37000, (int) ($print['ledger']['contract_total'] ?? 0));
    }

    public function test_future_month_is_not_marked_overdue_and_customers_outstanding_is_separate(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-16 12:00:00', 'Africa/Cairo'));
        $this->activeMonthlyContract([
            'starts_at' => '2026-12-01 10:00:00',
            'planned_ends_at' => '2027-02-01 10:00:00',
            'approved_days' => 62,
            'period_rent' => null,
        ]);
        $this->artisan('accounting:sync-rent-recognition')->assertSuccessful();

        $overview = $this->getJson('/api/accounting/overview')->assertOk()->json('data');
        $this->assertGreaterThan(0, (int) ($overview['customers_outstanding'] ?? 0));

        $future = collect($overview['months'])->first(
            fn (array $m) => (int) $m['year'] === 2027 && (int) $m['month'] === 1
        );
        if ($future) {
            $this->assertTrue((bool) ($future['is_future'] ?? false));
            $this->assertSame(0, (int) ($future['uncollected'] ?? -1));
            $this->assertGreaterThanOrEqual(0, (int) ($future['month_gap'] ?? -1));
        }

        $ledger = $this->getJson('/api/accounting/months/2027/1')->assertOk()->json('data');
        $this->assertTrue((bool) ($ledger['is_future'] ?? false));
        $this->assertSame(0, (int) ($ledger['summary']['uncollected'] ?? -1));
        $this->assertSame(
            (int) $overview['customers_outstanding'],
            (int) ($ledger['summary']['customers_outstanding'] ?? -1),
        );
    }

    public function test_profitability_skips_work_order_maintenance_mirrors_and_shows_unallocated_expense(): void
    {
        $month = Carbon::parse('2026-11-01');
        WorkOrder::query()->create([
            'vehicle_id' => $this->vehicle->id,
            'status' => 'closed',
            'opened_on' => '2026-11-04',
            'closed_on' => '2026-11-04',
            'odometer' => 2000,
            'puts_in_maintenance' => false,
            'parts_cost' => 400,
            'labor_cost' => 100,
        ]);
        $orderId = (int) WorkOrder::query()->value('id');
        Expense::query()->create([
            'title' => 'مرآة صيانة',
            'category' => 'صيانة',
            'amount' => 500,
            'spent_on' => '2026-11-04',
            'payment_method' => 'cash',
            'vehicle_id' => $this->vehicle->id,
            'work_order_id' => $orderId,
        ]);
        Expense::query()->create([
            'title' => 'إيجار مكتب',
            'category' => 'تشغيل',
            'amount' => 200,
            'spent_on' => '2026-11-10',
            'payment_method' => 'cash',
            'vehicle_id' => null,
        ]);

        $snap = app(ProfitabilityService::class)->monthSnapshot($month);
        $this->assertSame(500, (int) $snap['maintenance']);
        $this->assertSame(200, (int) $snap['expenses']);
        $this->assertSame(200, (int) $snap['expenses_unallocated']);
        $this->assertSame(-700, (int) $snap['operating_profit']);
        $this->assertArrayHasKey('cash_net', $snap);
        $this->assertArrayHasKey('owners_paid', $snap);
    }

    public function test_payroll_cannot_be_approved_before_month_ends_and_preview_does_not_pay(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-16 12:00:00', 'Africa/Cairo'));
        Employee::query()->create([
            'name' => 'موظف مسير',
            'base_salary' => 5000,
            'status' => 'active',
        ]);
        $runId = $this->postJson('/api/payroll/draft', ['year' => 2026, 'month' => 12])
            ->assertCreated()
            ->json('data.id');

        $this->postJson("/api/payroll/{$runId}/approve")
            ->assertStatus(422);

        $this->artisan('payroll:preview-month-repair', ['--year' => 2026, '--month' => 12])
            ->assertSuccessful();
        $this->assertSame('draft', PayrollRun::query()->find($runId)?->status);
        $this->assertSame(0, (int) PayrollRun::query()->find($runId)?->lines()->sum('paid_amount'));
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function activeMonthlyContract(array $overrides = []): Contract
    {
        return Contract::query()->create(array_merge([
            'number' => 'CNT-FIX-'.uniqid(),
            'customer_id' => $this->customer->id,
            'vehicle_id' => $this->vehicle->id,
            'status' => 'active',
            'starts_at' => '2026-11-10 10:00:00',
            'planned_ends_at' => '2026-12-10 10:00:00',
            'approved_days' => 30,
            'rent_basis' => 'monthly',
            'frozen_daily_rate' => 1200,
            'frozen_half_monthly_rate' => 18000,
            'frozen_monthly_rate' => 37000,
            'frozen_agreed_deposit' => 5000,
            'period_rent' => 36000,
            'final_total' => null,
            'discount' => 0,
            'other_fees' => 0,
            'delivery_service_fee' => 0,
        ], $overrides));
    }
}
