<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Models\Payment;
use App\Services\Accounting\AccountingReviewService;
use App\Services\Accounting\AccountingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AccountingReviewReportCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_review_measures_known_issues_and_never_writes(): void
    {
        app(AccountingService::class)->ensureChartOfAccounts();
        $cash = Account::query()->where('code', '1000')->firstOrFail();
        $entry = JournalEntry::query()->create([
            'entry_date' => now()->toDateString(), 'narration' => 'غير متوازن', 'source' => 'review-unbalanced',
        ]);
        JournalLine::query()->create(['journal_entry_id' => $entry->id, 'account_id' => $cash->id, 'debit' => 700, 'credit' => 0]);

        Payment::query()->create([
            'amount' => 1200, 'paid_at' => now(), 'method' => 'deposit', 'direction' => 'in',
            'reference' => 'MANUAL', 'link_type' => 'contract', 'link_id' => 9,
        ]);
        Payment::query()->create([
            'amount' => 50, 'paid_at' => now(), 'method' => 'cash', 'direction' => 'in',
            'link_type' => 'vehicle', 'link_id' => 3,
        ]);

        $before = [
            DB::table('journal_entries')->count(),
            DB::table('journal_lines')->count(),
            DB::table('payments')->count(),
            DB::table('audit_logs')->count(),
        ];

        $byKey = collect(app(AccountingReviewService::class)->checks())->keyBy('key');
        $this->assertSame(1, $byKey['unbalanced_entries']['count']);
        $this->assertSame(700, $byKey['unbalanced_entries']['amount']);
        $this->assertSame(1, $byKey['deposit_memo_not_deduction']['count']);
        $this->assertSame(1200, $byKey['deposit_memo_not_deduction']['amount']);
        $this->assertSame(1, $byKey['vehicle_linked_cash']['count']);
        $this->assertSame(0, $byKey['overpaid_contracts']['count']);

        $this->artisan('accounting:review-report', ['--month' => now()->format('Y-m')])
            ->expectsOutputToContain('قيود غير متوازنة')
            ->expectsOutputToContain('مقارنة أرقام')
            ->assertSuccessful();

        $this->assertSame($before, [
            DB::table('journal_entries')->count(),
            DB::table('journal_lines')->count(),
            DB::table('payments')->count(),
            DB::table('audit_logs')->count(),
        ]);
    }

    public function test_review_rejects_bad_month_format(): void
    {
        $this->artisan('accounting:review-report', ['--month' => '2026/12'])->assertFailed();
    }
}
