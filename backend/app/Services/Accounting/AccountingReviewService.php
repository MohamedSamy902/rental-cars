<?php

namespace App\Services\Accounting;

use App\Models\Contract;
use App\Models\Customer;
use App\Models\Expense;
use App\Models\OwnerPayout;
use App\Models\Payment;
use App\Models\PayrollLine;
use App\Models\PayrollPayout;
use App\Models\PettyCashAccount;
use App\Models\SalaryAdvance;
use App\Models\VehicleTrackerSimRecharge;
use App\Models\WorkOrder;
use App\Services\Contracts\ContractLedgerMath;
use App\Services\Operations\PettyCashService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * مراجعة محاسبية للقراءة فقط (ك٫١): تقيس حجم كل ملاحظة معروفة على البيانات الحالية
 * (عدد الحالات + مجموع المبلغ + أمثلة معرّفات) دون أي كتابة أو إعادة احتساب.
 */
class AccountingReviewService
{
    private const SAMPLE_LIMIT = 5;

    public function __construct(
        private readonly ContractLedgerMath $ledgerMath,
        private readonly PettyCashService $pettyCash,
        private readonly AccountingService $accounting,
        private readonly MonthLedgerService $monthLedger,
        private readonly ProfitabilityService $profitability,
    ) {}

    /**
     * @return list<array{group:string,key:string,title:string,count:int,amount:int,samples:list<int>}>
     */
    /** مفاتيح فحوص «ثوابت» يجب أن تكون صفراً دائماً (تُستخدم في accounting:audit-integrity). */
    public const INVARIANT_KEYS = [
        'entries_without_lines',
        'orphan_payment_entries',
        'credit_balance_mismatch',
        'petty_balance_mismatch',
        'duplicate_payroll_lines',
        'payroll_payouts_without_journal',
        'salary_advances_without_journal',
        'owner_payouts_without_journal',
    ];

    /**
     * @return list<array{group:string,key:string,title:string,count:int,amount:int,samples:list<int>}>
     */
    public function invariantChecks(): array
    {
        return array_values(array_filter(
            $this->checks(),
            fn (array $c) => in_array($c['key'], self::INVARIANT_KEYS, true),
        ));
    }

    public function checks(): array
    {
        return [
            ...$this->journalChecks(),
            ...$this->journalParityChecks(),
            ...$this->contractChecks(),
            ...$this->paymentChecks(),
            ...$this->depositAndCreditChecks(),
            ...$this->payrollChecks(),
            ...$this->costChecks(),
            ...$this->pettyCashChecks(),
            ...$this->datingChecks(),
        ];
    }

    /**
     * مقارنة رقم شهر واحد بين الشاشات (قراءة فقط).
     *
     * @return list<array{concept:string,source:string,value:int}>
     */
    public function monthComparison(int $year, int $month): array
    {
        $ym = sprintf('%04d-%02d', $year, $month);
        $start = Carbon::create($year, $month, 1)->startOfMonth();
        $end = $start->copy()->endOfMonth();

        $card = collect($this->accounting->overview()['months'])
            ->first(fn (array $m) => (int) $m['year'] === $year && (int) $m['month'] === $month);
        $ledger = $this->monthLedger->build($year, $month)['summary'];

        $journal = fn (array $codes): int => (int) DB::table('journal_lines')
            ->join('journal_entries', 'journal_entries.id', '=', 'journal_lines.journal_entry_id')
            ->join('accounts', 'accounts.id', '=', 'journal_lines.account_id')
            ->whereNull('journal_lines.deleted_at')
            ->whereNull('journal_entries.deleted_at')
            ->whereIn('accounts.code', $codes)
            ->whereBetween('journal_entries.entry_date', [$start->toDateString(), $end->toDateString()])
            ->selectRaw('COALESCE(SUM(journal_lines.credit), 0) - COALESCE(SUM(journal_lines.debit), 0) as v')
            ->value('v');

        $live = $this->profitability->computeMonthSnapshotLive($start);
        $snap = $this->profitability->monthSnapshot($start);

        $rows = [];
        foreach (['rent_revenue', 'fees_revenue', 'net_collected', 'uncollected', 'expenses', 'payroll_paid', 'owners_paid', 'salary_advances', 'net_operating'] as $k) {
            $rows[] = ['concept' => $k, 'source' => "بطاقة الحسابات {$ym}", 'value' => (int) ($card[$k] ?? 0)];
            $rows[] = ['concept' => $k, 'source' => "دفتر الشهر {$ym}", 'value' => (int) ($ledger[$k] ?? 0)];
        }
        $rows[] = ['concept' => 'rent_revenue', 'source' => 'قيود 4000 مباشرة', 'value' => $journal(['4000'])];
        $rows[] = ['concept' => 'fees_revenue', 'source' => 'قيود 4100-4400 مباشرة', 'value' => $journal(['4100', '4200', '4300', '4400'])];
        foreach (['revenue', 'maintenance', 'expenses', 'operating_profit'] as $k) {
            $rows[] = ['concept' => 'profitability.'.$k, 'source' => 'الربحية (حي)', 'value' => (int) $live[$k]];
            $rows[] = ['concept' => 'profitability.'.$k, 'source' => 'الربحية (اللقطة أو الحي)', 'value' => (int) $snap[$k]];
        }

        return $rows;
    }

    /**
     * @return array{group:string,key:string,title:string,count:int,amount:int,samples:list<int>}
     */
    private function row(string $group, string $key, string $title, int $count, int $amount = 0, array $samples = []): array
    {
        return [
            'group' => $group,
            'key' => $key,
            'title' => $title,
            'count' => $count,
            'amount' => $amount,
            'samples' => array_slice(array_map('intval', $samples), 0, self::SAMPLE_LIMIT),
        ];
    }

    /**
     * @return list<array<string,mixed>>
     */
    private function journalChecks(): array
    {
        $unbalanced = DB::table('journal_lines')
            ->join('journal_entries', 'journal_entries.id', '=', 'journal_lines.journal_entry_id')
            ->whereNull('journal_lines.deleted_at')
            ->whereNull('journal_entries.deleted_at')
            ->groupBy('journal_lines.journal_entry_id')
            ->havingRaw('SUM(journal_lines.debit) <> SUM(journal_lines.credit)')
            ->selectRaw('journal_lines.journal_entry_id as id, ABS(SUM(journal_lines.debit) - SUM(journal_lines.credit)) as diff')
            ->get();

        // قيد إقفال عقد بلا رسوم إضافية (كم/أضرار/تشغيل/تسليم) يبقى بلا أسطر عمداً — ليس يتيم.
        $noLines = DB::table('journal_entries')
            ->whereNull('deleted_at')
            ->where(function ($q) {
                $q->whereNull('source')->orWhere('source', 'not like', 'contract_close:%');
            })
            ->whereNotExists(function ($q) {
                $q->select(DB::raw(1))->from('journal_lines')
                    ->whereColumn('journal_lines.journal_entry_id', 'journal_entries.id')
                    ->whereNull('journal_lines.deleted_at');
            })
            ->pluck('id');

        $paymentIds = Payment::query()->pluck('id')->flip();
        $orphanPayment = DB::table('journal_entries')
            ->whereNull('deleted_at')
            ->where('source', 'like', 'payment:%')
            ->get(['id', 'source'])
            ->filter(fn ($e) => ! isset($paymentIds[(int) substr((string) $e->source, strlen('payment:'))]))
            ->pluck('id');

        return [
            $this->row('قيود اليومية', 'unbalanced_entries', 'قيود غير متوازنة (مدين ≠ دائن)', $unbalanced->count(), (int) $unbalanced->sum('diff'), $unbalanced->pluck('id')->all()),
            $this->row('قيود اليومية', 'entries_without_lines', 'قيود بلا أسطر', $noLines->count(), 0, $noLines->all()),
            $this->row('قيود اليومية', 'orphan_payment_entries', 'قيود payment:* لدفعات محذوفة أو غير موجودة', $orphanPayment->count(), 0, $orphanPayment->all()),
        ];
    }

    /**
     * تكافؤ الصفوف المالية مع قيودها (كل صف فعّال له قيده تحت مفتاحه).
     *
     * @return list<array<string,mixed>>
     */
    private function journalParityChecks(): array
    {
        $sources = fn (string $prefix) => DB::table('journal_entries')
            ->whereNull('deleted_at')->where('source', 'like', $prefix.'%')
            ->pluck('source')
            ->map(fn ($s) => (int) substr((string) $s, strlen($prefix)))
            ->flip();

        $payrollJ = $sources('payroll_payout:');
        $payrollMissing = PayrollPayout::query()->orderBy('id')->get(['id', 'amount'])
            ->filter(fn ($p) => (int) $p->amount > 0 && ! isset($payrollJ[(int) $p->id]));

        $advanceJ = $sources('salary_advance:');
        $advMissing = SalaryAdvance::query()->orderBy('id')->get(['id', 'amount'])
            ->filter(fn ($a) => (int) $a->amount > 0 && ! isset($advanceJ[(int) $a->id]));

        $ownerJ = $sources('owner_payout:');
        $ownerMissing = OwnerPayout::query()->orderBy('id')->get(['id', 'amount'])
            ->filter(fn ($o) => (int) $o->amount > 0 && ! isset($ownerJ[(int) $o->id]));

        return [
            $this->row('تكافؤ القيود', 'payroll_payouts_without_journal', 'صرف رواتب بلا قيد payroll_payout:{id}', $payrollMissing->count(), (int) $payrollMissing->sum('amount'), $payrollMissing->pluck('id')->all()),
            $this->row('تكافؤ القيود', 'salary_advances_without_journal', 'سلف بلا قيد salary_advance:{id}', $advMissing->count(), (int) $advMissing->sum('amount'), $advMissing->pluck('id')->all()),
            $this->row('تكافؤ القيود', 'owner_payouts_without_journal', 'صرف ملاك بلا قيد owner_payout:{id}', $ownerMissing->count(), (int) $ownerMissing->sum('amount'), $ownerMissing->pluck('id')->all()),
        ];
    }

    /**
     * @return list<array<string,mixed>>
     */
    private function contractChecks(): array
    {
        $zeroFinal = Contract::query()->where('status', 'completed')
            ->where(fn ($q) => $q->whereNull('final_total')->orWhere('final_total', '<=', 0));
        $zeroRent = Contract::query()->where('status', 'completed')
            ->where(fn ($q) => $q->whereNull('period_rent')->orWhere('period_rent', '<=', 0));

        $overCount = 0;
        $overAmount = 0;
        $overIds = [];
        Contract::query()->whereIn('status', ['completed', 'active'])->orderBy('id')->chunkById(200, function ($contracts) use (&$overCount, &$overAmount, &$overIds) {
            foreach ($contracts as $c) {
                $surplus = $this->ledgerMath->forContract($c)['surplus'];
                if ($surplus > 0) {
                    $overCount++;
                    $overAmount += $surplus;
                    $overIds[] = (int) $c->id;
                }
            }
        });

        $returnedBeforeStart = Contract::query()->where('status', 'completed')
            ->whereNotNull('actual_ends_at')->whereColumn('actual_ends_at', '<', 'starts_at');

        return [
            $this->row('العقود', 'completed_zero_final_total', 'عقود مكتملة final_total فارغ أو صفر', (clone $zeroFinal)->count(), 0, (clone $zeroFinal)->limit(self::SAMPLE_LIMIT)->pluck('id')->all()),
            $this->row('العقود', 'completed_zero_period_rent', 'عقود مكتملة period_rent فارغ أو صفر (يُعاد تسعيرها حياً)', (clone $zeroRent)->count(), 0, (clone $zeroRent)->limit(self::SAMPLE_LIMIT)->pluck('id')->all()),
            $this->row('العقود', 'overpaid_contracts', 'عقود مدفوعها الصافي أكبر من إجماليها (فائض)', $overCount, $overAmount, $overIds),
            $this->row('العقود', 'returned_before_start', 'عقود مقفولة بتاريخ استلام قبل تاريخ البداية', (clone $returnedBeforeStart)->count(), 0, (clone $returnedBeforeStart)->limit(self::SAMPLE_LIMIT)->pluck('id')->all()),
        ];
    }

    /**
     * @return list<array<string,mixed>>
     */
    private function paymentChecks(): array
    {
        $badDeposit = Payment::query()->where('method', 'deposit')
            ->where(fn ($q) => $q->whereNull('reference')->orWhere('reference', 'not like', 'DEP-DED-%'));
        $badCredit = Payment::query()->where('method', 'credit')
            ->where(fn ($q) => $q->whereNull('reference')->orWhere('reference', 'not like', 'CR-%'));

        $outOverIn = DB::table('payments')
            ->whereNull('deleted_at')->where('link_type', 'contract')
            ->groupBy('link_id')
            ->havingRaw("SUM(CASE WHEN direction='out' THEN amount ELSE 0 END) > SUM(CASE WHEN direction='in' THEN amount ELSE 0 END)")
            ->selectRaw("link_id as id, SUM(CASE WHEN direction='out' THEN amount ELSE 0 END) - SUM(CASE WHEN direction='in' THEN amount ELSE 0 END) as diff")
            ->get();

        $cancelledNet = DB::table('payments')
            ->join('contracts', function ($j) {
                $j->on('contracts.id', '=', 'payments.link_id')->where('payments.link_type', '=', 'contract');
            })
            ->whereNull('payments.deleted_at')->whereNull('contracts.deleted_at')
            ->where('contracts.status', 'cancelled')
            ->groupBy('contracts.id')
            ->havingRaw("SUM(CASE WHEN payments.direction='in' THEN payments.amount ELSE -payments.amount END) <> 0")
            ->selectRaw("contracts.id as id, SUM(CASE WHEN payments.direction='in' THEN payments.amount ELSE -payments.amount END) as net")
            ->get();

        $vehicleLinked = Payment::query()->cashMovement()->where('link_type', 'vehicle');
        $customerLinked = Payment::query()->cashMovement()->where('link_type', 'customer');

        return [
            $this->row('الدفعات', 'deposit_memo_not_deduction', 'دفعات method=deposit ليست من خصم تأمين (DEP-DED-*)', (clone $badDeposit)->count(), (int) (clone $badDeposit)->sum('amount'), (clone $badDeposit)->limit(self::SAMPLE_LIMIT)->pluck('id')->all()),
            $this->row('الدفعات', 'credit_memo_not_credit_apply', 'دفعات method=credit ليست من تطبيق رصيد دائن (CR-*)', (clone $badCredit)->count(), (int) (clone $badCredit)->sum('amount'), (clone $badCredit)->limit(self::SAMPLE_LIMIT)->pluck('id')->all()),
            $this->row('الدفعات', 'contracts_out_exceeds_in', 'عقود مردودها أكبر من مقبوضها', $outOverIn->count(), (int) $outOverIn->sum('diff'), $outOverIn->pluck('id')->all()),
            $this->row('الدفعات', 'cancelled_contracts_net_paid', 'عقود ملغاة صافي دفعاتها ≠ 0', $cancelledNet->count(), (int) $cancelledNet->sum('net'), $cancelledNet->pluck('id')->all()),
            $this->row('الدفعات', 'vehicle_linked_cash', 'دفعات نقدية link_type=vehicle (بلا قيد يومية)', (clone $vehicleLinked)->count(), (int) (clone $vehicleLinked)->sum('amount'), (clone $vehicleLinked)->limit(self::SAMPLE_LIMIT)->pluck('id')->all()),
            $this->row('الدفعات', 'customer_linked_cash', 'دفعات نقدية link_type=customer (قيد بلا رصيد دائن)', (clone $customerLinked)->count(), (int) (clone $customerLinked)->sum('amount'), (clone $customerLinked)->limit(self::SAMPLE_LIMIT)->pluck('id')->all()),
        ];
    }

    /**
     * @return list<array<string,mixed>>
     */
    private function depositAndCreditChecks(): array
    {
        $deducted = DB::table('deposit_deductions')->whereNull('deleted_at');

        $foreignDeducted = DB::table('deposit_deductions')
            ->join('deposits', 'deposits.id', '=', 'deposit_deductions.deposit_id')
            ->join('contracts', 'contracts.id', '=', 'deposits.contract_id')
            ->whereNull('deposit_deductions.deleted_at')
            ->whereNotNull('contracts.frozen_deposit_currency')
            ->whereNotIn('contracts.frozen_deposit_currency', ['جنيه مصري', 'جنيه', 'EGP', 'egp'])
            ->select('deposit_deductions.id', 'deposit_deductions.amount')
            ->get();

        $creditMismatch = [];
        $mismatchAmount = 0;
        Customer::query()->orderBy('id')->chunkById(300, function ($customers) use (&$creditMismatch, &$mismatchAmount) {
            $ids = $customers->pluck('id')->all();
            $sums = DB::table('customer_credit_movements')
                ->whereNull('deleted_at')->whereIn('customer_id', $ids)
                ->groupBy('customer_id')
                ->selectRaw("customer_id, SUM(CASE WHEN direction='credit' THEN amount ELSE -amount END) as net")
                ->pluck('net', 'customer_id');
            foreach ($customers as $c) {
                $expected = (int) ($sums[$c->id] ?? 0);
                if ((int) $c->credit_balance !== $expected) {
                    $creditMismatch[] = (int) $c->id;
                    $mismatchAmount += abs((int) $c->credit_balance - $expected);
                }
            }
        });

        return [
            $this->row('التأمين والرصيد الدائن', 'deposit_deductions', 'خصومات تأمين نقدي من متبقي العقود (مقبوض خارج الدفتر)', (clone $deducted)->count(), (int) (clone $deducted)->sum('amount'), (clone $deducted)->limit(self::SAMPLE_LIMIT)->pluck('id')->all()),
            $this->row('التأمين والرصيد الدائن', 'deposit_deductions_foreign_currency', 'خصومات من تأمين بعملة غير الجنيه خُصمت كجنيه', $foreignDeducted->count(), (int) $foreignDeducted->sum('amount'), $foreignDeducted->pluck('id')->all()),
            $this->row('التأمين والرصيد الدائن', 'credit_balance_mismatch', 'عملاء رصيدهم الدائن ≠ مجموع حركاتهم', count($creditMismatch), $mismatchAmount, $creditMismatch),
        ];
    }

    /**
     * @return list<array<string,mixed>>
     */
    private function payrollChecks(): array
    {
        $approvedUnpaid = PayrollLine::query()
            ->join('payroll_runs', 'payroll_runs.id', '=', 'payroll_lines.payroll_run_id')
            ->where('payroll_runs.status', 'approved')
            ->where('payroll_lines.net_amount', '>', 0)
            ->where('payroll_lines.paid_amount', 0)
            ->where('payroll_lines.carried_over', 0)
            ->select('payroll_lines.id', 'payroll_lines.net_amount')
            ->get();

        $applied = DB::table('journal_entries')
            ->whereNull('deleted_at')
            ->where('source', 'like', 'payroll_advance_apply:%')
            ->pluck('source')
            ->map(fn ($src) => (int) substr((string) $src, strlen('payroll_advance_apply:')))
            ->flip();
        $zeroNetAdvance = PayrollLine::query()
            ->join('payroll_runs', 'payroll_runs.id', '=', 'payroll_lines.payroll_run_id')
            ->where('payroll_runs.status', 'approved')
            ->where('payroll_lines.net_amount', 0)
            ->where('payroll_lines.advances', '>', 0)
            ->select('payroll_lines.id', 'payroll_lines.advances')
            ->get()
            ->filter(fn ($l) => ! isset($applied[(int) $l->id]))
            ->values();

        $duplicateLines = DB::table('payroll_lines')
            ->groupBy('payroll_run_id', 'employee_id')->havingRaw('COUNT(*) > 1')
            ->selectRaw('MIN(id) as id')->get();

        return [
            $this->row('الرواتب', 'approved_lines_unpaid_not_carried', 'بنود رواتب معتمدة لم يُصرف منها شيء ولم يُرحَّل متبقيها', $approvedUnpaid->count(), (int) $approvedUnpaid->sum('net_amount'), $approvedUnpaid->pluck('id')->all()),
            $this->row('الرواتب', 'zero_net_advance_not_applied', 'بنود صافيها صفر وسلفها لم تُسوَّ على 5400', $zeroNetAdvance->count(), (int) $zeroNetAdvance->sum('advances'), $zeroNetAdvance->pluck('id')->all()),
            $this->row('الرواتب', 'duplicate_payroll_lines', 'موظف له أكثر من بند في نفس الكشف', $duplicateLines->count(), 0, $duplicateLines->pluck('id')->all()),
        ];
    }

    /**
     * @return list<array<string,mixed>>
     */
    private function costChecks(): array
    {
        $inventoryMirror = Expense::query()->where('category', 'مخزون')->where('from_petty_cash', true);
        $maintenanceMirror = Expense::query()->where('category', 'صيانة')->whereNotNull('work_order_id');
        $labor = WorkOrder::query()->where('labor_cost', '>', 0);
        $sim = VehicleTrackerSimRecharge::query();

        return [
            $this->row('التكاليف', 'inventory_purchase_mirror_expenses', 'مصروفات مرآة لشراء مخزون من العهدة (تُعدّ مرة عند الشراء ومرة عند الاستهلاك)', (clone $inventoryMirror)->count(), (int) (clone $inventoryMirror)->sum('amount'), (clone $inventoryMirror)->limit(self::SAMPLE_LIMIT)->pluck('id')->all()),
            $this->row('التكاليف', 'maintenance_mirror_expenses', 'مصروفات مرآة لأوامر الشغل (تُعدّ مع parts_cost في الربحية)', (clone $maintenanceMirror)->count(), (int) (clone $maintenanceMirror)->sum('amount'), (clone $maintenanceMirror)->limit(self::SAMPLE_LIMIT)->pluck('id')->all()),
            $this->row('التكاليف', 'work_orders_labor_cost', 'أوامر شغل بتكلفة عمالة (بلا قيد ولا مصروف)', (clone $labor)->count(), (int) (clone $labor)->sum('labor_cost'), (clone $labor)->limit(self::SAMPLE_LIMIT)->pluck('id')->all()),
            $this->row('التكاليف', 'tracker_sim_recharges', 'شحن شرائح التتبع (بلا قيد ولا مصروف)', (clone $sim)->count(), (int) (clone $sim)->sum('amount'), (clone $sim)->limit(self::SAMPLE_LIMIT)->pluck('id')->all()),
        ];
    }

    /**
     * @return list<array<string,mixed>>
     */
    private function pettyCashChecks(): array
    {
        $mismatch = [];
        $diffTotal = 0;
        $negative = [];
        $negativeTotal = 0;
        PettyCashAccount::query()->orderBy('id')->chunkById(200, function ($accounts) use (&$mismatch, &$diffTotal, &$negative, &$negativeTotal) {
            foreach ($accounts as $a) {
                $calc = $this->pettyCash->calculateBalanceFromDb((int) $a->id, (int) $a->opening_balance);
                if ($calc !== (int) $a->balance) {
                    $mismatch[] = (int) $a->id;
                    $diffTotal += abs($calc - (int) $a->balance);
                }
                if ((int) $a->balance < 0) {
                    $negative[] = (int) $a->id;
                    $negativeTotal += abs((int) $a->balance);
                }
            }
        });

        return [
            $this->row('العهدة', 'petty_balance_mismatch', 'حسابات عهدة رصيدها المخزّن ≠ المحسوب من الحركات', count($mismatch), $diffTotal, $mismatch),
            $this->row('العهدة', 'petty_negative_balance', 'حسابات عهدة برصيد سالب', count($negative), $negativeTotal, $negative),
        ];
    }

    /**
     * @return list<array<string,mixed>>
     */
    private function datingChecks(): array
    {
        $today = Carbon::today(config('app.timezone', 'Africa/Cairo'))->toDateString();
        $futureAdvances = SalaryAdvance::query()->where('advanced_on', '>', $today);
        $futureOwner = OwnerPayout::query()->where('paid_on', '>', $today);
        $futurePayroll = PayrollPayout::query()->where('paid_on', '>', $today);
        $backdatedPayments = Payment::query()->cashMovement()->whereRaw('paid_at < ?', [Carbon::now()->subYears(2)]);

        return [
            $this->row('التواريخ', 'future_salary_advances', 'سلف بتاريخ مستقبلي (لا تظهر في بطاقات الشهور)', (clone $futureAdvances)->count(), (int) (clone $futureAdvances)->sum('amount'), (clone $futureAdvances)->limit(self::SAMPLE_LIMIT)->pluck('id')->all()),
            $this->row('التواريخ', 'future_owner_payouts', 'صرف ملاك بتاريخ مستقبلي (تسوية شهر لاحق)', (clone $futureOwner)->count(), (int) (clone $futureOwner)->sum('amount'), (clone $futureOwner)->limit(self::SAMPLE_LIMIT)->pluck('id')->all()),
            $this->row('التواريخ', 'future_payroll_payouts', 'صرف رواتب بتاريخ مستقبلي', (clone $futurePayroll)->count(), (int) (clone $futurePayroll)->sum('amount'), (clone $futurePayroll)->limit(self::SAMPLE_LIMIT)->pluck('id')->all()),
            $this->row('التواريخ', 'payments_older_than_two_years', 'دفعات نقدية أقدم من سنتين (مراجعة تاريخ التحصيل)', (clone $backdatedPayments)->count(), (int) (clone $backdatedPayments)->sum('amount'), (clone $backdatedPayments)->limit(self::SAMPLE_LIMIT)->pluck('id')->all()),
        ];
    }
}
