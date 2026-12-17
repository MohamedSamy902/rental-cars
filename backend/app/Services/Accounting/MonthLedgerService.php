<?php

namespace App\Services\Accounting;

use App\Models\AuditLog;
use App\Models\Contract;
use App\Models\Expense;
use App\Models\JournalLine;
use App\Models\MonthLock;
use App\Models\OwnerPayout;
use App\Models\Payment;
use App\Models\PayrollPayout;
use App\Models\SalaryAdvance;
use App\Models\User;
use App\Models\Violation;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Support\Collection;

/**
 * Read model for a single accounting month: every money movement that landed in it,
 * grouped the way the accountant closes the month, plus the lock/reopen audit trail.
 */
class MonthLedgerService
{
    /** @var array<string, string> */
    private const FEE_ACCOUNTS = [
        '4100' => 'كيلومترات زيادة',
        '4200' => 'أضرار',
        '4300' => 'رسوم تأمين تشغيل',
        '4400' => 'تسليم واستلام',
    ];

    public function __construct(private readonly AccountingService $accounting) {}

    /**
     * @return array<string, mixed>
     */
    public function build(int $year, int $month): array
    {
        if ($month < 1 || $month > 12 || $year < 2000 || $year > 2100) {
            throw new DomainException('الشهر المطلوب غير صالح.');
        }

        $this->accounting->ensureChartOfAccounts();
        // قراءة فقط — لا مزامنة rent_recog هنا (ك٫١). الكتابة: تسليم/إقفال + Cron.
        $start = CarbonImmutable::create($year, $month, 1)->startOfDay();
        $end = $start->endOfMonth()->endOfDay();
        $range = [$start, $end];
        $dateRange = [$start->toDateString(), $end->toDateString()];

        $rentLines = $this->journalRows(['4000'], $dateRange);
        $feeLines = $this->journalRows(array_keys(self::FEE_ACCOUNTS), $dateRange);
        // العرض صافٍ لكل عقد: سطور الزيادة والتصحيح تبقى في القيود ولا تظهر كصفوف مكررة.
        $rents = $this->netJournalRows($rentLines, false);
        $fees = $this->netJournalRows($feeLines, true);

        $expenses = Expense::query()
            ->withoutInventoryMirror()
            ->with('vehicle:id,brand,model,plate')
            ->whereDate('spent_on', '>=', $dateRange[0])
            ->whereDate('spent_on', '<=', $dateRange[1])
            ->orderBy('spent_on')
            ->get()
            ->map(fn (Expense $e) => [
                'id' => $e->id,
                'date' => $e->spent_on?->toDateString(),
                'title' => $e->title,
                'category' => $e->category,
                'method' => $e->from_petty_cash ? 'petty_cash' : $e->payment_method,
                'vehicle' => $e->vehicle ? trim("{$e->vehicle->brand} {$e->vehicle->model} · {$e->vehicle->plate}") : null,
                'amount' => (int) $e->amount,
            ]);

        $ym = sprintf('%04d-%02d', $year, $month);
        // استهلاك مخزون بلا صف expenses فقط — مرايا صرف العهدة من أمر الشغل صفوف Expense بالفعل.
        $maintExtra = (int) ($this->accounting->maintenanceSpendOutsideExpensesByYm(
            $dateRange[0],
            $dateRange[1],
        )[$ym] ?? 0);
        if ($maintExtra > 0) {
            $expenses->push([
                'id' => null,
                'date' => $dateRange[1],
                'title' => 'استهلاك مخزون (قيود بلا صف مصروف)',
                'category' => 'صيانة',
                'method' => 'journal',
                'vehicle' => null,
                'amount' => $maintExtra,
            ]);
        }
        $expenses = $expenses->values();

        $salaryAdvances = SalaryAdvance::query()
            ->with('employee:id,name')
            ->whereDate('advanced_on', '>=', $dateRange[0])
            ->whereDate('advanced_on', '<=', $dateRange[1])
            ->orderBy('advanced_on')
            ->get()
            ->map(fn (SalaryAdvance $a) => [
                'id' => $a->id,
                'date' => $a->advanced_on?->toDateString(),
                'employee' => $a->employee?->name,
                'method' => $a->method,
                'notes' => $a->notes,
                'amount' => (int) $a->amount,
            ])->values();

        // التأمين النقدي خارج دفتر الحسابات — يُتابع من شاشة العقد فقط.
        $payments = Payment::query()
            ->whereBetween('paid_at', $range)
            ->where('link_type', '!=', 'deposit')
            ->whereNotIn('method', ['deposit', 'credit', 'تأمين', 'رصيد', 'رصيد دائن'])
            ->orderBy('paid_at')
            ->get();
        $mapPayment = fn (Payment $p) => [
            'id' => $p->id,
            'date' => $p->paid_at?->toIso8601String(),
            'method' => $p->method,
            'reference' => $p->reference,
            'link_type' => $p->link_type,
            'link_id' => $p->link_id,
            'notes' => $p->notes,
            'amount' => (int) $p->amount,
        ];
        $paymentsIn = $payments->where('direction', 'in')->map($mapPayment)->values();
        $clientPayouts = $payments->where('direction', 'out')->map($mapPayment)->values();

        $payroll = PayrollPayout::query()
            ->with('line.employee:id,name')
            ->where(function ($q) use ($ym, $dateRange) {
                $q->where('for_month', $ym)
                    ->orWhere(function ($qq) use ($dateRange) {
                        $qq->whereNull('for_month')
                            ->whereDate('paid_on', '>=', $dateRange[0])
                            ->whereDate('paid_on', '<=', $dateRange[1]);
                    });
            })
            ->orderBy('paid_on')
            ->get()
            ->map(fn (PayrollPayout $p) => [
                'id' => $p->id,
                'date' => $p->paid_on?->toDateString(),
                'for_month' => $p->for_month ?: $ym,
                'kind' => $p->kind,
                'notes' => $p->notes,
                'employee' => $p->line?->employee?->name,
                'method' => $p->method,
                'amount' => (int) $p->amount,
            ])->values();

        $ownerPayouts = OwnerPayout::query()
            ->with(['owner:id,full_name', 'vehicle:id,brand,model,plate'])
            ->where(function ($q) use ($ym, $dateRange) {
                $q->where('for_month', $ym)
                    ->orWhere(function ($qq) use ($dateRange) {
                        $qq->whereNull('for_month')
                            ->whereDate('paid_on', '>=', $dateRange[0])
                            ->whereDate('paid_on', '<=', $dateRange[1]);
                    });
            })
            ->orderBy('paid_on')
            ->get()
            ->map(fn (OwnerPayout $p) => [
                'id' => $p->id,
                'date' => $p->paid_on?->toDateString(),
                'for_month' => $p->for_month ?: $ym,
                'kind' => $p->kind,
                'customer' => $p->owner?->full_name,
                'vehicle' => $p->vehicle
                    ? trim("{$p->vehicle->brand} {$p->vehicle->model} · {$p->vehicle->plate}")
                    : null,
                'method' => $p->payment_method,
                'notes' => $p->notes,
                'amount' => (int) $p->amount,
            ])->values();

        $violations = Violation::query()
            ->with('vehicle:id,plate', 'customer:id,full_name')
            ->whereBetween('occurred_at', $range)
            ->orderBy('occurred_at')
            ->get()
            ->map(fn (Violation $v) => [
                'id' => $v->id,
                'date' => $v->occurred_at?->toIso8601String(),
                'plate' => $v->vehicle?->plate,
                'customer' => $v->customer?->full_name,
                'status' => $v->status,
                'amount' => (int) $v->amount,
            ])->values();

        $rentTotal = (int) $rentLines->sum('amount');
        $feesTotal = (int) $feeLines->sum('amount');
        $expensesTotal = (int) $expenses->sum('amount');
        $payrollTotal = (int) $payroll->sum('amount');
        $ownersTotal = (int) $ownerPayouts->sum('amount');
        $advancesTotal = (int) $salaryAdvances->sum('amount');
        $paymentsInTotal = (int) $paymentsIn->sum('amount');
        $clientPayoutsTotal = (int) $clientPayouts->sum('amount');
        $cash = $this->accounting->monthCashOperatingNet(
            $rentTotal,
            $feesTotal,
            $paymentsInTotal,
            $expensesTotal,
            $payrollTotal,
            $ownersTotal,
            $clientPayoutsTotal,
            $advancesTotal,
        );

        $lock = MonthLock::query()->where(compact('year', 'month'))->first();
        $tz = config('app.timezone', 'Africa/Cairo');
        $ym = sprintf('%04d-%02d', $year, $month);
        $currentYm = now($tz)->format('Y-m');
        $isFuture = $ym > $currentYm;

        return [
            'year' => $year,
            'month' => $month,
            'label' => $start->translatedFormat('F Y'),
            'is_future' => $isFuture,
            'customers_outstanding' => $this->accounting->customersOutstandingTotal(),
            'lock' => [
                'locked' => $lock?->isLocked() ?? false,
                'locked_at' => $lock?->locked_at?->toIso8601String(),
                'locked_by' => $lock?->locked_by ? User::query()->whereKey($lock->locked_by)->value('name') : null,
                'reopen_reason' => $lock?->reopen_reason,
            ],
            'summary' => [
                'rent_revenue' => $rentTotal,
                'fees_revenue' => $feesTotal,
                'payments_in' => $paymentsInTotal,
                'client_payouts' => $clientPayoutsTotal,
                'net_collected' => $cash['net_collected'],
                'month_gap' => $cash['uncollected'],
                'uncollected' => $isFuture ? 0 : $cash['uncollected'],
                'customers_outstanding' => $this->accounting->customersOutstandingTotal(),
                'expenses' => $expensesTotal,
                'payroll_paid' => $payrollTotal,
                'owners_paid' => $ownersTotal,
                'salary_advances' => $advancesTotal,
                'net_operating' => $cash['net_operating'],
                // مذكرات تسوية بلا نقد (خارج المقبوض): خصم تأمين نقدي ورصيد دائن مُطبَّق على عقود.
                'deposit_applied' => (int) Payment::query()->whereBetween('paid_at', $range)
                    ->where('method', 'deposit')->where('direction', 'in')->sum('amount'),
                'credit_applied' => (int) Payment::query()->whereBetween('paid_at', $range)
                    ->where('method', 'credit')->where('direction', 'in')->sum('amount'),
                'violations_tracked' => (int) $violations->sum('amount'),
                'completed_contracts' => Contract::query()
                    ->where('status', 'completed')
                    ->whereBetween('actual_ends_at', $range)
                    ->count(),
            ],
            'rents' => $rents,
            'fees' => $fees,
            'expenses' => $expenses,
            'payments_in' => $paymentsIn,
            'client_payouts' => $clientPayouts,
            'payroll' => $payroll,
            'salary_advances' => $salaryAdvances,
            'owner_payouts' => $ownerPayouts,
            'violations' => $violations,
            'audit' => $this->auditTrail($lock),
        ];
    }

    /**
     * Net credit per journal line on the given income accounts, tied back to its contract.
     *
     * @param  list<string>  $codes
     * @param  array{0: string, 1: string}  $dateRange
     * @return Collection<int, array<string, mixed>>
     */
    private function journalRows(array $codes, array $dateRange): Collection
    {
        $lines = JournalLine::query()
            ->with(['entry', 'account'])
            ->whereHas('account', fn ($q) => $q->whereIn('code', $codes))
            ->whereHas('entry', function ($q) use ($dateRange) {
                $q->whereDate('entry_date', '>=', $dateRange[0])
                    ->whereDate('entry_date', '<=', $dateRange[1]);
            })
            ->get();

        $contractIds = $lines
            ->map(fn (JournalLine $l) => $this->contractIdFromJournalSource((string) $l->entry?->source))
            ->filter()
            ->unique()
            ->all();
        $contracts = Contract::query()
            ->with('customer:id,full_name', 'vehicle:id,brand,model,plate')
            ->whereKey($contractIds)
            ->get()
            ->keyBy('id');

        return $lines
            ->map(function (JournalLine $l) use ($contracts) {
                $source = (string) $l->entry?->source;
                $contractId = $this->contractIdFromJournalSource($source);
                $contract = $contractId ? $contracts->get($contractId) : null;
                $code = (string) $l->account?->code;

                return [
                    'id' => $l->id,
                    'date' => $l->entry?->entry_date?->toDateString(),
                    'narration' => $l->entry?->narration,
                    'account_code' => $code,
                    'kind' => self::FEE_ACCOUNTS[$code] ?? 'إيجار',
                    'contract_id' => $contractId,
                    'contract' => $contract?->number,
                    'customer' => $contract?->customer?->full_name,
                    'vehicle' => $contract?->vehicle ? "{$contract->vehicle->brand} {$contract->vehicle->model} · {$contract->vehicle->plate}" : null,
                    'amount' => (int) $l->credit - (int) $l->debit,
                ];
            })
            ->filter(fn (array $row) => $row['amount'] !== 0)
            ->sortBy('date')
            ->values();
    }

    /**
     * صف واحد لكل عقد (ولكل نوع رسم) بصافي دائن − مدين. الصفر يختفي بعد التصحيح.
     *
     * @param  Collection<int, array<string, mixed>>  $rows
     * @return Collection<int, array<string, mixed>>
     */
    private function netJournalRows(Collection $rows, bool $splitByAccount): Collection
    {
        return $rows
            ->groupBy(function (array $row) use ($splitByAccount) {
                $contractId = $row['contract_id'] ?? null;
                $base = $contractId ? 'contract:'.$contractId : 'line:'.$row['id'];

                return $splitByAccount ? $base.':'.($row['account_code'] ?? '') : $base;
            })
            ->map(function (Collection $group) {
                $first = $group->sortBy('date')->first();
                $first['amount'] = (int) $group->sum('amount');
                $first['date'] = $group->max('date');

                return $first;
            })
            ->filter(fn (array $row) => (int) $row['amount'] !== 0)
            ->sortBy([
                ['date', 'asc'],
                ['contract', 'asc'],
            ])
            ->values();
    }

    private function contractIdFromJournalSource(string $source): ?int
    {
        if (str_starts_with($source, 'contract_close_rent_rev:')) {
            $id = (int) substr($source, strlen('contract_close_rent_rev:'));

            return $id > 0 ? $id : null;
        }
        if (str_starts_with($source, 'contract_close_excess_adj:')) {
            $parts = explode(':', $source);
            $id = (int) ($parts[1] ?? 0);

            return $id > 0 ? $id : null;
        }
        if (str_starts_with($source, 'contract_close:')) {
            $id = (int) substr($source, strlen('contract_close:'));

            return $id > 0 ? $id : null;
        }
        if (preg_match('/^rent_recog(?:_adj)?:(\d+):\d{4}-\d{2}$/', $source, $m)) {
            return (int) $m[1];
        }

        return null;
    }

    /**
     * @return Collection<int, array<string, mixed>>
     */
    private function auditTrail(?MonthLock $lock): Collection
    {
        if (! $lock) {
            return collect();
        }

        $logs = AuditLog::query()
            ->where('record_type', MonthLock::class)
            ->where('record_id', $lock->id)
            ->latest('id')
            ->get();
        $users = User::query()->whereKey($logs->pluck('user_id')->filter()->unique()->all())->pluck('name', 'id');

        return $logs->map(fn (AuditLog $log) => [
            'id' => $log->id,
            'action' => $log->action,
            'at' => $log->created_at?->toIso8601String(),
            'user' => $log->user_id ? $users->get($log->user_id) : null,
            'reason' => $log->after['reason'] ?? null,
        ])->values();
    }
}
