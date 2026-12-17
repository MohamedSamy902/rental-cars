<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Models\Payment;
use App\Services\Accounting\AccountingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AuditAccountingIntegrityCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_audit_flags_problems_and_never_writes(): void
    {
        app(AccountingService::class)->ensureChartOfAccounts();
        $cash = Account::query()->where('code', '1000')->firstOrFail();

        $entry = JournalEntry::query()->create([
            'entry_date' => now()->toDateString(), 'narration' => 'غير متوازن', 'source' => 'audit-test-unbalanced',
        ]);
        JournalLine::query()->create(['journal_entry_id' => $entry->id, 'account_id' => $cash->id, 'debit' => 500, 'credit' => 0]);

        Payment::query()->create([
            'amount' => 300, 'paid_at' => now(), 'method' => 'cash', 'direction' => 'in',
            'reference' => 'NO-JOURNAL', 'link_type' => 'contract', 'link_id' => 1,
        ]);

        $before = [
            'entries' => DB::table('journal_entries')->count(),
            'lines' => DB::table('journal_lines')->count(),
            'payments' => DB::table('payments')->count(),
            'audit' => DB::table('audit_logs')->count(),
        ];

        $this->artisan('accounting:audit-integrity')
            ->expectsOutputToContain('قيود يومية غير متوازنة')
            ->expectsOutputToContain('فحص يحتاج مراجعة')
            ->assertSuccessful();

        $this->assertSame($before, [
            'entries' => DB::table('journal_entries')->count(),
            'lines' => DB::table('journal_lines')->count(),
            'payments' => DB::table('payments')->count(),
            'audit' => DB::table('audit_logs')->count(),
        ]);
    }

    public function test_audit_reports_clean_on_empty_books(): void
    {
        app(AccountingService::class)->ensureChartOfAccounts();

        $this->artisan('accounting:audit-integrity')
            ->expectsOutputToContain('لا ملاحظات')
            ->assertSuccessful();
    }

    public function test_petty_mirror_expense_is_not_flagged_but_orphan_expense_is_listed(): void
    {
        app(AccountingService::class)->ensureChartOfAccounts();
        $emp = \App\Models\Employee::query()->create(['name' => 'موظف فحص', 'status' => 'active']);
        $acc = \App\Models\PettyCashAccount::query()->create([
            'employee_id' => $emp->id, 'limit_amount' => 1000, 'opening_balance' => 0, 'balance' => 0, 'is_active' => true,
        ]);

        $mirror = \App\Models\Expense::query()->create([
            'title' => 'مرآة', 'category' => 'صيانة', 'amount' => 250, 'spent_on' => now()->toDateString(),
            'payment_method' => 'petty_cash', 'from_petty_cash' => true, 'employee_id' => $emp->id,
        ]);
        \App\Models\PettyCashMovement::query()->create([
            'petty_cash_account_id' => $acc->id, 'type' => 'spend', 'source_type' => 'work_order',
            'amount' => 250, 'moved_on' => now()->toDateString(), 'expense_id' => $mirror->id,
        ]);
        $orphan = \App\Models\Expense::query()->create([
            'title' => 'يتيم', 'category' => 'تشغيل', 'amount' => 90, 'spent_on' => now()->toDateString(),
            'payment_method' => 'cash', 'from_petty_cash' => false,
        ]);

        $this->artisan('accounting:audit-integrity')
            ->doesntExpectOutputToContain('#'.$mirror->id.' ·')
            ->expectsOutputToContain('#'.$orphan->id.' ·')
            ->assertSuccessful();
    }
}
