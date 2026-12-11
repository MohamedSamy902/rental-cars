<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\JournalEntry;
use App\Models\OwnerPayout;
use App\Models\Role;
use App\Models\TenantSetting;
use App\Models\User;
use App\Models\Vehicle;
use App\Services\Accounting\AccountingService;
use App\Support\PermissionCatalog;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class MonthSettlementPayoutTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $frozen = CarbonImmutable::parse('2026-12-05 12:00:00', 'Africa/Cairo');
        Carbon::setTestNow($frozen);
        CarbonImmutable::setTestNow($frozen);
        PermissionCatalog::ensureSeeded();
        app(AccountingService::class)->ensureChartOfAccounts();
        TenantSetting::query()->create([
            'center_name' => 'اختبار',
            'feature_flags' => [],
            'operational' => [],
        ]);
        $adminRole = Role::query()->where('name', 'super_admin')->firstOrFail();
        $this->admin = User::factory()->create([
            'role_id' => $adminRole->id,
            'is_active' => true,
            'phone' => '01070070071',
            'email' => 'settle-admin@rpm.local',
            'password' => Hash::make('password'),
        ]);
        Sanctum::actingAs($this->admin);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    public function test_owner_payout_splits_prior_settlement_and_current_draw(): void
    {
        $owner = $this->postJson('/api/owners', [
            'full_name' => 'مالك التصفية',
            'phone' => '01011112222',
        ])->assertCreated()->json('data');

        Vehicle::query()->create([
            'code' => 'S-1', 'plate' => 'SET 1', 'brand' => 'هيونداي', 'model' => 'إلينترا',
            'year' => 2022, 'category' => 'اقتصادي', 'fuel_type' => 'بنزين',
            'odometer' => 1000, 'daily_rate' => 800, 'default_deposit' => 1000, 'is_active' => true,
            'owner_id' => $owner['id'], 'owner_monthly_amount' => 10000,
            'owner_since' => '2026-11-01',
            'owner_agreement_starts_on' => '2026-11-01',
            'owner_agreement_ends_on' => '2027-11-01',
        ]);

        $res = $this->postJson('/api/owners/'.$owner['id'].'/payouts', [
            'amount' => 15000,
            'payment_method' => 'cash',
        ])->assertCreated();

        $this->assertCount(2, $res->json('payouts'));
        $this->assertSame(10000, $res->json('payouts.0.amount'));
        $this->assertSame('2026-11', $res->json('payouts.0.for_month'));
        $this->assertSame('settlement', $res->json('payouts.0.kind'));
        $this->assertSame('2026-11-30', $res->json('payouts.0.paid_on'));
        $this->assertSame(5000, $res->json('payouts.1.amount'));
        $this->assertSame('2026-12', $res->json('payouts.1.for_month'));
        $this->assertSame('draw', $res->json('payouts.1.kind'));
        $this->assertSame(0, $res->json('balance.overdue'));

        $overview = $this->getJson('/api/accounting/overview')->assertOk()->json('data.months');
        $nov = collect($overview)->firstWhere(fn ($m) => (int) $m['year'] === 2026 && (int) $m['month'] === 11);
        $dec = collect($overview)->firstWhere(fn ($m) => (int) $m['year'] === 2026 && (int) $m['month'] === 12);
        $this->assertSame(10000, (int) ($nov['owners_paid'] ?? 0));
        $this->assertSame(5000, (int) ($dec['owners_paid'] ?? 0));
    }

    public function test_owner_partial_keeps_month_open(): void
    {
        $owner = $this->postJson('/api/owners', [
            'full_name' => 'مالك جزئي',
            'phone' => '01011113333',
        ])->assertCreated()->json('data');

        Vehicle::query()->create([
            'code' => 'S-2', 'plate' => 'SET 2', 'brand' => 'كيا', 'model' => 'سيراتو',
            'year' => 2021, 'category' => 'اقتصادي', 'fuel_type' => 'بنزين',
            'odometer' => 1000, 'daily_rate' => 700, 'default_deposit' => 1000, 'is_active' => true,
            'owner_id' => $owner['id'], 'owner_monthly_amount' => 10000,
            'owner_since' => '2026-11-01',
            'owner_agreement_starts_on' => '2026-11-01',
            'owner_agreement_ends_on' => '2027-11-01',
        ]);

        $this->postJson('/api/owners/'.$owner['id'].'/payouts', [
            'amount' => 6000,
            'payment_method' => 'cash',
        ])->assertCreated()
            ->assertJsonPath('payouts.0.for_month', '2026-11')
            ->assertJsonPath('balance.overdue', 4000);

        $this->assertSame(1, OwnerPayout::query()->count());
    }

    public function test_payroll_settlement_books_run_month_and_excess_becomes_advance(): void
    {
        $employee = Employee::query()->create([
            'name' => 'موظف التصفية',
            'base_salary' => 10000,
            'status' => 'active',
        ]);

        $run = $this->postJson('/api/payroll/draft', ['year' => 2026, 'month' => 11])
            ->assertCreated()
            ->json('data');
        $this->postJson('/api/payroll/'.$run['id'].'/approve')->assertOk();
        $lineId = $run['lines'][0]['id'];

        $this->postJson("/api/payroll/lines/{$lineId}/payout", [
            'amount' => 12000,
            'method' => 'cash',
        ])->assertOk()
            ->assertJsonPath('data.paid_amount', 10000)
            ->assertJsonPath('data.carried_over', 0);

        $this->assertDatabaseHas('payroll_payouts', [
            'payroll_line_id' => $lineId,
            'amount' => 10000,
            'for_month' => '2026-11',
            'paid_on' => '2026-11-30',
            'kind' => 'settlement',
        ]);
        $this->assertDatabaseHas('salary_advances', [
            'employee_id' => $employee->id,
            'amount' => 2000,
        ]);
        $this->assertTrue(
            JournalEntry::query()->where('source', 'like', 'payroll_payout:%')->exists()
        );
    }

    public function test_month_lock_endpoints_are_retired(): void
    {
        $this->postJson('/api/accounting/lock-month', ['year' => 2026, 'month' => 11])
            ->assertStatus(422);
        $this->postJson('/api/accounting/reopen-month', [
            'year' => 2026,
            'month' => 11,
            'reason' => 'تجربة',
        ])->assertStatus(422);
    }
}
