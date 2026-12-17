<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\Permission;
use App\Models\PettyCashAccount;
use App\Models\Role;
use App\Models\TenantSetting;
use App\Models\User;
use App\Services\Accounting\AccountingService;
use App\Support\PermissionCatalog;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PettyCashClearanceTimeCheckTest extends TestCase
{
    use RefreshDatabase;

    private Employee $employee;

    private PettyCashAccount $account;

    protected function setUp(): void
    {
        parent::setUp();
        PermissionCatalog::ensureSeeded();
        app(AccountingService::class)->ensureChartOfAccounts();
        TenantSetting::query()->create([
            'center_name' => 'اختبار وقت التصفية',
            'feature_flags' => ['petty_cash' => true],
            'operational' => [],
        ]);
        $admin = User::factory()->create([
            'role_id' => Role::query()->where('name', 'super_admin')->firstOrFail()->id,
            'password' => Hash::make('password'),
            'is_active' => true,
        ]);
        Sanctum::actingAs($admin);

        $this->employee = Employee::query()->create([
            'name' => 'موظف وقت التصفية', 'job_title' => 'أمين عهدة', 'hired_on' => '2026-11-01',
            'base_salary' => 5000, 'status' => 'active',
        ]);

        Carbon::setTestNow(Carbon::parse('2026-12-13 20:00:00', 'Africa/Cairo'));
        $this->postJson('/api/petty-cash', [
            'employee_id' => $this->employee->id, 'balance' => 5000, 'moved_on' => '2026-12-01',
        ])->assertCreated();
        $this->account = PettyCashAccount::query()->where('employee_id', $this->employee->id)->firstOrFail();
        $this->postJson("/api/petty-cash/{$this->account->id}/clearance", [
            'moved_on' => '2026-12-13', 'balance_after' => 0,
        ])->assertOk();

        $role = Role::query()->create(['name' => 'clerk_'.uniqid(), 'label' => 'موظف بلا تجاوز']);
        $role->permissions()->sync(
            Permission::query()->whereIn('key', ['expenses.create', 'expenses.view', 'expenses.update'])->pluck('id')
        );
        Sanctum::actingAs(User::factory()->create([
            'role_id' => $role->id, 'employee_id' => $this->employee->id,
            'password' => Hash::make('password'), 'is_active' => true,
        ]));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function spend(string $on): \Illuminate\Testing\TestResponse
    {
        return $this->postJson('/api/expenses', [
            'title' => 'مصروف '.$on, 'amount' => 50, 'spent_on' => $on,
            'from_petty_cash' => true, 'category' => 'تشغيل',
        ]);
    }

    public function test_same_day_expense_after_clearance_moment_is_accepted_even_by_one_second(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-13 20:00:01', 'Africa/Cairo'));

        $this->spend('2026-12-13')->assertCreated();
    }

    public function test_same_day_expense_at_or_before_clearance_moment_is_rejected(): void
    {
        $res = $this->spend('2026-12-13')->assertStatus(422);
        $this->assertStringContainsString('2026-12-13 20:00', (string) $res->json('message'));
    }

    public function test_expense_dated_before_clearance_day_is_rejected(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-14 09:00:00', 'Africa/Cairo'));

        $this->spend('2026-12-12')->assertStatus(422);
    }

    public function test_expense_dated_after_clearance_day_is_accepted(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-14 09:00:00', 'Africa/Cairo'));

        $this->spend('2026-12-14')->assertCreated();
    }
}
