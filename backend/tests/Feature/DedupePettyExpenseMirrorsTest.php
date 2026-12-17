<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Employee;
use App\Models\Expense;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Models\PettyCashAccount;
use App\Models\PettyCashMovement;
use App\Models\TenantSetting;
use App\Services\Accounting\AccountingService;
use App\Support\PermissionCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DedupePettyExpenseMirrorsTest extends TestCase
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
            'center_name' => 'اختبار إزالة المرآة',
            'feature_flags' => ['petty_cash' => true],
            'operational' => [],
        ]);
        $this->employee = Employee::query()->create([
            'name' => 'موظف مرآة مكررة',
            'status' => 'active',
        ]);
        $this->account = PettyCashAccount::query()->create([
            'employee_id' => $this->employee->id,
            'limit_amount' => 0,
            'opening_balance' => 5000,
            'balance' => 3100,
            'is_active' => true,
        ]);
    }

    public function test_duplicate_mirror_is_soft_deleted_and_movement_relinked_to_original(): void
    {
        [$original, $mirror, $movement] = $this->duplicatePair(1900, 'تحويل تجريبي');

        $this->artisan('expenses:dedupe-petty-mirrors', ['--apply' => true, '--force' => true])
            ->assertSuccessful();

        $this->assertSame($original->id, (int) $movement->fresh()->expense_id);
        $this->assertNotNull($mirror->fresh()->deleted_at);
        $this->assertNull($original->fresh()->deleted_at);
        $this->assertSame(3100, (int) $this->account->fresh()->balance);
        $this->assertSame(1, Expense::query()->where('amount', 1900)->count());

        $this->artisan('expenses:dedupe-petty-mirrors', ['--apply' => true, '--force' => true])
            ->expectsOutputToContain('لا مرايا مصروف مكررة')
            ->assertSuccessful();
    }

    public function test_unrelated_expense_is_left_untouched(): void
    {
        $kept = Expense::query()->create([
            'title' => 'مصروف عادي',
            'category' => 'تشغيل',
            'amount' => 400,
            'spent_on' => '2026-12-04',
            'payment_method' => 'cash',
            'from_petty_cash' => false,
            'employee_id' => $this->employee->id,
        ]);

        $this->artisan('expenses:dedupe-petty-mirrors', ['--apply' => true, '--force' => true])
            ->assertSuccessful();

        $this->assertNull($kept->fresh()->deleted_at);
        $this->assertSame(1, Expense::query()->count());
    }

    public function test_backfill_links_existing_original_instead_of_creating_a_second_row(): void
    {
        $original = $this->originalExpense(250, 'صرف قائم', '2026-12-05');
        $movement = PettyCashMovement::query()->create([
            'petty_cash_account_id' => $this->account->id,
            'type' => 'spend',
            'source_type' => 'expense',
            'amount' => 250,
            'moved_on' => '2026-12-05',
            'notes' => 'مصروف: صرف قائم',
        ]);

        $this->artisan('expenses:backfill-from-petty-spends', ['--apply' => true, '--force' => true])
            ->assertSuccessful();

        $this->assertSame($original->id, (int) $movement->fresh()->expense_id);
        $this->assertSame(1, Expense::query()->count());
    }

    /**
     * @return array{0: Expense, 1: Expense, 2: PettyCashMovement}
     */
    private function duplicatePair(int $amount, string $title): array
    {
        $original = $this->originalExpense($amount, $title, '2026-12-03');
        $mirror = Expense::query()->create([
            'title' => 'مصروف: '.$title,
            'category' => 'تشغيل',
            'amount' => $amount,
            'spent_on' => '2026-12-03',
            'payment_method' => 'petty_cash',
            'from_petty_cash' => true,
            'employee_id' => $this->employee->id,
        ]);
        $movement = PettyCashMovement::query()->create([
            'petty_cash_account_id' => $this->account->id,
            'type' => 'spend',
            'source_type' => 'expense',
            'amount' => $amount,
            'moved_on' => '2026-12-03',
            'expense_id' => $mirror->id,
            'notes' => 'مصروف: '.$title,
        ]);

        return [$original, $mirror, $movement];
    }

    private function originalExpense(int $amount, string $title, string $on): Expense
    {
        $expense = Expense::query()->create([
            'title' => $title,
            'category' => 'تشغيل',
            'amount' => $amount,
            'spent_on' => $on,
            'payment_method' => 'petty_cash',
            'from_petty_cash' => true,
            'employee_id' => $this->employee->id,
        ]);
        $expenseAcc = Account::query()->where('code', '5100')->firstOrFail();
        $custody = Account::query()->where('code', '1500')->firstOrFail();
        $entry = JournalEntry::query()->create([
            'entry_date' => $on,
            'narration' => 'مصروف من العهدة',
            'source' => 'custody_spend:expense:'.$expense->id,
        ]);
        JournalLine::query()->create([
            'journal_entry_id' => $entry->id, 'account_id' => $expenseAcc->id, 'debit' => $amount, 'credit' => 0,
        ]);
        JournalLine::query()->create([
            'journal_entry_id' => $entry->id, 'account_id' => $custody->id, 'debit' => 0, 'credit' => $amount,
        ]);

        return $expense;
    }
}
