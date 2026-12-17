<?php

namespace App\Console\Commands;

use App\Models\Expense;
use App\Models\OwnerMonthDue;
use App\Models\OwnerPayout;
use App\Models\Payment;
use App\Models\PayrollPayout;
use App\Models\PettyCashMovement;
use App\Services\Accounting\AccountingReviewService;
use App\Services\Accounting\AccountingService;
use App\Services\Accounting\PaymentMethodNormalizer;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * فحص سلامة الحسابات — قراءة فقط (ك٫١): لا يكتب ولا يعدّل أي سجل.
 * يطبع أرقام الشهور الأخيرة وعدّاد كل فحص مع أمثلة معرّفات عند وجود مشكلة.
 */
class AuditAccountingIntegrityCommand extends Command
{
    protected $signature = 'accounting:audit-integrity
        {--months=3 : عدد الشهور الأخيرة المطبوعة}
        {--samples=5 : أقصى عدد معرّفات مثال لكل فحص}
        {--strict : إرجاع كود فشل عند وجود أي ملاحظة (للنشر/CI)}';

    protected $description = 'فحص سلامة الحسابات والأرقام (قراءة فقط · بلا تعديل بيانات)';

    public function handle(AccountingService $accounting, PaymentMethodNormalizer $methods, AccountingReviewService $review): int
    {
        $samples = max(1, (int) $this->option('samples'));
        $months = max(1, (int) $this->option('months'));

        $this->info('== أرقام الشهور (من نفس معادلة بطاقة الشهر) ==');
        $overview = $accounting->overview();
        $rows = [];
        $formulaBroken = 0;
        $currentYm = now(config('app.timezone'))->format('Y-m');
        $pastOrCurrent = array_values(array_filter(
            $overview['months'],
            fn (array $m) => sprintf('%04d-%02d', $m['year'], $m['month']) <= $currentYm,
        ));
        foreach (array_slice($pastOrCurrent, 0, $months) as $m) {
            $expected = (int) $m['net_collected'] - (int) $m['expenses'] - (int) $m['payroll_paid']
                - (int) ($m['salary_advances'] ?? 0) - (int) $m['owners_paid'];
            if ($expected !== (int) $m['net_operating']) {
                $formulaBroken++;
            }
            $rows[] = [
                sprintf('%04d-%02d', $m['year'], $m['month']),
                $m['rent_revenue'], $m['fees_revenue'], $m['net_collected'], $m['uncollected'],
                $m['expenses'], $m['payroll_paid'], $m['salary_advances'] ?? 0, $m['owners_paid'], $m['net_operating'],
            ];
        }
        $this->table(
            ['شهر', 'إيجار', 'رسوم', 'صافي محصّل', 'فرق الشهر', 'مصروفات', 'رواتب', 'سلف', 'ملاك', 'صافي'],
            $rows,
        );

        $this->info('== الفحوصات ==');
        $checks = [
            'قيود يومية غير متوازنة' => $this->unbalancedEntries($samples),
            'دفعات نقدية لعقود بلا قيد payment:{id}' => $this->paymentsWithoutJournal($methods, $samples),
            'دفعات تأمين/رصيد (deposit|credit) لها قيد (المفروض لا)' => $this->memoPaymentsWithJournal($samples),
            'مصروفات بلا قيد (expense: أو custody_spend:expense:)' => $this->expensesWithoutJournal($samples),
            'مصروفات عهدة بلا حركة خصم' => $this->pettyExpensesWithoutMovement($samples),
            'صرف ملاك بلا شهر تسوية (for_month)' => $this->count(
                OwnerPayout::query()->where(function ($q) {
                    $q->whereNull('for_month')->orWhereNotIn('kind', ['settlement', 'draw']);
                }),
                $samples,
            ),
            'صرف رواتب بلا شهر تسوية (for_month)' => $this->count(
                PayrollPayout::query()->whereNull('for_month'),
                $samples,
            ),
            'استحقاقات ملاك قديمة متبقية (owner_month_dues)' => $this->count(OwnerMonthDue::query(), $samples),
        ];

        foreach ($review->invariantChecks() as $inv) {
            $checks[$inv['title']] = [$inv['count'], $inv['samples']];
        }

        $accrualNet = $accounting->ownerAccrualExpenseNet();
        $out = [];
        $problems = 0;
        foreach ($checks as $label => [$n, $ids]) {
            $problems += $n > 0 ? 1 : 0;
            $out[] = [$n === 0 ? 'OK' : 'تحقق', $label, $n, implode(',', $ids)];
        }
        $out[] = [$accrualNet === 0 ? 'OK' : 'تحقق', 'صافي استحقاق الملاك القديم على 5200 (المفروض 0 بعد التنظيف)', $accrualNet, ''];
        $out[] = [$formulaBroken === 0 ? 'OK' : 'تحقق', 'شهور لا يطابق صافيها المعادلة', $formulaBroken, ''];
        $problems += ($accrualNet !== 0 ? 1 : 0) + ($formulaBroken > 0 ? 1 : 0);

        $this->table(['حالة', 'الفحص', 'العدد', 'أمثلة (id)'], $out);
        $this->printExpenseDetails('مصروفات بلا قيد — تفاصيل', $checks['مصروفات بلا قيد (expense: أو custody_spend:expense:)'][1]);
        $this->printExpenseDetails('مصروفات عهدة بلا حركة خصم — تفاصيل', $checks['مصروفات عهدة بلا حركة خصم'][1]);
        $this->line($problems === 0 ? 'النتيجة: لا ملاحظات.' : "النتيجة: {$problems} فحص يحتاج مراجعة (القراءة فقط — لم يُعدَّل شيء).");

        return $problems > 0 && $this->option('strict') ? self::FAILURE : self::SUCCESS;
    }

    /**
     * @param  list<int>  $ids
     */
    private function printExpenseDetails(string $title, array $ids): void
    {
        if ($ids === []) {
            return;
        }
        $this->line("-- {$title} (id · تاريخ · مبلغ · تصنيف · عهدة؟ · موظف · عربية · مرتبط بأمر شغل؟)");
        foreach (Expense::query()->whereIn('id', $ids)->orderBy('id')->get() as $e) {
            $this->line(sprintf(
                '#%d · %s · %d · %s · %s · emp=%s · veh=%s · wo=%s',
                $e->id,
                $e->spent_on?->toDateString() ?? '—',
                (int) $e->amount,
                (string) ($e->category ?: '—'),
                $e->from_petty_cash ? 'عهدة' : 'نقدي',
                $e->employee_id ?? '—',
                $e->vehicle_id ?? '—',
                $e->work_order_id ?? '—',
            ));
        }
    }

    /**
     * @return array{0:int,1:list<int>}
     */
    private function count($query, int $samples): array
    {
        return [(int) (clone $query)->count(), (clone $query)->limit($samples)->pluck('id')->map(fn ($v) => (int) $v)->all()];
    }

    /**
     * @return array{0:int,1:list<int>}
     */
    private function unbalancedEntries(int $samples): array
    {
        $base = DB::table('journal_lines')
            ->join('journal_entries', 'journal_entries.id', '=', 'journal_lines.journal_entry_id')
            ->whereNull('journal_lines.deleted_at')
            ->whereNull('journal_entries.deleted_at')
            ->groupBy('journal_lines.journal_entry_id')
            ->havingRaw('SUM(journal_lines.debit) <> SUM(journal_lines.credit)');

        $ids = (clone $base)->pluck('journal_lines.journal_entry_id')->map(fn ($v) => (int) $v)->all();

        return [count($ids), array_slice($ids, 0, $samples)];
    }

    /**
     * @return array{0:int,1:list<int>}
     */
    private function paymentsWithoutJournal(PaymentMethodNormalizer $methods, int $samples): array
    {
        $journaled = DB::table('journal_entries')
            ->whereNull('deleted_at')
            ->where('source', 'like', 'payment:%')
            ->pluck('source')
            ->map(fn ($s) => (int) substr((string) $s, strlen('payment:')))
            ->flip();

        $missing = [];
        foreach (Payment::query()->cashMovement()->where('link_type', 'contract')->orderBy('id')->get(['id', 'method']) as $p) {
            if (in_array($methods->canonical((string) $p->method), ['deposit', 'credit'], true)) {
                continue;
            }
            if (! isset($journaled[(int) $p->id])) {
                $missing[] = (int) $p->id;
            }
        }

        return [count($missing), array_slice($missing, 0, $samples)];
    }

    /**
     * @return array{0:int,1:list<int>}
     */
    private function memoPaymentsWithJournal(int $samples): array
    {
        $memoIds = Payment::query()
            ->where(function ($q) {
                $q->where('link_type', 'deposit')
                    ->orWhereIn('method', ['deposit', 'credit', 'تأمين', 'رصيد', 'رصيد دائن']);
            })
            ->pluck('id')
            ->map(fn ($v) => (int) $v)
            ->all();
        if ($memoIds === []) {
            return [0, []];
        }
        $sources = array_map(fn (int $id) => 'payment:'.$id, $memoIds);
        $hits = [];
        foreach (array_chunk($sources, 500) as $chunk) {
            foreach (DB::table('journal_entries')->whereNull('deleted_at')->whereIn('source', $chunk)->pluck('source') as $s) {
                $hits[] = (int) substr((string) $s, strlen('payment:'));
            }
        }

        return [count($hits), array_slice($hits, 0, $samples)];
    }

    /**
     * @return array{0:int,1:list<int>}
     */
    private function expensesWithoutJournal(int $samples): array
    {
        $have = DB::table('journal_entries')
            ->whereNull('deleted_at')
            ->where(function ($q) {
                $q->where('source', 'like', 'expense:%')->orWhere('source', 'like', 'custody_spend:expense:%');
            })
            ->pluck('source')
            ->map(fn ($s) => (int) preg_replace('/^(custody_spend:)?expense:/', '', (string) $s))
            ->flip();

        // مرايا العهدة: القيد على حركة العهدة (custody_spend:wol|pcm أو استلام مخزون) لا على expense:{id}.
        $mirrors = PettyCashMovement::query()->whereNotNull('expense_id')->pluck('expense_id')->flip();

        $missing = [];
        foreach (Expense::query()->orderBy('id')->get(['id', 'amount']) as $e) {
            if ((int) $e->amount > 0 && ! isset($have[(int) $e->id]) && ! isset($mirrors[(int) $e->id])) {
                $missing[] = (int) $e->id;
            }
        }

        return [count($missing), array_slice($missing, 0, $samples)];
    }

    /**
     * @return array{0:int,1:list<int>}
     */
    private function pettyExpensesWithoutMovement(int $samples): array
    {
        $linked = PettyCashMovement::query()->whereNotNull('expense_id')->pluck('expense_id')->flip();
        $missing = [];
        foreach (Expense::query()->where('from_petty_cash', true)->whereNotNull('employee_id')->orderBy('id')->get(['id']) as $e) {
            if (! isset($linked[(int) $e->id])) {
                $missing[] = (int) $e->id;
            }
        }

        return [count($missing), array_slice($missing, 0, $samples)];
    }
}
