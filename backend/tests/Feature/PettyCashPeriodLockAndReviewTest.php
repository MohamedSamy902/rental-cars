<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Employee;
use App\Models\Permission;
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

class PettyCashPeriodLockAndReviewTest extends TestCase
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
            'center_name' => 'اختبار فترات العهدة',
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
            'name' => 'هيثم مراجعة',
            'job_title' => 'أمين عهدة',
            'hired_on' => now()->toDateString(),
            'base_salary' => 5000,
            'status' => 'active',
        ]);
    }

    public function test_periods_split_after_clearance_and_lock_prior_expense(): void
    {
        $this->postJson('/api/petty-cash', [
            'employee_id' => $this->employee->id,
            'balance' => 2000,
            'moved_on' => '2026-11-01',
        ])->assertCreated();

        $account = PettyCashAccount::query()->where('employee_id', $this->employee->id)->firstOrFail();

        $expenseRes = $this->postJson('/api/expenses', [
            'title' => 'بنزين قبل التصفية',
            'amount' => 400,
            'spent_on' => '2026-11-05',
            'from_petty_cash' => true,
            'employee_id' => $this->employee->id,
            'category' => 'تشغيل',
        ])->assertCreated();
        $lockedExpenseId = (int) $expenseRes->json('data.id');

        $this->postJson("/api/petty-cash/{$account->id}/clearance", [
            'moved_on' => '2026-11-10',
            'balance_after' => 0,
        ])->assertOk();

        $cleared = $this->getJson("/api/petty-cash/{$account->id}")->assertOk();
        $this->assertSame(0, (int) $cleared->json('data.summary.balance'));
        $this->assertSame('2026-11-10', $cleared->json('data.summary.last_cleared_on'));

        $this->postJson('/api/expenses', [
            'title' => 'بنزين بعد التصفية',
            'amount' => 250,
            'spent_on' => '2026-11-12',
            'from_petty_cash' => true,
            'employee_id' => $this->employee->id,
            'category' => 'تشغيل',
        ])->assertCreated();

        $show = $this->getJson("/api/petty-cash/{$account->id}")->assertOk();
        $periods = $show->json('data.periods');
        $this->assertIsArray($periods);
        $this->assertGreaterThanOrEqual(2, count($periods));
        $this->assertSame('open', $periods[0]['status']);
        $this->assertSame(250, (int) $periods[0]['spend_total']);
        $this->assertSame('locked', $periods[1]['status']);
        $this->assertSame(400, (int) $periods[1]['spend_total']);
        $this->assertSame(-250, (int) $show->json('data.summary.balance'));
        $this->assertSame('2026-11-10', $show->json('data.summary.last_cleared_on'));
        $this->assertGreaterThanOrEqual(1, (int) $show->json('data.summary.movements_after_clearance'));

        // مصروف الفترة المقفولة: السوبر أدمن يملك صلاحية التجاوز ويُسجَّل audit خاص
        $this->putJson("/api/expenses/{$lockedExpenseId}", [
            'title' => 'بنزين قبل التصفية (معدّل)',
            'amount' => 410,
            'spent_on' => '2026-11-05',
            'from_petty_cash' => true,
            'employee_id' => $this->employee->id,
            'category' => 'تشغيل',
        ])->assertOk();

        $this->assertTrue(
            AuditLog::query()
                ->where('action', 'expense_updated_locked_period')
                ->where('record_id', $lockedExpenseId)
                ->exists()
        );

        // تاريخ داخل فترة مقفولة يُرفض لمن بلا صلاحية تجاوز
        $clerkRole = Role::query()->create([
            'name' => 'period_clerk_'.uniqid(),
            'label' => 'موظف بلا تجاوز فترة',
        ]);
        $clerkRole->permissions()->sync(
            Permission::query()->whereIn('key', ['expenses.create', 'expenses.view', 'expenses.update'])->pluck('id')
        );
        $clerk = User::factory()->create([
            'role_id' => $clerkRole->id,
            'employee_id' => $this->employee->id,
            'password' => Hash::make('password'),
            'is_active' => true,
        ]);
        Sanctum::actingAs($clerk);

        $this->postJson('/api/expenses', [
            'title' => 'محاولة فترة مقفولة',
            'amount' => 50,
            'spent_on' => '2026-11-08',
            'from_petty_cash' => true,
            'category' => 'تشغيل',
        ])->assertStatus(422);

        Sanctum::actingAs($this->admin);
    }

    public function test_employee_custody_review_shows_claimed_delta_for_missing_spend(): void
    {
        $this->postJson('/api/petty-cash', [
            'employee_id' => $this->employee->id,
            'balance' => 1000,
            'moved_on' => '2026-12-01',
        ])->assertCreated();

        $this->postJson('/api/expenses', [
            'title' => 'مصروف مسجّل',
            'amount' => 210,
            'spent_on' => '2026-12-03',
            'from_petty_cash' => true,
            'employee_id' => $this->employee->id,
            'category' => 'تشغيل',
        ])->assertCreated();

        $dossier = $this->getJson("/api/employees/{$this->employee->id}")->assertOk();
        $this->assertSame(210, (int) $dossier->json('data.custody_review.spent_since_last_clearance'));
        $this->assertSame(0, (int) $dossier->json('data.custody_review.spent_before_last_clearance'));

        $review = $this->getJson("/api/employees/{$this->employee->id}/custody-review?claimed_spent=790")
            ->assertOk();
        $this->assertSame(210, (int) $review->json('data.spent_since_last_clearance'));
        $this->assertSame(790, (int) $review->json('data.claimed_spent'));
        $this->assertSame(-580, (int) $review->json('data.claimed_delta'));
        $this->assertStringContainsString('المُدعى أعلى من المسجّل', (string) $review->json('data.claimed_delta_label'));

        $report = $this->getJson("/api/reports/employee-expenses?employee_id={$this->employee->id}")
            ->assertOk();
        $this->assertNotEmpty($report->json('data.selected.periods'));
        $this->assertSame('open', $report->json('data.selected.periods.0.status'));
    }

    public function test_ledger_and_expenses_expose_clearance_number(): void
    {
        $this->postJson('/api/petty-cash', [
            'employee_id' => $this->employee->id,
            'balance' => 1000,
            'moved_on' => '2026-12-01',
        ])->assertCreated();
        $account = PettyCashAccount::query()->where('employee_id', $this->employee->id)->firstOrFail();

        $expenseRes = $this->postJson('/api/expenses', [
            'title' => 'قبل رقم التصفية',
            'amount' => 120,
            'spent_on' => '2026-12-02',
            'from_petty_cash' => true,
            'employee_id' => $this->employee->id,
            'category' => 'تشغيل',
        ])->assertCreated();
        $expenseId = (int) $expenseRes->json('data.id');

        $this->postJson("/api/petty-cash/{$account->id}/clearance", [
            'moved_on' => '2026-12-04',
            'balance_after' => 0,
        ])->assertOk();

        $clearanceId = (int) PettyCashMovement::query()
            ->where('petty_cash_account_id', $account->id)
            ->where('type', 'clearance')
            ->value('id');

        $ledger = $this->getJson("/api/petty-cash/{$account->id}")->assertOk();
        $settledRow = collect($ledger->json('data.ledger'))
            ->first(fn ($row) => ($row['expense']['id'] ?? null) === $expenseId
                || str_contains((string) ($row['label'] ?? ''), 'قبل رقم التصفية'));
        $this->assertNotNull($settledRow);
        $this->assertSame('settled', $settledRow['clearance_status']);
        $this->assertSame($clearanceId, (int) $settledRow['clearance_no']);
        $this->assertStringContainsString((string) $clearanceId, (string) $settledRow['clearance_label']);

        $this->postJson('/api/expenses', [
            'title' => 'بعد التصفية مفتوح',
            'amount' => 40,
            'spent_on' => '2026-12-05',
            'from_petty_cash' => true,
            'employee_id' => $this->employee->id,
            'category' => 'تشغيل',
        ])->assertCreated();

        $list = $this->getJson("/api/expenses?employee_id={$this->employee->id}&per_page=50")->assertOk();
        $rows = collect($list->json('data'));
        $closed = $rows->firstWhere('id', $expenseId);
        $this->assertSame('settled', $closed['clearance_status']);
        $this->assertSame($clearanceId, (int) $closed['clearance_no']);
        $open = $rows->firstWhere('title', 'بعد التصفية مفتوح');
        $this->assertSame('open', $open['clearance_status']);
        $this->assertNull($open['clearance_no']);
    }

    public function test_clearance_to_zero_balance_still_allowed(): void
    {
        $this->postJson('/api/petty-cash', [
            'employee_id' => $this->employee->id,
            'balance' => 500,
            'moved_on' => '2026-12-01',
        ])->assertCreated();
        $account = PettyCashAccount::query()->where('employee_id', $this->employee->id)->firstOrFail();

        $this->postJson("/api/petty-cash/{$account->id}/clearance", [
            'moved_on' => '2026-12-05',
            'balance_after' => 0,
        ])->assertOk()
            ->assertJsonPath('data.account.balance', 0);

        $this->assertSame(
            1,
            PettyCashMovement::query()->where('petty_cash_account_id', $account->id)->where('type', 'clearance')->count()
        );
        $this->assertSame(0, (int) $account->fresh()->balance);
    }
}
