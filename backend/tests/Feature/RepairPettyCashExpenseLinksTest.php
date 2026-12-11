<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\Expense;
use App\Models\PettyCashAccount;
use App\Models\PettyCashMovement;
use App\Models\Role;
use App\Models\TenantSetting;
use App\Models\User;
use App\Services\Accounting\AccountingService;
use App\Support\PermissionCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class RepairPettyCashExpenseLinksTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Employee $employee;

    protected function setUp(): void
    {
        parent::setUp();
        PermissionCatalog::ensureSeeded();
        app(AccountingService::class)->ensureChartOfAccounts();
        TenantSetting::query()->create([
            'center_name' => 'إصلاح روابط',
            'feature_flags' => ['petty_cash' => true],
            'operational' => [],
        ]);
        $adminRole = Role::query()->where('name', 'super_admin')->firstOrFail();
        $this->admin = User::factory()->create([
            'role_id' => $adminRole->id,
            'password' => Hash::make('password'),
            'is_active' => true,
        ]);
        $this->employee = Employee::query()->create([
            'name' => 'موظف إصلاح',
            'job_title' => 'أمين',
            'hired_on' => now()->toDateString(),
            'base_salary' => 4000,
            'status' => 'active',
        ]);
    }

    public function test_unmark_orphan_from_petty_cash_without_changing_balance(): void
    {
        $account = PettyCashAccount::query()->create([
            'employee_id' => $this->employee->id,
            'limit_amount' => 0,
            'opening_balance' => 0,
            'balance' => 2000,
            'is_active' => true,
        ]);
        PettyCashMovement::query()->create([
            'petty_cash_account_id' => $account->id,
            'type' => 'topup',
            'source_type' => 'manual_topup',
            'amount' => 2000,
            'balance_before' => 0,
            'balance_after' => 2000,
            'moved_on' => '2026-11-01',
            'performed_by' => $this->admin->id,
            'notes' => 'تغذية',
        ]);

        $orphan = Expense::query()->create([
            'title' => 'مصروف يتيم',
            'category' => 'تشغيل',
            'amount' => 300,
            'spent_on' => '2026-11-05',
            'payment_method' => 'petty_cash',
            'employee_id' => $this->employee->id,
            'from_petty_cash' => true,
            'recorded_by' => $this->admin->id,
            'notes' => 'بذرة',
        ]);

        Artisan::call('petty-cash:repair-expense-links', [
            '--apply' => true,
            '--force' => true,
        ]);

        $orphan->refresh();
        $account->refresh();
        $this->assertFalse((bool) $orphan->from_petty_cash);
        $this->assertSame('cash', $orphan->payment_method);
        $this->assertSame(2000, (int) $account->balance);
        $this->assertSame(0, PettyCashMovement::query()->where('expense_id', $orphan->id)->count());
    }

    public function test_debit_orphans_creates_spend_and_updates_balance(): void
    {
        $account = PettyCashAccount::query()->create([
            'employee_id' => $this->employee->id,
            'limit_amount' => 0,
            'opening_balance' => 0,
            'balance' => 2000,
            'is_active' => true,
        ]);
        PettyCashMovement::query()->create([
            'petty_cash_account_id' => $account->id,
            'type' => 'topup',
            'source_type' => 'manual_topup',
            'amount' => 2000,
            'balance_before' => 0,
            'balance_after' => 2000,
            'moved_on' => '2026-11-01',
            'performed_by' => $this->admin->id,
        ]);

        $orphan = Expense::query()->create([
            'title' => 'مصروف يجب خصمه',
            'category' => 'تشغيل',
            'amount' => 400,
            'spent_on' => '2026-11-06',
            'payment_method' => 'petty_cash',
            'employee_id' => $this->employee->id,
            'from_petty_cash' => true,
            'recorded_by' => $this->admin->id,
        ]);

        Artisan::call('petty-cash:repair-expense-links', [
            '--apply' => true,
            '--force' => true,
            '--debit-orphans' => true,
        ]);

        $orphan->refresh();
        $account->refresh();
        $this->assertTrue((bool) $orphan->from_petty_cash);
        $this->assertSame(1600, (int) $account->balance);
        $this->assertSame(1, PettyCashMovement::query()->where('expense_id', $orphan->id)->where('type', 'spend')->count());
    }
}
