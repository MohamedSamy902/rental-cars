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
}
