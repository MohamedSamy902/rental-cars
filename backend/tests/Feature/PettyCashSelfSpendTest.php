<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\Permission;
use App\Models\PettyCashAccount;
use App\Models\Role;
use App\Models\TenantSetting;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\WorkOrder;
use App\Services\Accounting\AccountingService;
use App\Support\PermissionCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PettyCashSelfSpendTest extends TestCase
{
    use RefreshDatabase;

    private Employee $self;

    private Employee $other;

    private PettyCashAccount $selfAccount;

    private PettyCashAccount $otherAccount;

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

        $this->self = Employee::query()->create([
            'name' => 'موظف ذاتي',
            'job_title' => 'فني',
            'hired_on' => now()->toDateString(),
            'base_salary' => 4000,
            'status' => 'active',
        ]);
        $this->other = Employee::query()->create([
            'name' => 'موظف آخر',
            'job_title' => 'فني',
            'hired_on' => now()->toDateString(),
            'base_salary' => 4000,
            'status' => 'active',
        ]);

        $this->selfAccount = PettyCashAccount::query()->create([
            'employee_id' => $this->self->id,
            'limit_amount' => 5000,
            'balance' => 3000,
            'is_active' => true,
        ]);
        $this->otherAccount = PettyCashAccount::query()->create([
            'employee_id' => $this->other->id,
            'limit_amount' => 5000,
            'balance' => 3000,
            'is_active' => true,
        ]);
    }

    /**
     * @param  list<string>  $keys
     */
    private function actingWith(array $keys, ?int $employeeId = null): User
    {
        $role = Role::query()->create([
            'name' => 'pcs_'.md5(implode(',', $keys).microtime(true)),
            'label' => 'اختبار عهدة',
        ]);
        $role->permissions()->sync(
            Permission::query()->whereIn('key', $keys)->pluck('id')
        );
        $user = User::factory()->create([
            'role_id' => $role->id,
            'employee_id' => $employeeId,
            'is_active' => true,
        ]);
        Sanctum::actingAs($user);

        return $user;
    }

    public function test_staff_expense_for_another_employee_is_forced_onto_own_custody(): void
    {
        $this->actingWith(['expenses.create', 'expenses.view'], $this->self->id);

        $this->postJson('/api/expenses', [
            'title' => 'وقود',
            'amount' => 200,
            'spent_on' => now()->toDateString(),
            'from_petty_cash' => true,
            'employee_id' => $this->other->id,
        ])->assertCreated()
            ->assertJsonPath('data.employee_id', $this->self->id);

        $this->assertSame(3000, (int) $this->otherAccount->fresh()->balance);
        $this->assertSame(2800, (int) $this->selfAccount->fresh()->balance);
    }

    public function test_manager_with_petty_manage_still_cannot_pick_other_custody_on_expense(): void
    {
        $this->actingWith(['expenses.create', 'expenses.view', 'petty_cash.manage'], $this->self->id);

        $this->postJson('/api/expenses', [
            'title' => 'وقود لغيري',
            'amount' => 150,
            'spent_on' => now()->toDateString(),
            'from_petty_cash' => true,
            'employee_id' => $this->other->id,
        ])->assertCreated()
            ->assertJsonPath('data.employee_id', $this->self->id);

        $this->assertSame(3000, (int) $this->otherAccount->fresh()->balance);
        $this->assertSame(2850, (int) $this->selfAccount->fresh()->balance);
    }

    public function test_staff_can_spend_own_petty_cash(): void
    {
        $this->actingWith(['expenses.create', 'expenses.view'], $this->self->id);

        $this->postJson('/api/expenses', [
            'title' => 'وقود',
            'amount' => 200,
            'spent_on' => now()->toDateString(),
            'from_petty_cash' => true,
            'employee_id' => $this->self->id,
        ])->assertCreated();

        $this->assertSame(2800, (int) $this->selfAccount->fresh()->balance);
    }

    public function test_manager_without_employee_link_cannot_charge_others_custody_on_expense(): void
    {
        $this->actingWith(['expenses.create', 'expenses.view', 'petty_cash.manage'], null);

        $this->postJson('/api/expenses', [
            'title' => 'وقود إداري',
            'amount' => 150,
            'spent_on' => now()->toDateString(),
            'from_petty_cash' => true,
            'employee_id' => $this->other->id,
        ])->assertStatus(422)
            ->assertJsonFragment(['message' => 'حسابك غير مرتبط بموظف — الصرف من العهدة يتم على عهدتك فقط.']);

        $this->assertSame(3000, (int) $this->otherAccount->fresh()->balance);
    }

    public function test_super_admin_can_spend_another_employees_petty_cash_on_expense(): void
    {
        $role = Role::query()->where('name', 'super_admin')->firstOrFail();
        $admin = User::factory()->create([
            'role_id' => $role->id,
            'employee_id' => null,
            'is_active' => true,
        ]);
        Sanctum::actingAs($admin);

        $this->postJson('/api/expenses', [
            'title' => 'وقود إداري',
            'amount' => 150,
            'spent_on' => now()->toDateString(),
            'from_petty_cash' => true,
            'employee_id' => $this->other->id,
        ])->assertCreated()
            ->assertJsonPath('data.employee_id', $this->other->id);

        $this->assertSame(2850, (int) $this->otherAccount->fresh()->balance);
    }

    /**
     * @return array<string, mixed>
     */
    private function maintenancePayload(int $custodyEmployeeId, int $amount = 300): array
    {
        $vehicle = Vehicle::query()->first() ?? Vehicle::query()->create([
            'code' => 'PCS-WO',
            'plate' => 'ع ه د 1',
            'brand' => 'هيونداي',
            'model' => 'إلنترا',
            'year' => 2024,
            'category' => 'اقتصادي',
            'fuel_type' => 'بنزين',
            'odometer' => 10000,
            'daily_rate' => 900,
            'default_deposit' => 3000,
            'is_active' => true,
        ]);

        return [
            'vehicle_id' => $vehicle->id,
            'odometer' => 10050,
            'puts_in_maintenance' => false,
            'labor_cost' => 0,
            'next_service_on' => now()->addMonths(3)->toDateString(),
            'lines' => [[
                'description' => 'زيت وفلتر',
                'part_source' => 'purchase',
                'quantity' => 1,
                'unit_price' => $amount,
                'from_petty_cash' => true,
                'petty_cash_employee_id' => $custodyEmployeeId,
                'petty_cash_amount' => $amount,
            ]],
        ];
    }

    public function test_employee_with_only_self_topup_can_add_custody_then_spend_it_on_maintenance(): void
    {
        $employee = Employee::query()->create([
            'name' => 'فني الصيانة',
            'job_title' => 'فني',
            'hired_on' => now()->toDateString(),
            'base_salary' => 4000,
            'status' => 'active',
        ]);
        $this->actingWith(['petty_cash.self_topup', 'maintenance.create', 'maintenance.view'], $employee->id);

        $this->postJson('/api/petty-cash/self-topup', ['amount' => 1000])->assertSuccessful();
        $account = PettyCashAccount::query()->where('employee_id', $employee->id)->firstOrFail();
        $this->assertSame(1000, (int) $account->balance);

        $this->postJson('/api/work-orders', $this->maintenancePayload($employee->id, 300))
            ->assertCreated();

        $this->assertSame(700, (int) $account->fresh()->balance);
        $this->assertSame(1, WorkOrder::query()->count());
    }

    public function test_maintenance_staff_spend_for_another_is_forced_onto_own_custody(): void
    {
        $this->actingWith(['maintenance.create', 'maintenance.view'], $this->self->id);

        $this->postJson('/api/work-orders', $this->maintenancePayload($this->other->id, 300))
            ->assertCreated();

        $this->assertSame(3000, (int) $this->otherAccount->fresh()->balance);
        $this->assertSame(2700, (int) $this->selfAccount->fresh()->balance);
        $this->assertSame(1, WorkOrder::query()->count());
    }

    public function test_maintenance_staff_without_linked_employee_cannot_spend_custody(): void
    {
        $this->actingWith(['maintenance.create', 'maintenance.view'], null);

        $this->postJson('/api/work-orders', $this->maintenancePayload($this->self->id, 300))
            ->assertStatus(422)
            ->assertJsonFragment(['message' => 'حسابك غير مرتبط بموظف — الصرف من العهدة يتم على عهدتك فقط.']);

        $this->assertSame(3000, (int) $this->selfAccount->fresh()->balance);
        $this->assertSame(0, WorkOrder::query()->count());
    }

    public function test_manager_with_petty_manage_cannot_charge_others_on_maintenance_without_own_link(): void
    {
        $this->actingWith(['maintenance.create', 'maintenance.view', 'petty_cash.manage'], null);

        $this->postJson('/api/work-orders', $this->maintenancePayload($this->other->id, 400))
            ->assertStatus(422)
            ->assertJsonFragment(['message' => 'حسابك غير مرتبط بموظف — الصرف من العهدة يتم على عهدتك فقط.']);

        $this->assertSame(3000, (int) $this->otherAccount->fresh()->balance);
    }

    public function test_super_admin_can_charge_another_employees_custody_on_maintenance(): void
    {
        $role = Role::query()->where('name', 'super_admin')->firstOrFail();
        $admin = User::factory()->create([
            'role_id' => $role->id,
            'employee_id' => null,
            'is_active' => true,
        ]);
        Sanctum::actingAs($admin);

        $this->postJson('/api/work-orders', $this->maintenancePayload($this->other->id, 400))
            ->assertCreated();

        $this->assertSame(2600, (int) $this->otherAccount->fresh()->balance);
    }


    public function test_maintenance_can_push_own_custody_below_zero(): void
    {
        $this->actingWith(['maintenance.create', 'maintenance.view'], $this->self->id);

        $this->postJson('/api/work-orders', $this->maintenancePayload($this->self->id, 3500))
            ->assertCreated();

        $this->assertSame(-500, (int) $this->selfAccount->fresh()->balance);
    }

    public function test_maintenance_auto_opens_missing_custody_and_goes_negative(): void
    {
        $employee = Employee::query()->create([
            'name' => 'فني بلا عهدة',
            'job_title' => 'فني',
            'hired_on' => now()->toDateString(),
            'base_salary' => 4000,
            'status' => 'active',
        ]);
        $this->assertNull(
            PettyCashAccount::query()->where('employee_id', $employee->id)->first()
        );

        $this->actingWith(['maintenance.create', 'maintenance.view'], $employee->id);

        $this->postJson('/api/work-orders', $this->maintenancePayload($employee->id, 450))
            ->assertCreated();

        $account = PettyCashAccount::query()->where('employee_id', $employee->id)->firstOrFail();
        $this->assertTrue((bool) $account->is_active);
        $this->assertSame(-450, (int) $account->balance);
    }

    public function test_me_includes_employee_id(): void
    {
        $user = $this->actingWith(['expenses.view'], $this->self->id);
        $this->getJson('/api/me')
            ->assertOk()
            ->assertJsonPath('employee_id', $user->employee_id);
    }
}
