<?php

namespace App\Services\Operations;

use App\Models\AuditLog;
use App\Models\Employee;
use App\Models\PayrollLine;
use App\Models\PayrollPayout;
use App\Models\PayrollRun;
use App\Models\SalaryAdvance;
use App\Services\Accounting\AccountingService;
use App\Services\Accounting\MonthSettlement;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Payroll cycle: draft → approve → (partial) payout. Advances taken during the month are
 * deducted from that month's line; any unpaid remainder is carried into the next cycle.
 */
class PayrollService
{
    public function __construct(private readonly AccountingService $accounting) {}

    public function draft(int $year, int $month, ?int $userId = null, ?string $notes = null): PayrollRun
    {
        if (PayrollRun::query()->where(compact('year', 'month'))->where('status', 'approved')->exists()) {
            throw new DomainException('كشف رواتب هذا الشهر معتمد مسبقاً.');
        }

        return $this->writeDraft($year, $month, $userId, $notes);
    }

    /**
     * إعادة مسير غير مصروف إلى مسودة واستكمال الموظفين النشطين — بلا صرف وبلا قيد راتب.
     */
    public function reopenUnpaidToDraft(int $year, int $month, ?int $userId = null, ?string $notes = null): PayrollRun
    {
        $run = PayrollRun::query()->with('lines')->where(compact('year', 'month'))->first();
        if ($run) {
            $paid = (int) $run->lines->sum('paid_amount');
            if ($paid > 0) {
                throw new DomainException('المسير عليه صرف — لا يُعاد إلى مسودة.');
            }
            $run->fill([
                'status' => 'draft',
                'approved_by' => null,
                'approved_at' => null,
            ])->save();
        }

        return $this->writeDraft($year, $month, $userId, $notes);
    }

    private function writeDraft(int $year, int $month, ?int $userId, ?string $notes): PayrollRun
    {

        return DB::transaction(function () use ($year, $month, $userId, $notes) {
            $run = PayrollRun::query()->updateOrCreate(
                compact('year', 'month'),
                [
                    'status' => 'draft',
                    'created_by' => $userId,
                    'approved_by' => null,
                    'approved_at' => null,
                    'notes' => $notes,
                    'total_amount' => 0,
                ],
            );

            $oldLineIds = $run->lines()->pluck('id');
            SalaryAdvance::query()->whereIn('payroll_line_id', $oldLineIds)->update(['payroll_line_id' => null]);
            $run->lines()->delete();

            foreach (Employee::query()->where('status', 'active')->get() as $employee) {
                $line = PayrollLine::query()->create([
                    'payroll_run_id' => $run->id,
                    'employee_id' => $employee->id,
                    'base_salary' => (int) $employee->base_salary,
                    'allowances' => 0,
                    'deductions' => 0,
                    'net_amount' => 0,
                ]);
                $this->recalculateLine($line, $run);
            }

            $this->refreshTotal($run);

            return $this->loadRun($run);
        });
    }

    public function approve(PayrollRun $run, ?int $userId = null): PayrollRun
    {
        $this->assertMonthEnded((int) $run->year, (int) $run->month);

        if ($run->status === 'approved') {
            throw new DomainException('كشف الرواتب معتمد مسبقاً.');
        }
        if ($run->lines()->count() === 0) {
            throw new DomainException('لا بنود في كشف الرواتب.');
        }

        return DB::transaction(function () use ($run, $userId) {
            $run->fill([
                'status' => 'approved',
                'approved_by' => $userId,
                'approved_at' => now(),
            ])->save();

            $tz = config('app.timezone', 'Africa/Cairo');
            $runYm = sprintf('%04d-%02d', (int) $run->year, (int) $run->month);
            foreach ($run->lines()->get() as $line) {
                // الراتب المعتمد غير المصروف يُرحَّل كاملاً للكشف التالي (carried_over = المتبقي).
                $this->recalculateLine($line, $run);
                // صافٍ صفر مع سلف: لن يحدث صرف أبداً، فتُسوّى السلفة على 5400 الآن (idempotent بمفتاح البند).
                $fresh = $line->fresh();
                if ((int) $fresh->net_amount === 0 && (int) $fresh->advances > 0) {
                    $this->accounting->postPayrollAdvanceApply(
                        (int) $fresh->id,
                        (int) $fresh->advances,
                        MonthSettlement::monthEndDate($runYm, $tz),
                        $userId,
                    );
                }
            }

            return $this->loadRun($run);
        });
    }

    /**
     * @param  array{employee_id: int, amount: int, advanced_on: string, method?: string|null, notes?: string|null}  $data
     */
    public function recordAdvance(array $data, ?int $userId = null): SalaryAdvance
    {
        $employee = Employee::query()->findOrFail($data['employee_id']);
        if ($employee->status !== 'active') {
            throw new DomainException('لا يمكن تسجيل سلفة لموظف غير نشط.');
        }

        $amount = (int) $data['amount'];
        if ($amount <= 0) {
            throw new DomainException('مبلغ السلفة غير صالح.');
        }

        $on = CarbonImmutable::parse($data['advanced_on']);
        $year = (int) $on->format('Y');
        $month = (int) $on->format('n');

        $run = PayrollRun::query()->where(compact('year', 'month'))->first();
        // شهر لم ينتهِ ولم يُصرف منه شيء: الاعتماد المبكر لا يمنع السلفة. بعد الصرف أو انتهاء الشهر يُقفل.
        if ($run?->status === 'approved' && ($this->monthHasEnded($year, $month) || $this->runHasPayout($run))) {
            throw new DomainException('كشف رواتب هذا الشهر معتمد — سجّل السلفة على الشهر التالي.');
        }

        [$from, $to] = $this->monthBounds($year, $month);
        $already = (int) SalaryAdvance::query()
            ->where('employee_id', $employee->id)
            ->whereBetween('advanced_on', [$from, $to])
            ->sum('amount');
        if ($already + $amount > (int) $employee->base_salary) {
            throw new DomainException('إجمالي السلف يتجاوز الراتب الأساسي لهذا الشهر.');
        }

        return DB::transaction(function () use ($employee, $amount, $on, $data, $userId, $run) {
            $advance = SalaryAdvance::query()->create([
                'employee_id' => $employee->id,
                'amount' => $amount,
                'advanced_on' => $on->toDateString(),
                'method' => $data['method'] ?? 'cash',
                'recorded_by' => $userId,
                'notes' => $data['notes'] ?? null,
            ]);

            if ($run && ($run->status !== 'approved' || (! $this->monthHasEnded((int) $run->year, (int) $run->month) && ! $this->runHasPayout($run)))) {
                $line = $run->lines()->where('employee_id', $employee->id)->first();
                if ($line) {
                    $this->recalculateLine($line, $run);
                    $this->refreshTotal($run);
                }
            }

            $this->accounting->postSalaryAdvance($advance, $userId);

            AuditLog::query()->create([
                'user_id' => $userId,
                'action' => 'salary_advance_recorded',
                'record_type' => SalaryAdvance::class,
                'record_id' => $advance->id,
                'after' => ['employee_id' => $employee->id, 'amount' => $amount, 'advanced_on' => $on->toDateString()],
            ]);

            return $advance->fresh('employee:id,name');
        });
    }

    public function deleteAdvance(SalaryAdvance $advance, ?int $userId = null): void
    {
        $line = $advance->line()->with('run')->first();
        if ($line?->run?->status === 'approved' && ($this->monthHasEnded((int) $line->run->year, (int) $line->run->month) || $this->runHasPayout($line->run))) {
            throw new DomainException('السلفة مخصومة في كشف رواتب معتمد ولا يمكن حذفها.');
        }

        DB::transaction(function () use ($advance, $line, $userId) {
            $snapshot = $advance->only(['employee_id', 'amount', 'advanced_on']);
            $this->accounting->postSalaryAdvanceVoid($advance, $userId);
            $advance->delete();

            if ($line) {
                $this->recalculateLine($line, $line->run);
                $this->refreshTotal($line->run);
            }

            AuditLog::query()->create([
                'user_id' => $userId,
                'action' => 'salary_advance_deleted',
                'record_type' => SalaryAdvance::class,
                'record_id' => $advance->id,
                'before' => $snapshot,
            ]);
        });
    }

    /**
     * Pay an approved line. Amount up to the line remaining settles the run month
     * (booked on that month's last civil day). Any excess becomes a salary advance
     * on the current civil month. Partial settlement leaves the line open (carried_over).
     *
     * @param  array{amount: int, paid_on?: string|null, method?: string|null, notes?: string|null}  $data
     */
    public function payout(PayrollLine $line, array $data, ?int $userId = null): PayrollLine
    {
        $run = $line->run;
        $this->assertMonthEnded((int) $run->year, (int) $run->month);
        if ($run->status !== 'approved') {
            throw new DomainException('اعتمد كشف الرواتب قبل الصرف.');
        }

        $amount = (int) $data['amount'];
        if ($amount <= 0) {
            throw new DomainException('مبلغ الصرف غير صالح.');
        }

        if ($this->laterRuns($run)->where('status', 'approved')->exists()) {
            throw new DomainException('تم ترحيل المتبقي إلى كشف رواتب لاحق معتمد — اصرفه من هناك.');
        }

        $tz = config('app.timezone', 'Africa/Cairo');
        $runYm = sprintf('%04d-%02d', (int) $run->year, (int) $run->month);
        $currentYm = MonthSettlement::currentYearMonth($tz);
        $method = $data['method'] ?? 'cash';
        $extraNotes = trim((string) ($data['notes'] ?? ''));
        $actualPaidOn = isset($data['paid_on']) && $data['paid_on']
            ? CarbonImmutable::parse((string) $data['paid_on'], $tz)->toDateString()
            : CarbonImmutable::now($tz)->toDateString();

        return DB::transaction(function () use (
            $line, $run, $runYm, $currentYm, $tz, $method, $extraNotes, $userId, $amount, $actualPaidOn
        ) {
            // قفل البند ثم إعادة حساب المتبقي: طلبان متزامنان لا يتجاوزان الصافي.
            $line = PayrollLine::query()->whereKey($line->id)->lockForUpdate()->firstOrFail();
            $remaining = $line->remaining();
            $settle = min($amount, $remaining);
            $excess = $amount - $settle;

            if ($settle > 0) {
                $paidOn = MonthSettlement::monthEndDate($runYm, $tz);
                $label = MonthSettlement::settlementLabel($runYm);
                $notes = $extraNotes !== '' ? $label.' · '.$extraNotes : $label;

                $payout = PayrollPayout::query()->create([
                    'payroll_line_id' => $line->id,
                    'amount' => $settle,
                    'paid_on' => $paidOn,
                    'actual_paid_on' => $actualPaidOn,
                    'for_month' => $runYm,
                    'kind' => 'settlement',
                    'method' => $method,
                    'paid_by' => $userId,
                    'notes' => $notes,
                ]);
                $this->accounting->postPayrollPayout($payout, $userId);

                $line->paid_amount += $settle;
                $line->carried_over = $line->remaining();
                $line->save();
            }

            // سلف البند تُسوّى على 5400 مرة واحدة (idempotent) عند أول صرف أياً كان — حتى لو الصافي صفر.
            if ((int) $line->advances > 0) {
                $this->accounting->postPayrollAdvanceApply(
                    (int) $line->id,
                    (int) $line->advances,
                    MonthSettlement::monthEndDate($runYm, $tz),
                    $userId,
                );
            }

            if ($excess > 0) {
                // الزيادة على الشهر الحالي = سلفة تُخصم من كشف الراتب (تبع الراتب).
                $advanceOn = MonthSettlement::monthEndDate($currentYm, $tz);
                $curRun = PayrollRun::query()
                    ->where('year', (int) substr($currentYm, 0, 4))
                    ->where('month', (int) substr($currentYm, 5, 2))
                    ->first();
                if ($curRun?->status === 'approved') {
                    $advanceOn = CarbonImmutable::parse($currentYm.'-01', $tz)
                        ->addMonth()
                        ->startOfMonth()
                        ->toDateString();
                }
                $this->recordAdvance([
                    'employee_id' => (int) $line->employee_id,
                    'amount' => $excess,
                    'advanced_on' => $advanceOn,
                    'method' => $method,
                    'notes' => MonthSettlement::drawLabel(substr($advanceOn, 0, 7))
                        .($extraNotes !== '' ? ' · '.$extraNotes : '')
                        .' · زيادة عن تصفية '.$runYm,
                ], $userId);
            }

            $nextDraft = $this->laterRuns($run)->where('status', 'draft')->get();
            foreach ($nextDraft as $draft) {
                $nextLine = $draft->lines()->where('employee_id', $line->employee_id)->first();
                if ($nextLine) {
                    $this->recalculateLine($nextLine, $draft);
                    $this->refreshTotal($draft);
                }
            }

            AuditLog::query()->create([
                'user_id' => $userId,
                'action' => 'payroll_payout',
                'record_type' => PayrollLine::class,
                'record_id' => $line->id,
                'after' => [
                    'amount' => $amount,
                    'settled' => $settle,
                    'excess_advance' => $excess,
                    'for_month' => $runYm,
                    'paid_amount' => $line->paid_amount,
                    'carried_over' => $line->carried_over,
                ],
            ]);

            return $line->fresh(['employee', 'payouts', 'salaryAdvances']);
        });
    }

    /**
     * تصحيح بند معتمد قبل إصلاح الترحيل: راتب لم يُصرف منه شيء ولم يُرحَّل متبقيه.
     * - لا يوجد كشف لاحق معتمد: يُضبط carried_over = المتبقي فيُرحَّل في كشف الشهر التالي (يعدّل عمود مشتق فقط).
     * - يوجد كشف لاحق معتمد: يُبلَّغ كـ«ضائع» ولا يُعدَّل (لا مساس بكشف معتمد) — قرار يدوي.
     *
     * @return array{carried: list<array{line_id:int,amount:int}>, lost: list<array{line_id:int,amount:int}>}
     */
    public function carryUnpaidApprovedLines(bool $apply): array
    {
        $carried = [];
        $lost = [];

        $lines = PayrollLine::query()
            ->select('payroll_lines.*')
            ->join('payroll_runs', 'payroll_runs.id', '=', 'payroll_lines.payroll_run_id')
            ->where('payroll_runs.status', 'approved')
            ->where('payroll_lines.net_amount', '>', 0)
            ->where('payroll_lines.paid_amount', 0)
            ->where('payroll_lines.carried_over', 0)
            ->orderBy('payroll_lines.id')
            ->get();

        foreach ($lines as $line) {
            $run = $line->run;
            $row = ['line_id' => (int) $line->id, 'amount' => (int) $line->net_amount];
            if ($this->laterRuns($run)->where('status', 'approved')->exists()) {
                $lost[] = $row;

                continue;
            }
            $carried[] = $row;
            if (! $apply) {
                continue;
            }
            DB::transaction(function () use ($line, $run) {
                $line->update(['carried_over' => (int) $line->net_amount]);
                foreach ($this->laterRuns($run)->where('status', 'draft')->get() as $draft) {
                    $next = $draft->lines()->where('employee_id', $line->employee_id)->first();
                    if ($next) {
                        $this->recalculateLine($next, $draft);
                        $this->refreshTotal($draft);
                    }
                }
                AuditLog::query()->create([
                    'user_id' => null,
                    'action' => 'payroll_unpaid_carry_corrected',
                    'record_type' => PayrollLine::class,
                    'record_id' => $line->id,
                    'after' => ['carried_over' => (int) $line->net_amount],
                ]);
            });
        }

        return ['carried' => $carried, 'lost' => $lost];
    }

    /**
     * @return Collection<int, SalaryAdvance>
     */
    public function advancesFor(int $year, int $month): Collection
    {
        [$from, $to] = $this->monthBounds($year, $month);

        return SalaryAdvance::query()
            ->with('employee:id,name')
            ->whereBetween('advanced_on', [$from, $to])
            ->latest('advanced_on')
            ->latest('id')
            ->get();
    }

    public function loadRun(PayrollRun $run): PayrollRun
    {
        return $run->fresh(['lines.employee', 'lines.payouts', 'lines.salaryAdvances']);
    }

    private function recalculateLine(PayrollLine $line, PayrollRun $run): void
    {
        [$from, $to] = $this->monthBounds((int) $run->year, (int) $run->month);

        $advances = SalaryAdvance::query()
            ->where('employee_id', $line->employee_id)
            ->whereBetween('advanced_on', [$from, $to])
            ->where(fn ($q) => $q->whereNull('payroll_line_id')->orWhere('payroll_line_id', $line->id))
            ->get();
        SalaryAdvance::query()->whereKey($advances->modelKeys())->update(['payroll_line_id' => $line->id]);

        $advanceTotal = (int) $advances->sum('amount');
        $carriedIn = $this->previousCarry((int) $line->employee_id, (int) $run->year, (int) $run->month);
        $gross = (int) $line->base_salary + (int) $line->allowances + $carriedIn;
        $net = max(0, $gross - (int) $line->deductions - $advanceTotal);

        $line->fill([
            'carried_in' => $carriedIn,
            'advances' => $advanceTotal,
            'net_amount' => $net,
            'carried_over' => ($run->status === 'approved' || $line->paid_amount > 0)
                ? max(0, $net - (int) $line->paid_amount)
                : 0,
        ])->save();
    }

    private function previousCarry(int $employeeId, int $year, int $month): int
    {
        $prev = PayrollLine::query()
            ->select('payroll_lines.*')
            ->join('payroll_runs', 'payroll_runs.id', '=', 'payroll_lines.payroll_run_id')
            ->where('payroll_lines.employee_id', $employeeId)
            ->where('payroll_runs.status', 'approved')
            ->whereRaw('(payroll_runs.year * 12 + payroll_runs.month) < ?', [$year * 12 + $month])
            ->orderByDesc('payroll_runs.year')
            ->orderByDesc('payroll_runs.month')
            ->first();

        return (int) ($prev?->carried_over ?? 0);
    }

    private function refreshTotal(PayrollRun $run): void
    {
        $run->update(['total_amount' => (int) $run->lines()->sum('net_amount')]);
    }

    /**
     * @return Builder<PayrollRun>
     */
    public function monthHasEnded(int $year, int $month): bool
    {
        $tz = (string) config('app.timezone', 'Africa/Cairo');
        $end = CarbonImmutable::create($year, $month, 1, 0, 0, 0, $tz)->endOfMonth()->toDateString();

        return now()->timezone($tz)->toDateString() > $end;
    }

    /**
     * كشف شهر لم ينتهِ واعتُمد قبل أوانه، بلا أي صرف: يرجع مسودة حتى تُسجَّل سلف الشهر.
     * لا يمس صرفاً أو قيداً قائماً (ك٫١).
     *
     * @return list<array{id: int, year: int, month: int, reopened: bool, reason: string}>
     */
    public function reopenPrematureApprovals(bool $apply): array
    {
        $out = [];
        $runs = PayrollRun::query()->where('status', 'approved')->orderByDesc('year')->orderByDesc('month')->get();
        foreach ($runs as $run) {
            if ($this->monthHasEnded((int) $run->year, (int) $run->month)) {
                continue;
            }
            $paid = (int) $run->lines()->sum('paid_amount');
            $payouts = PayrollPayout::query()->whereIn('payroll_line_id', $run->lines()->pluck('id'))->count();
            if ($paid > 0 || $payouts > 0) {
                $out[] = [
                    'id' => (int) $run->id,
                    'year' => (int) $run->year,
                    'month' => (int) $run->month,
                    'reopened' => false,
                    'reason' => 'عليه صرف — لم يُمس',
                ];
                continue;
            }
            if ($apply) {
                DB::transaction(function () use ($run) {
                    $run->fill([
                        'status' => 'draft',
                        'approved_by' => null,
                        'approved_at' => null,
                    ])->save();
                    AuditLog::query()->create([
                        'user_id' => null,
                        'action' => 'payroll_premature_approval_reopened',
                        'record_type' => PayrollRun::class,
                        'record_id' => $run->id,
                        'after' => ['year' => $run->year, 'month' => $run->month, 'status' => 'draft'],
                    ]);
                });
            }
            $out[] = [
                'id' => (int) $run->id,
                'year' => (int) $run->year,
                'month' => (int) $run->month,
                'reopened' => $apply,
                'reason' => $apply ? 'أُعيد لمسودة' : 'مرشح للإرجاع',
            ];
        }

        return $out;
    }

    private function runHasPayout(PayrollRun $run): bool
    {
        if ((int) $run->lines()->sum('paid_amount') > 0) {
            return true;
        }

        return PayrollPayout::query()->whereIn('payroll_line_id', $run->lines()->pluck('id'))->exists();
    }

    private function assertMonthEnded(int $year, int $month): void
    {
        if (! $this->monthHasEnded($year, $month)) {
            throw new DomainException('كشف رواتب الشهر يُعدّ ويُعتمد بعد انتهاء الشهر — في بداية الشهر التالي.');
        }
    }

    /**
     * @return Builder<PayrollRun>
     */
    private function laterRuns(PayrollRun $run)
    {
        return PayrollRun::query()->whereRaw('(year * 12 + month) > ?', [$run->year * 12 + $run->month]);
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function monthBounds(int $year, int $month): array
    {
        $start = CarbonImmutable::create($year, $month, 1);

        return [$start->toDateString(), $start->endOfMonth()->toDateString()];
    }
}
