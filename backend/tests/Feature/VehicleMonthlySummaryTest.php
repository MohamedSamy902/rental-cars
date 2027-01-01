<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Contract;
use App\Models\Customer;
use App\Models\Expense;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Models\Role;
use App\Models\TenantSetting;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\WorkOrder;
use App\Services\Accounting\AccountingService;
use App\Support\PermissionCatalog;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class VehicleMonthlySummaryTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Vehicle $vehicle;

    protected function setUp(): void
    {
        parent::setUp();
        PermissionCatalog::ensureSeeded();
        app(AccountingService::class)->ensureChartOfAccounts();
        TenantSetting::query()->create([
            'center_name' => 'ملخص شهري',
            'feature_flags' => [],
            'operational' => [],
        ]);
        $adminRole = Role::query()->where('name', 'super_admin')->firstOrFail();
        $this->admin = User::factory()->create([
            'role_id' => $adminRole->id,
            'is_active' => true,
        ]);
        Sanctum::actingAs($this->admin);

        $this->vehicle = Vehicle::query()->create([
            'code' => 'MS-1', 'plate' => 'MS 111', 'brand' => 'هيونداي', 'model' => 'إلنترا',
            'year' => 2022, 'category' => 'اقتصادي', 'fuel_type' => 'بنزين',
            'odometer' => 10000, 'daily_rate' => 500, 'default_deposit' => 1000, 'is_active' => true,
        ]);
    }

    public function test_monthly_summary_reports_days_rent_maintenance_expenses_and_profit(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-15 12:00:00', 'Africa/Cairo'));
        $owner = \App\Models\VehicleOwner::query()->create([
            'full_name' => 'مالك ملخص',
            'phone' => '01099990000',
        ]);
        $this->vehicle->update([
            'owner_id' => $owner->id,
            'owner_monthly_amount' => 3000,
            'owner_since' => '2026-11-01',
            'owner_agreement_starts_on' => '2026-11-01',
            'owner_agreement_ends_on' => '2027-11-01',
        ]);
        $customer = Customer::query()->create([
            'full_name' => 'عميل ملخص',
            'phone' => '01000001111',
            'national_id' => '29001010100011',
            'birth_date' => '1990-01-01',
            'license_number' => 'LIC-MS-1',
            'license_expires_on' => '2030-01-01',
        ]);
        $contract = Contract::query()->create([
            'number' => 'CNT-MS-1',
            'customer_id' => $customer->id,
            'vehicle_id' => $this->vehicle->id,
            'status' => 'completed',
            'starts_at' => '2026-12-01 10:00:00',
            'planned_ends_at' => '2026-12-11 10:00:00',
            'actual_ends_at' => '2026-12-11 10:00:00',
            'period_rent' => 5000,
            'approved_days' => 10,
            'frozen_daily_rate' => 500,
            'final_total' => 5000,
        ]);

        $income = Account::query()->where('code', '4000')->firstOrFail();
        $ar = Account::query()->where('code', '1200')->firstOrFail();
        $entry = JournalEntry::query()->create([
            'entry_date' => '2026-12-05',
            'narration' => 'إيجار ديسمبر',
            'source' => 'rent_recog:'.$contract->id.':2026-12',
        ]);
        JournalLine::query()->create([
            'journal_entry_id' => $entry->id, 'account_id' => $ar->id, 'debit' => 5000, 'credit' => 0,
            'vehicle_id' => $this->vehicle->id,
        ]);
        JournalLine::query()->create([
            'journal_entry_id' => $entry->id, 'account_id' => $income->id, 'debit' => 0, 'credit' => 5000,
            'vehicle_id' => $this->vehicle->id,
        ]);

        // المستلم فعلاً 4000 من أصل 5000 مستحق.
        \App\Models\Payment::query()->create([
            'amount' => 4000, 'paid_at' => '2026-12-06 10:00:00', 'method' => 'cash', 'direction' => 'in',
            'reference' => 'MS-PAY-1', 'link_type' => 'contract', 'link_id' => $contract->id,
        ]);

        WorkOrder::query()->create([
            'vehicle_id' => $this->vehicle->id,
            'status' => 'closed',
            'opened_on' => '2026-12-02',
            'closed_on' => '2026-12-03',
            'odometer' => 10100,
            'puts_in_maintenance' => false,
            'parts_cost' => 700,
            'labor_cost' => 300,
        ]);

        Expense::query()->create([
            'title' => 'وقود',
            'category' => 'تشغيل',
            'amount' => 200,
            'spent_on' => '2026-12-04',
            'payment_method' => 'cash',
            'vehicle_id' => $this->vehicle->id,
            'from_petty_cash' => false,
        ]);

        $res = $this->getJson('/api/vehicles/'.$this->vehicle->id.'/monthly-summary')
            ->assertOk()
            ->json('data');

        $dec = collect($res['months'])->firstWhere('year_month', '2026-12');
        $this->assertNotNull($dec);
        $this->assertSame(10, (int) $dec['rented_days']);
        $this->assertSame(5000, (int) $dec['rent_revenue']);
        $this->assertSame(1000, (int) $dec['maintenance']);
        $this->assertSame(200, (int) $dec['expenses']);
        $this->assertSame(3000, (int) $dec['owner_cost']);
        $this->assertSame(4000, (int) $dec['received']);
        $this->assertSame(1000, (int) $dec['uncollected']);
        $this->assertSame(5000, (int) $dec['amounts_total']);
        // الربح على مجموع المبالغ (5000) سواء استُلم أو لا.
        $this->assertSame(5000 - 1000 - 200 - 3000, (int) $dec['profit']);
        $this->assertGreaterThanOrEqual(1, (int) $dec['contracts_count']);
        $this->assertCount(1, $dec['details']['work_orders']);
        $this->assertCount(1, $dec['details']['expenses']);
        Carbon::setTestNow();
    }

    public function test_profit_is_hidden_without_owner_permission_when_owner_cost_exists(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-15 12:00:00', 'Africa/Cairo'));
        $owner = \App\Models\VehicleOwner::query()->create([
            'full_name' => 'مالك مخفي',
            'phone' => '01099990001',
        ]);
        $this->vehicle->update([
            'owner_id' => $owner->id,
            'owner_monthly_amount' => 3000,
            'owner_agreement_starts_on' => '2026-11-01',
            'owner_agreement_ends_on' => '2027-11-01',
        ]);

        $role = Role::query()->create(['name' => 'fleet_only', 'label' => 'أسطول فقط']);
        $role->permissions()->sync(
            \App\Models\Permission::query()
                ->whereIn('key', ['vehicles.view', 'reports.view'])
                ->pluck('id')
        );
        $user = User::factory()->create(['role_id' => $role->id, 'is_active' => true]);
        Sanctum::actingAs($user);

        $res = $this->getJson('/api/vehicles/'.$this->vehicle->id.'/monthly-summary')
            ->assertOk()
            ->json('data');
        $dec = collect($res['months'])->firstWhere('year_month', '2026-12');
        $this->assertNotNull($dec);
        $this->assertNull($dec['owner_cost']);
        $this->assertNull($dec['profit']);
        $this->assertTrue((bool) ($dec['profit_hidden'] ?? false));
        Carbon::setTestNow();
    }

    public function test_lists_every_month_in_window_and_flags_idle_ones(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-15 12:00:00', 'Africa/Cairo'));

        $res = $this->getJson('/api/vehicles/'.$this->vehicle->id.'/monthly-summary?months=6')
            ->assertOk()
            ->json('data');

        $this->assertCount(6, $res['months']);
        $this->assertSame('2026-12', $res['months'][0]['year_month']);
        $this->assertSame('2026-07', $res['months'][5]['year_month']);
        $this->assertFalse((bool) $res['months'][5]['has_activity']);
        Carbon::setTestNow();
    }

    public function test_unreceived_rent_is_shown_as_uncollected_and_counted_in_vehicle_profit(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-15 12:00:00', 'Africa/Cairo'));
        $customer = Customer::query()->create([
            'full_name' => 'عميل لم يدفع', 'phone' => '01000002222', 'national_id' => '29001010100022',
            'birth_date' => '1990-01-01', 'license_number' => 'LIC-MS-2', 'license_expires_on' => '2030-01-01',
        ]);
        $contract = Contract::query()->create([
            'number' => 'CNT-MS-UNPAID', 'customer_id' => $customer->id, 'vehicle_id' => $this->vehicle->id,
            'status' => 'completed', 'starts_at' => '2026-12-01 10:00:00', 'planned_ends_at' => '2026-12-11 10:00:00',
            'actual_ends_at' => '2026-12-11 10:00:00', 'period_rent' => 5000, 'approved_days' => 10,
            'frozen_daily_rate' => 500, 'final_total' => 5000,
        ]);
        $income = Account::query()->where('code', '4000')->firstOrFail();
        $ar = Account::query()->where('code', '1200')->firstOrFail();
        $entry = JournalEntry::query()->create([
            'entry_date' => '2026-12-05', 'narration' => 'إيجار مستحق',
            'source' => 'rent_recog:'.$contract->id.':2026-12',
        ]);
        JournalLine::query()->create(['journal_entry_id' => $entry->id, 'account_id' => $ar->id, 'debit' => 5000, 'credit' => 0, 'vehicle_id' => $this->vehicle->id]);
        JournalLine::query()->create(['journal_entry_id' => $entry->id, 'account_id' => $income->id, 'debit' => 0, 'credit' => 5000, 'vehicle_id' => $this->vehicle->id]);

        $dec = collect($this->getJson('/api/vehicles/'.$this->vehicle->id.'/monthly-summary')->assertOk()->json('data.months'))
            ->firstWhere('year_month', '2026-12');

        $this->assertSame(5000, (int) $dec['revenue']);
        $this->assertSame(5000, (int) $dec['amounts_total']);
        $this->assertSame(0, (int) $dec['received']);
        $this->assertSame(5000, (int) $dec['uncollected']);
        $this->assertSame(5000, (int) $dec['profit']);
        $share = (int) (($dec['details']['contracts'][0]['rent_share'] ?? 0));
        $this->assertSame(5000, $share);

        // وفي الحسابات العامة: لا يدخل المحصّل ولا الصافي النقدي.
        $month = collect($this->getJson('/api/accounting/overview')->assertOk()->json('data.months'))
            ->first(fn ($m) => (int) $m['year'] === 2026 && (int) $m['month'] === 12);
        $this->assertSame(0, (int) $month['net_collected']);
        $this->assertSame(5000, (int) $month['uncollected']);
        $this->assertSame(0, (int) $month['net_operating']);
        Carbon::setTestNow();
    }
}
