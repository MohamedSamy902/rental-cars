<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\PettyCashAccount;
use App\Models\PettyCashMovement;
use App\Models\Role;
use App\Models\TenantSetting;
use App\Models\User;
use App\Services\Accounting\AccountingService;
use App\Support\PermissionCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class EmployeeMergeAndDedupeTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Role $opsRole;

    protected function setUp(): void
    {
        parent::setUp();
        PermissionCatalog::ensureSeeded();
        app(AccountingService::class)->ensureChartOfAccounts();
        TenantSetting::query()->create([
            'center_name' => 'اختبار دمج موظفين',
            'feature_flags' => ['hr' => true, 'petty_cash' => true],
            'operational' => [],
        ]);
        $adminRole = Role::query()->where('name', 'super_admin')->firstOrFail();
        $this->opsRole = Role::query()->where('name', 'ops_manager')->firstOrFail();
        $this->admin = User::factory()->create([
            'role_id' => $adminRole->id,
            'is_active' => true,
            'phone' => '01070001111',
            'email' => 'merge-admin@rpm.local',
        ]);
        Sanctum::actingAs($this->admin);
    }

    public function test_staff_create_reuses_existing_employee_with_same_name(): void
    {
        $hr = Employee::query()->create([
            'name' => 'هيثم صلاح',
            'job_title' => 'مدير تشغيل',
            'hired_on' => '2026-11-25',
            'base_salary' => 8500,
            'status' => 'active',
        ]);

        $created = $this->postJson('/api/staff', [
            'name' => 'هيثم صلاح',
            'phone' => '01040007909',
            'password' => 'password12',
            'role_id' => $this->opsRole->id,
            'create_employee' => true,
            'base_salary' => 8500,
        ])->assertCreated()->json('data');

        $this->assertSame($hr->id, $created['employee_id']);
        $this->assertSame(1, Employee::query()->where('name', 'هيثم صلاح')->count());
    }

    public function test_hr_store_rejects_duplicate_active_name(): void
    {
        Employee::query()->create([
            'name' => 'نجوى صابر',
            'hired_on' => now()->toDateString(),
            'base_salary' => 0,
            'status' => 'active',
        ]);

        $this->postJson('/api/employees', [
            'name' => 'نجوى صابر',
            'base_salary' => 1000,
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['name']);
    }

    public function test_super_admin_merges_duplicate_into_login_employee_with_petty_cash(): void
    {
        $orphan = Employee::query()->create([
            'name' => 'هيثم صلاح',
            'job_title' => 'مدير تشغيل',
            'hired_on' => '2026-11-25',
            'base_salary' => 8500,
            'status' => 'active',
        ]);
        $keep = Employee::query()->create([
            'name' => 'هيثم صلاح',
            'hired_on' => '2026-11-25',
            'base_salary' => 8500,
            'status' => 'active',
        ]);
        User::factory()->create([
            'name' => 'هيثم صلاح',
            'phone' => '01040007999',
            'role_id' => $this->opsRole->id,
            'employee_id' => $keep->id,
            'is_active' => true,
        ]);

        $orphanAccount = PettyCashAccount::query()->create([
            'employee_id' => $orphan->id,
            'limit_amount' => 5000,
            'opening_balance' => 0,
            'balance' => 5000,
            'is_active' => true,
        ]);
        PettyCashMovement::query()->create([
            'petty_cash_account_id' => $orphanAccount->id,
            'type' => 'topup',
            'source_type' => 'manual_topup',
            'amount' => 5000,
            'balance_before' => 0,
            'balance_after' => 5000,
            'moved_on' => '2026-12-05',
            'performed_by' => $this->admin->id,
            'notes' => 'تغذية عهدة',
        ]);

        $keepAccount = PettyCashAccount::query()->create([
            'employee_id' => $keep->id,
            'limit_amount' => 5000,
            'opening_balance' => 0,
            'balance' => 3665,
            'is_active' => true,
        ]);
        PettyCashMovement::query()->create([
            'petty_cash_account_id' => $keepAccount->id,
            'type' => 'topup',
            'source_type' => 'manual_topup',
            'amount' => 3700,
            'balance_before' => 0,
            'balance_after' => 3700,
            'moved_on' => '2026-12-02',
            'performed_by' => $this->admin->id,
        ]);
        PettyCashMovement::query()->create([
            'petty_cash_account_id' => $keepAccount->id,
            'type' => 'spend',
            'source_type' => 'expense',
            'amount' => 35,
            'balance_before' => 3700,
            'balance_after' => 3665,
            'moved_on' => '2026-12-05',
            'performed_by' => $this->admin->id,
        ]);

        $this->postJson('/api/employees/merge', [
            'from_employee_id' => $orphan->id,
            'to_employee_id' => $keep->id,
        ])->assertOk()
            ->assertJsonPath('data.from_id', $orphan->id)
            ->assertJsonPath('data.to_id', $keep->id);

        $this->assertSoftDeleted('employees', ['id' => $orphan->id]);
        $this->assertDatabaseMissing('petty_cash_accounts', ['id' => $orphanAccount->id]);

        $keepAccount->refresh();
        $this->assertSame(8665, (int) $keepAccount->balance);
        $this->assertSame(3, PettyCashMovement::query()->where('petty_cash_account_id', $keepAccount->id)->count());
        $this->assertSame(1, Employee::query()->where('name', 'هيثم صلاح')->count());
    }

    public function test_merge_clears_super_admin_employee_link_instead_of_attaching(): void
    {
        $orphan = Employee::query()->create([
            'name' => 'مكرر',
            'hired_on' => now()->toDateString(),
            'base_salary' => 0,
            'status' => 'active',
        ]);
        $keep = Employee::query()->create([
            'name' => 'أساسي',
            'hired_on' => now()->toDateString(),
            'base_salary' => 0,
            'status' => 'active',
        ]);
        $adminRole = Role::query()->where('name', 'super_admin')->firstOrFail();
        $mislinked = User::factory()->create([
            'name' => 'مدير بالغلط',
            'phone' => '01070003333',
            'role_id' => $adminRole->id,
            'employee_id' => $orphan->id,
            'is_active' => true,
        ]);

        $this->postJson('/api/employees/merge', [
            'from_employee_id' => $orphan->id,
            'to_employee_id' => $keep->id,
        ])->assertOk();

        $this->assertNull($mislinked->fresh()->employee_id);
    }

    public function test_non_super_admin_cannot_merge(): void
    {
        $ops = User::factory()->create([
            'role_id' => $this->opsRole->id,
            'is_active' => true,
            'phone' => '01070002222',
        ]);
        Sanctum::actingAs($ops);

        $a = Employee::query()->create([
            'name' => 'أ',
            'hired_on' => now()->toDateString(),
            'base_salary' => 0,
            'status' => 'active',
        ]);
        $b = Employee::query()->create([
            'name' => 'ب',
            'hired_on' => now()->toDateString(),
            'base_salary' => 0,
            'status' => 'active',
        ]);

        $this->postJson('/api/employees/merge', [
            'from_employee_id' => $a->id,
            'to_employee_id' => $b->id,
        ])->assertForbidden();
    }
}
