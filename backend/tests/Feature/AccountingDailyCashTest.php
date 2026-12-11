<?php

namespace Tests\Feature;

use App\Models\Expense;
use App\Models\OwnerPayout;
use App\Models\Payment;
use App\Models\Role;
use App\Models\TenantSetting;
use App\Models\User;
use App\Models\VehicleOwner;
use App\Services\Accounting\AccountingService;
use App\Support\PermissionCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AccountingDailyCashTest extends TestCase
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
            'operational' => [],
        ]);
        $admin = Role::query()->where('name', 'super_admin')->firstOrFail();
        Sanctum::actingAs(User::factory()->create([
            'role_id' => $admin->id,
            'is_active' => true,
        ]));
    }

    public function test_daily_cash_defaults_to_today_and_lists_money_moves(): void
    {
        Payment::query()->create([
            'amount' => 900,
            'paid_at' => now(),
            'method' => 'نقدي',
            'direction' => 'in',
            'reference' => 'DAY-IN',
            'link_type' => 'contract',
            'link_id' => 1,
        ]);
        Expense::query()->create([
            'title' => 'زيوت',
            'category' => 'صيانة',
            'amount' => 150,
            'spent_on' => now()->toDateString(),
            'payment_method' => 'نقدي',
            'from_petty_cash' => false,
        ]);
        Expense::query()->create([
            'title' => 'أمس',
            'category' => 'تشغيل',
            'amount' => 40,
            'spent_on' => now()->subDay()->toDateString(),
            'payment_method' => 'نقدي',
            'from_petty_cash' => false,
        ]);

        $today = $this->getJson('/api/accounting/daily-cash')->assertOk()->json('data');
        $this->assertSame(now()->toDateString(), $today['date']);
        $this->assertSame(900, $today['totals']['in']);
        $this->assertSame(150, $today['totals']['out']);
        $this->assertSame(2, $today['totals']['count']);

        $yesterday = $this->getJson('/api/accounting/daily-cash?date='.now()->subDay()->toDateString())
            ->assertOk()
            ->json('data');
        $this->assertSame(1, $yesterday['totals']['count']);
        $this->assertSame(40, $yesterday['totals']['out']);
    }

    public function test_overview_net_operating_deducts_owner_payouts(): void
    {
        $owner = VehicleOwner::query()->create([
            'full_name' => 'مالك صافي',
            'phone' => '01070070070',
        ]);
        OwnerPayout::query()->create([
            'owner_id' => $owner->id,
            'amount' => 15000,
            'paid_on' => now()->toDateString(),
            'payment_method' => 'cash',
            'notes' => 'صرف نوفمبر',
        ]);
        Expense::query()->create([
            'title' => 'صيانة بسيطة',
            'category' => 'تشغيل',
            'amount' => 500,
            'spent_on' => now()->toDateString(),
            'payment_method' => 'نقدي',
            'from_petty_cash' => false,
        ]);

        $year = (int) now()->format('Y');
        $month = (int) now()->format('n');
        $overview = $this->getJson('/api/accounting/overview')->assertOk()->json('data.months');
        $current = collect($overview)->first(
            fn (array $m) => (int) $m['year'] === $year && (int) $m['month'] === $month
        );
        $this->assertNotNull($current);
        $this->assertSame(15000, (int) $current['owners_paid']);
        $this->assertSame(500, (int) $current['expenses']);
        $income = (int) $current['rent_revenue'] + (int) ($current['fees_revenue'] ?? 0);
        $collected = (int) ($current['payments_in'] ?? 0);
        $this->assertSame(max(0, $income - $collected), (int) ($current['uncollected'] ?? -1));
        $this->assertSame(
            $collected
            - (int) $current['expenses']
            - (int) ($current['payroll_paid'] ?? 0)
            - (int) $current['owners_paid']
            - (int) ($current['salary_advances'] ?? 0),
            (int) $current['net_operating'],
        );

        $ledger = $this->getJson("/api/accounting/months/{$year}/{$month}")->assertOk()->json('data');
        $this->assertSame(15000, (int) $ledger['summary']['owners_paid']);
        $this->assertSame((int) $current['net_operating'], (int) $ledger['summary']['net_operating']);
        $this->assertSame((int) ($current['uncollected'] ?? 0), (int) ($ledger['summary']['uncollected'] ?? -1));
        $this->assertCount(1, $ledger['owner_payouts']);
    }

    public function test_uncollected_fees_do_not_inflate_cash_net(): void
    {
        Payment::query()->create([
            'amount' => 2000,
            'paid_at' => now(),
            'method' => 'نقدي',
            'direction' => 'in',
            'reference' => 'PARTIAL',
            'link_type' => 'contract',
            'link_id' => 99,
        ]);

        $svc = app(AccountingService::class);
        $cash = $svc->monthCashOperatingNet(
            rentRevenue: 5000,
            feesRevenue: 3000,
            paymentsIn: 2000,
            expenses: 500,
            payrollPaid: 0,
            ownersPaid: 1000,
        );

        $this->assertSame(6000, $cash['uncollected']); // 8000 مستحق − 2000 محصّل
        $this->assertSame(500, $cash['net_operating']); // 2000 − 500 − 1000
    }

    public function test_overview_and_payments_list_exclude_deposit_memos(): void
    {
        Payment::query()->create([
            'amount' => 5000,
            'paid_at' => now(),
            'method' => 'نقدي',
            'direction' => 'in',
            'reference' => 'RENT',
            'link_type' => 'contract',
            'link_id' => 1,
        ]);
        Payment::query()->create([
            'amount' => 2000,
            'paid_at' => now(),
            'method' => 'deposit',
            'direction' => 'in',
            'reference' => 'DEP-MEMO',
            'link_type' => 'contract',
            'link_id' => 1,
        ]);
        Payment::query()->create([
            'amount' => 800,
            'paid_at' => now(),
            'method' => 'credit',
            'direction' => 'in',
            'reference' => 'CR-MEMO',
            'link_type' => 'contract',
            'link_id' => 1,
        ]);

        $overview = $this->getJson('/api/accounting/overview')->assertOk()->json('data');
        $this->assertSame(5000, (int) $overview['payments_in']);

        $list = $this->getJson('/api/accounting/payments?direction=in&per_page=50')->assertOk()->json('data');
        $methods = collect($list)->pluck('method')->all();
        $this->assertContains('نقدي', $methods);
        $this->assertNotContains('deposit', $methods);
        $this->assertNotContains('credit', $methods);
    }

    public function test_chart_names_use_arabic_business_labels(): void
    {
        $rows = collect(app(AccountingService::class)->ensureChartOfAccounts())->keyBy('code');
        $this->assertSame('إيرادات الإيجار', $rows['4000']->name);
        $this->assertSame('مبالغ مؤجلة السداد', $rows['1200']->name);
    }
}
