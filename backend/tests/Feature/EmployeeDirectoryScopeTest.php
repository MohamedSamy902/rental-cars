<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\Expense;
use App\Models\Permission;
use App\Models\PettyCashAccount;
use App\Models\Role;
use App\Models\TenantSetting;
use App\Models\User;
use App\Services\Accounting\AccountingService;
use App\Support\PermissionCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class EmployeeDirectoryScopeTest extends TestCase
{
    use RefreshDatabase;

    private Employee $self;

    private Employee $other;

    protected function setUp(): void
    {
        parent::setUp();
        PermissionCatalog::ensureSeeded();
        app(AccountingService::class)->ensureChartOfAccounts();
        TenantSetting::query()->create([
            'center_name' => 'اختبار دليل',
            'print_footer' => 'تذييل',
            'feature_flags' => [],
            'operational' => [],
        ]);

        $this->self = Employee::query()->create([
            'name' => 'موظف ذاتي',
            'job_title' => 'فني',
            'hired_on' => now()->toDateString(),
            'base_salary' => 4000,
            'status' => 'active',
        ]);
        $this->other = Employee::query()->create([
            'name' => 'موظف آخر',
            'job_title' => 'محاسب',
            'hired_on' => now()->toDateString(),
            'base_salary' => 5000,
            'status' => 'active',
        ]);

        PettyCashAccount::query()->create([
            'employee_id' => $this->self->id,
            'limit_amount' => 0,
            'balance' => 1000,
            'is_active' => true,
        ]);
        PettyCashAccount::query()->create([
            'employee_id' => $this->other->id,
            'limit_amount' => 0,
            'balance' => 2000,
            'is_active' => true,
        ]);

        Expense::query()->create([
            'title' => 'مصروف ذاتي',
            'category' => 'عام',
            'amount' => 100,
            'spent_on' => now()->toDateString(),
            'payment_method' => 'petty_cash',
            'from_petty_cash' => true,
            'employee_id' => $this->self->id,
            'recorded_by' => null,
        ]);
        Expense::query()->create([
            'title' => 'مصروف زميل',
            'category' => 'عام',
            'amount' => 250,
            'spent_on' => now()->toDateString(),
            'payment_method' => 'petty_cash',
            'from_petty_cash' => true,
            'employee_id' => $this->other->id,
            'recorded_by' => null,
        ]);
    }

    /**
     * @param  list<string>  $keys
     */
    private function actingWith(array $keys, ?int $employeeId = null): User
    {
        $role = Role::query()->create([
            'name' => 'dir_'.md5(implode(',', $keys).microtime(true)),
            'label' => 'اختبار دليل',
        ]);
        $role->permissions()->sync(
            Permission::query()->whereIn('key', $keys)->pluck('id')
        );
        $user = User::factory()->create([
            'role_id' => $role->id,
            'employee_id' => $employeeId,
            'is_active' => true,
            'password' => Hash::make('password'),
        ]);
        Sanctum::actingAs($user);

        return $user;
    }

    public function test_expenses_user_gets_empty_employee_lookup(): void
    {
        $this->actingWith(['expenses.view', 'expenses.create'], $this->self->id);

        $this->getJson('/api/employees/lookup')
            ->assertOk()
            ->assertJsonPath('data', []);
    }

    public function test_super_admin_gets_full_employee_lookup(): void
    {
        $adminRole = Role::query()->where('name', 'super_admin')->firstOrFail();
        Sanctum::actingAs(User::factory()->create([
            'role_id' => $adminRole->id,
            'is_active' => true,
            'password' => Hash::make('password'),
        ]));

        $names = collect($this->getJson('/api/employees/lookup')->assertOk()->json('data'))
            ->pluck('name')
            ->all();
        $this->assertContains('موظف ذاتي', $names);
        $this->assertContains('موظف آخر', $names);
    }

    public function test_expenses_index_scopes_to_own_employee(): void
    {
        $this->actingWith(['expenses.view'], $this->self->id);

        $res = $this->getJson('/api/expenses')->assertOk();
        $titles = collect($res->json('data'))->pluck('title')->all();
        $this->assertContains('مصروف ذاتي', $titles);
        $this->assertNotContains('مصروف زميل', $titles);

        // حتى مع employee_id لزميل — يبقى نطاق العهدة الذاتية
        $forced = $this->getJson('/api/expenses?employee_id='.$this->other->id)->assertOk();
        $forcedTitles = collect($forced->json('data'))->pluck('title')->all();
        $this->assertNotContains('مصروف زميل', $forcedTitles);
        $this->assertContains('مصروف ذاتي', $forcedTitles);
    }

    public function test_petty_cash_view_does_not_list_other_employees_accounts(): void
    {
        $this->actingWith(['petty_cash.view', 'petty_cash.manage'], $this->self->id);

        $ids = collect($this->getJson('/api/petty-cash')->assertOk()->json('data'))
            ->pluck('employee_id')
            ->map(fn ($id) => (int) $id)
            ->all();
        $this->assertSame([$this->self->id], $ids);

        $otherAccountId = (int) PettyCashAccount::query()->where('employee_id', $this->other->id)->value('id');
        $this->getJson("/api/petty-cash/{$otherAccountId}")->assertForbidden();
    }

    public function test_employee_expenses_report_hides_colleagues_from_staff(): void
    {
        $this->actingWith(['reports.view', 'expenses.view'], $this->self->id);

        $res = $this->getJson('/api/reports/employee-expenses')->assertOk();
        $empIds = collect($res->json('data.employees'))->pluck('employee_id')->map(fn ($id) => (int) $id)->all();
        $this->assertSame([$this->self->id], $empIds);
        $this->assertNotContains($this->other->id, $empIds);
    }
}
