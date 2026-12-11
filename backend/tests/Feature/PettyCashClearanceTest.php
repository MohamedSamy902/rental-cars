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
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PettyCashClearanceTest extends TestCase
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
            'center_name' => 'اختبار تصفية',
            'feature_flags' => ['petty_cash' => true],
            'operational' => [],
        ]);
        $adminRole = Role::query()->where('name', 'super_admin')->firstOrFail();
        $this->admin = User::factory()->create([
            'role_id' => $adminRole->id,
            'password' => Hash::make('password'),
            'is_active' => true,
        ]);
        Sanctum::actingAs($this->admin);
        $this->employee = Employee::query()->create([
            'name' => 'موظف التصفية',
            'job_title' => 'أمين',
            'hired_on' => now()->toDateString(),
            'base_salary' => 4000,
            'status' => 'active',
        ]);
    }

    public function test_clearance_zeros_balance_and_restarts_visible_totals(): void
    {
        $this->postJson('/api/petty-cash', [
            'employee_id' => $this->employee->id,
            'balance' => 2000,
            'moved_on' => '2026-11-01',
        ])->assertCreated();

        $account = PettyCashAccount::query()->where('employee_id', $this->employee->id)->firstOrFail();

        $this->postJson('/api/expenses', [
            'title' => 'مصروف قبل التصفية',
            'category' => 'تشغيل',
            'amount' => 700,
            'spent_on' => '2026-11-05',
            'from_petty_cash' => true,
            'employee_id' => $this->employee->id,
        ])->assertCreated();

        $account->refresh();
        $this->assertSame(1300, (int) $account->balance);

        // سلوك قديم صريح: استلام كل المتبقي للصندوق
        $this->postJson("/api/petty-cash/{$account->id}/clearance", [
            'moved_on' => '2026-11-10',
            'notes' => 'تصفية نهاية نوفمبر',
            'balance_after' => 0,
        ])->assertOk()
            ->assertJsonPath('data.settled_amount', 1300)
            ->assertJsonPath('data.carried_amount', 0)
            ->assertJsonPath('data.topup_amount', 0)
            ->assertJsonPath('data.balance_after', 0)
            ->assertJsonPath('data.account.balance', 0);

        $this->assertSame(0, (int) $account->fresh()->balance);
        $this->assertSame(
            1,
            PettyCashMovement::query()->where('petty_cash_account_id', $account->id)->where('type', 'clearance')->count()
        );

        $list = $this->getJson('/api/petty-cash')->assertOk();
        $row = collect($list->json('data'))->firstWhere('id', $account->id);
        $this->assertNotNull($row);
        $this->assertSame(0, (int) $row['balance']);
        $this->assertSame(0, (int) $row['total_topup']);
        $this->assertSame(0, (int) $row['total_spent']);
        $this->assertSame('2026-11-10', $row['last_cleared_on']);

        $this->postJson('/api/petty-cash', [
            'employee_id' => $this->employee->id,
            'balance' => 500,
            'moved_on' => '2026-11-12',
        ])->assertCreated()
            ->assertJsonPath('data.balance', 500);

        $listAfter = $this->getJson('/api/petty-cash')->assertOk();
        $rowAfter = collect($listAfter->json('data'))->firstWhere('id', $account->id);
        $this->assertSame(500, (int) $rowAfter['balance']);
        $this->assertSame(500, (int) $rowAfter['total_topup']);
        $this->assertSame(0, (int) $rowAfter['total_spent']);

        $dossier = $this->getJson("/api/petty-cash/{$account->id}")->assertOk();
        $this->assertSame(500, (int) $dossier->json('data.summary.total_topup'));
        $this->assertSame(0, (int) $dossier->json('data.summary.total_spent'));
        $this->assertSame(500, (int) $dossier->json('data.summary.balance'));
        $this->assertSame('2026-11-10', $dossier->json('data.summary.last_cleared_on'));
        $this->assertGreaterThan(1, (int) $dossier->json('data.summary.ledger_count'));

        // شيت التصفية يعتمد على حركات الفترة الحالية فقط (بعد آخر تصفية).
        $ledger = collect($dossier->json('data.ledger') ?? []);
        $period = [];
        foreach ($ledger as $row) {
            if (($row['category'] ?? '') === 'clearance') {
                break;
            }
            $period[] = $row;
        }
        $this->assertNotEmpty($period);
        $this->assertTrue(collect($period)->every(fn ($row) => ($row['category'] ?? '') !== 'clearance'));
        $this->assertSame(500, (int) collect($period)->where('category', 'topup')->sum('amount'));
    }

    public function test_clearance_keeps_remaining_by_default(): void
    {
        $this->postJson('/api/petty-cash', [
            'employee_id' => $this->employee->id,
            'balance' => 1500,
            'moved_on' => '2026-11-01',
        ])->assertCreated();

        $account = PettyCashAccount::query()->where('employee_id', $this->employee->id)->firstOrFail();
        $this->postJson('/api/expenses', [
            'title' => 'مصروف',
            'category' => 'تشغيل',
            'amount' => 500,
            'spent_on' => '2026-11-05',
            'from_petty_cash' => true,
            'employee_id' => $this->employee->id,
        ])->assertCreated();

        $this->postJson("/api/petty-cash/{$account->id}/clearance", [
            'moved_on' => '2026-11-10',
        ])->assertOk()
            ->assertJsonPath('data.settled_amount', 0)
            ->assertJsonPath('data.carried_amount', 1000)
            ->assertJsonPath('data.topup_amount', 0)
            ->assertJsonPath('data.balance_after', 1000)
            ->assertJsonPath('data.account.balance', 1000);

        $this->assertSame(1000, (int) $account->fresh()->balance);
        $this->assertSame(
            1,
            PettyCashMovement::query()->where('petty_cash_account_id', $account->id)->where('type', 'clearance')->count()
        );
        $this->assertSame(
            1,
            PettyCashMovement::query()
                ->where('petty_cash_account_id', $account->id)
                ->where('type', 'topup')
                ->where('source_type', 'clearance_carry')
                ->count()
        );

        $list = $this->getJson('/api/petty-cash')->assertOk();
        $row = collect($list->json('data'))->firstWhere('id', $account->id);
        $this->assertSame(1000, (int) $row['balance']);
        $this->assertSame(1000, (int) $row['total_topup']);
        $this->assertSame(0, (int) $row['total_spent']);
        $this->assertSame('2026-11-10', $row['last_cleared_on']);
    }

    public function test_clearance_can_top_up_in_same_step(): void
    {
        $this->postJson('/api/petty-cash', [
            'employee_id' => $this->employee->id,
            'balance' => 1000,
            'moved_on' => '2026-11-01',
        ])->assertCreated();

        $account = PettyCashAccount::query()->where('employee_id', $this->employee->id)->firstOrFail();

        $this->postJson("/api/petty-cash/{$account->id}/clearance", [
            'moved_on' => '2026-11-10',
            'balance_after' => 2000,
        ])->assertOk()
            ->assertJsonPath('data.settled_amount', 0)
            ->assertJsonPath('data.carried_amount', 1000)
            ->assertJsonPath('data.topup_amount', 1000)
            ->assertJsonPath('data.balance_after', 2000)
            ->assertJsonPath('data.account.balance', 2000);

        $this->assertSame(2000, (int) $account->fresh()->balance);
        $this->assertSame(
            1,
            PettyCashMovement::query()
                ->where('petty_cash_account_id', $account->id)
                ->where('source_type', 'clearance_topup')
                ->count()
        );

        $dossier = $this->getJson("/api/petty-cash/{$account->id}")->assertOk();
        $this->assertSame(2000, (int) $dossier->json('data.summary.total_topup'));
        $this->assertSame(0, (int) $dossier->json('data.summary.total_spent'));
        $this->assertSame(2000, (int) $dossier->json('data.summary.balance'));
    }

    public function test_clearance_rejects_negative_balance(): void
    {
        $account = PettyCashAccount::query()->create([
            'employee_id' => $this->employee->id,
            'limit_amount' => 0,
            'opening_balance' => 0,
            'balance' => 0,
            'is_active' => true,
        ]);
        PettyCashMovement::query()->create([
            'petty_cash_account_id' => $account->id,
            'type' => 'spend',
            'source_type' => 'expense',
            'amount' => 100,
            'balance_before' => 0,
            'balance_after' => -100,
            'moved_on' => '2026-11-01',
            'performed_by' => $this->admin->id,
            'notes' => 'صرف سالب',
        ]);
        $account->update(['balance' => -100]);

        $this->postJson("/api/petty-cash/{$account->id}/clearance", [
            'moved_on' => '2026-11-10',
        ])->assertStatus(422);
    }

    public function test_clearance_with_zero_balance_still_starts_new_period(): void
    {
        $this->postJson('/api/petty-cash', [
            'employee_id' => $this->employee->id,
            'balance' => 800,
            'moved_on' => '2026-11-01',
        ])->assertCreated();

        $account = PettyCashAccount::query()->where('employee_id', $this->employee->id)->firstOrFail();
        $this->postJson("/api/petty-cash/{$account->id}/move", [
            'type' => 'return',
            'amount' => 800,
            'moved_on' => '2026-11-08',
        ])->assertOk();

        $this->postJson("/api/petty-cash/{$account->id}/clearance", [
            'moved_on' => '2026-11-09',
        ])->assertOk()
            ->assertJsonPath('data.settled_amount', 0)
            ->assertJsonPath('data.account.balance', 0);

        $list = $this->getJson('/api/petty-cash')->assertOk();
        $row = collect($list->json('data'))->firstWhere('id', $account->id);
        $this->assertSame(0, (int) $row['total_topup']);
        $this->assertSame(0, (int) $row['total_spent']);
        $this->assertSame('2026-11-09', $row['last_cleared_on']);
    }
}
