<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Customer;
use App\Models\Employee;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Models\Payment;
use App\Models\SalaryAdvance;
use App\Services\Accounting\AccountingReviewService;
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

    public function test_strict_mode_fails_only_when_problems_exist(): void
    {
        app(AccountingService::class)->ensureChartOfAccounts();

        $this->artisan('accounting:audit-integrity', ['--strict' => true])->assertSuccessful();

        Payment::query()->create([
            'amount' => 300, 'paid_at' => now(), 'method' => 'cash', 'direction' => 'in',
            'reference' => 'NO-JOURNAL', 'link_type' => 'contract', 'link_id' => 1,
        ]);

        $this->artisan('accounting:audit-integrity', ['--strict' => true])->assertFailed();
        $this->artisan('accounting:audit-integrity')->assertSuccessful();
    }

    public function test_empty_contract_close_without_fees_is_not_flagged_as_orphan(): void
    {
        JournalEntry::query()->create([
            'entry_date' => now()->toDateString(),
            'narration' => 'إقفال بلا رسوم',
            'source' => 'contract_close:9001',
        ]);

        $keys = collect(app(AccountingReviewService::class)->invariantChecks())->keyBy('key');
        $this->assertSame(0, $keys['entries_without_lines']['count']);
    }

    public function test_empty_non_close_journal_is_flagged(): void
    {
        JournalEntry::query()->create([
            'entry_date' => now()->toDateString(),
            'narration' => 'قيد فارغ غير إقفال',
            'source' => 'payment:888888',
        ]);

        $keys = collect(app(AccountingReviewService::class)->invariantChecks())->keyBy('key');
        $this->assertSame(1, $keys['entries_without_lines']['count']);
    }

    public function test_audit_flags_orphan_journals_missing_parity_and_credit_mismatch(): void
    {
        app(AccountingService::class)->ensureChartOfAccounts();
        $cash = Account::query()->where('code', '1000')->firstOrFail();

        $orphan = JournalEntry::query()->create([
            'entry_date' => now()->toDateString(), 'narration' => 'يتيم', 'source' => 'payment:999999',
        ]);
        JournalLine::query()->create(['journal_entry_id' => $orphan->id, 'account_id' => $cash->id, 'debit' => 10, 'credit' => 0]);
        JournalLine::query()->create(['journal_entry_id' => $orphan->id, 'account_id' => $cash->id, 'debit' => 0, 'credit' => 10]);

        SalaryAdvance::query()->create([
            'employee_id' => Employee::query()->create(['name' => 'م', 'base_salary' => 1000, 'status' => 'active'])->id,
            'amount' => 200, 'advanced_on' => now()->toDateString(), 'method' => 'cash',
        ]);
        Customer::query()->create([
            'full_name' => 'عميل رصيد', 'phone' => '01012121212', 'birth_date' => '1990-01-01',
            'license_number' => 'L-AUD', 'license_expires_on' => now()->addYear()->toDateString(),
            'status' => 'active', 'credit_balance' => 300,
        ]);

        $keys = collect(app(AccountingReviewService::class)->invariantChecks())->keyBy('key');
        $this->assertSame(1, $keys['orphan_payment_entries']['count']);
        $this->assertSame(1, $keys['salary_advances_without_journal']['count']);
        $this->assertSame(300, $keys['credit_balance_mismatch']['amount']);

        $this->artisan('accounting:audit-integrity', ['--strict' => true])
            ->expectsOutputToContain('قيود payment:* لدفعات')
            ->assertFailed();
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
