<?php

namespace App\Services\Hr;

use App\Models\AuditLog;
use App\Models\Employee;
use App\Models\Expense;
use App\Models\InventoryBatch;
use App\Models\PettyCashAccount;
use App\Models\PettyCashMovement;
use App\Models\User;
use App\Models\WorkOrderLine;
use App\Services\Operations\PettyCashService;
use App\Support\EmployeeName;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class EmployeeMergeService
{
    public function __construct(
        private readonly PettyCashService $pettyCash,
    ) {}

    /**
     * Merge source HR employee into keep (login/custody target). Soft-deletes source.
     * Does not create new accounting entries — reassigns rows only (live-data safe).
     *
     * @return array{from_id:int,to_id:int,petty_cash_moved:int,reassigned:array<string,int>}
     */
    public function mergeInto(Employee $from, Employee $to, User $actor): array
    {
        if ((int) $from->id === (int) $to->id) {
            throw new DomainException('لا يمكن دمج الموظف على نفسه.');
        }

        if ($from->trashed()) {
            throw new DomainException('الموظف المصدر محذوف مسبقاً.');
        }

        if ($to->trashed()) {
            throw new DomainException('الموظف الهدف محذوف ولا يمكن الدمج عليه.');
        }

        return DB::transaction(function () use ($from, $to, $actor) {
            $from = Employee::query()->lockForUpdate()->findOrFail($from->id);
            $to = Employee::query()->lockForUpdate()->findOrFail($to->id);

            $counts = [
                'users' => 0,
                'expenses' => 0,
                'work_order_lines' => 0,
                'inventory_batches' => 0,
                'salary_advances' => 0,
                'payroll_lines' => 0,
                'employee_assignments' => 0,
                'petty_cash_movements' => 0,
            ];

            // Super-admin system accounts must stay without HR employee_id.
            $clearedSuper = User::query()
                ->where('employee_id', $from->id)
                ->whereHas('role', fn ($q) => $q->where('name', 'super_admin'))
                ->update(['employee_id' => null]);

            $counts['users'] = User::query()
                ->where('employee_id', $from->id)
                ->whereDoesntHave('role', fn ($q) => $q->where('name', 'super_admin'))
                ->update(['employee_id' => $to->id]);
            $counts['users'] += $clearedSuper;

            $counts['expenses'] = Expense::query()
                ->where('employee_id', $from->id)
                ->update(['employee_id' => $to->id]);

            if (Schema::hasColumn('work_order_lines', 'petty_cash_employee_id')) {
                $counts['work_order_lines'] = WorkOrderLine::query()
                    ->where('petty_cash_employee_id', $from->id)
                    ->update(['petty_cash_employee_id' => $to->id]);
            }

            if (Schema::hasColumn('inventory_batches', 'petty_cash_employee_id')) {
                $counts['inventory_batches'] = InventoryBatch::query()
                    ->where('petty_cash_employee_id', $from->id)
                    ->update(['petty_cash_employee_id' => $to->id]);
            }

            if (Schema::hasTable('salary_advances')) {
                $counts['salary_advances'] = DB::table('salary_advances')
                    ->where('employee_id', $from->id)
                    ->update(['employee_id' => $to->id]);
            }

            if (Schema::hasTable('payroll_lines')) {
                // لا نكرّر بند الموظف في نفس الكشف: البند المتعارض يبقى على السجل المصدر (تاريخ مالي سليم).
                $runsWithTarget = DB::table('payroll_lines')->where('employee_id', $to->id)->pluck('payroll_run_id');
                $counts['payroll_lines'] = DB::table('payroll_lines')
                    ->where('employee_id', $from->id)
                    ->whereNotIn('payroll_run_id', $runsWithTarget)
                    ->update(['employee_id' => $to->id]);
            }

            if (Schema::hasTable('employee_assignments')) {
                $counts['employee_assignments'] = DB::table('employee_assignments')
                    ->where('employee_id', $from->id)
                    ->update(['employee_id' => $to->id]);
            }

            $pettyMoved = $this->mergePettyCashAccounts($from, $to);
            $counts['petty_cash_movements'] = $pettyMoved;

            $patch = [];
            if (! $to->job_title && $from->job_title) {
                $patch['job_title'] = $from->job_title;
            }
            if ((int) ($to->base_salary ?? 0) === 0 && (int) ($from->base_salary ?? 0) > 0) {
                $patch['base_salary'] = (int) $from->base_salary;
            }
            if ($patch !== []) {
                $to->update($patch);
            }

            $from->update(['status' => 'ended']);
            $from->delete();

            AuditLog::query()->create([
                'user_id' => $actor->id,
                'action' => 'employee_merged',
                'record_type' => Employee::class,
                'record_id' => $to->id,
                'before' => [
                    'from_employee_id' => $from->id,
                    'from_name' => $from->name,
                    'to_employee_id' => $to->id,
                    'to_name' => $to->name,
                ],
                'after' => [
                    'kept_employee_id' => $to->id,
                    'merged_employee_id' => $from->id,
                    'petty_cash_movements' => $pettyMoved,
                    'reassigned' => $counts,
                ],
            ]);

            return [
                'from_id' => (int) $from->id,
                'to_id' => (int) $to->id,
                'petty_cash_moved' => $pettyMoved,
                'reassigned' => $counts,
            ];
        });
    }

    /**
     * Find an active (non-deleted) employee with the same normalized name.
     */
    public function findActiveByName(string $name, ?int $exceptId = null): ?Employee
    {
        $normalized = EmployeeName::normalize($name);
        if ($normalized === '') {
            return null;
        }

        $q = Employee::query()->where('status', 'active');
        if ($exceptId) {
            $q->where('id', '!=', $exceptId);
        }

        /** @var Employee|null $match */
        $match = $q->get()->first(fn (Employee $e) => EmployeeName::equals($e->name, $normalized));

        return $match;
    }

    /**
     * Resolve HR employee for staff create: reuse same-name active row or create.
     *
     * @param  array{job_title?:?string,hired_on?:?string,base_salary?:int|float|string|null}  $attrs
     */
    public function resolveOrCreateForStaff(string $name, array $attrs = []): Employee
    {
        $normalized = EmployeeName::normalize($name);
        if ($normalized === '') {
            throw new DomainException('اسم الموظف مطلوب.');
        }

        $existing = $this->findActiveByName($normalized);
        if ($existing) {
            $patch = [];
            if (! $existing->job_title && ! empty($attrs['job_title'])) {
                $patch['job_title'] = $attrs['job_title'];
            }
            if ((int) ($existing->base_salary ?? 0) === 0 && isset($attrs['base_salary']) && (int) $attrs['base_salary'] > 0) {
                $patch['base_salary'] = (int) $attrs['base_salary'];
            }
            if ($patch !== []) {
                $existing->update($patch);
            }

            return $existing->fresh() ?? $existing;
        }

        return Employee::query()->create([
            'name' => $normalized,
            'job_title' => $attrs['job_title'] ?? null,
            'hired_on' => $attrs['hired_on'] ?? now()->toDateString(),
            'base_salary' => (int) ($attrs['base_salary'] ?? 0),
            'status' => 'active',
        ]);
    }

    private function mergePettyCashAccounts(Employee $from, Employee $to): int
    {
        $sourceAccounts = PettyCashAccount::query()
            ->where('employee_id', $from->id)
            ->lockForUpdate()
            ->orderBy('id')
            ->get();

        if ($sourceAccounts->isEmpty()) {
            return 0;
        }

        $target = PettyCashAccount::query()
            ->where('employee_id', $to->id)
            ->lockForUpdate()
            ->orderByDesc('is_active')
            ->orderBy('id')
            ->first();

        $moved = 0;

        if (! $target) {
            // Promote the oldest source account onto the keep employee.
            /** @var PettyCashAccount $first */
            $first = $sourceAccounts->first();
            $first->update([
                'employee_id' => $to->id,
                'is_active' => true,
            ]);
            $target = $first->fresh();
            $sourceAccounts = $sourceAccounts->slice(1)->values();
        }

        if (! $target) {
            return 0;
        }

        foreach ($sourceAccounts as $source) {
            if ((int) $source->id === (int) $target->id) {
                continue;
            }

            $count = PettyCashMovement::query()
                ->where('petty_cash_account_id', $source->id)
                ->update(['petty_cash_account_id' => $target->id]);
            $moved += $count;

            $opening = (int) ($target->opening_balance ?? 0) + (int) ($source->opening_balance ?? 0);
            $target->opening_balance = $opening;
            $target->is_active = true;
            $target->limit_amount = max((int) $target->limit_amount, (int) $source->limit_amount);
            $target->balance = $this->pettyCash->calculateBalanceFromDb((int) $target->id, $opening);
            $target->save();

            // Drop empty duplicate account shell (movements already reassigned).
            $source->delete();
        }

        // Rebuild running balance markers on the kept account.
        $this->rebuildMovementBalances($target);

        return $moved;
    }

    private function rebuildMovementBalances(PettyCashAccount $account): void
    {
        $opening = (int) ($account->opening_balance ?? 0);
        $running = $opening;
        $rows = PettyCashMovement::query()
            ->where('petty_cash_account_id', $account->id)
            ->orderBy('moved_on')
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        foreach ($rows as $row) {
            $before = $running;
            $amount = (int) $row->amount;
            $type = (string) $row->type;
            if ($type === 'topup' || $type === 'reversal') {
                $running += $amount;
            } elseif ($type === 'spend' || $type === 'return') {
                $running -= $amount;
            } elseif ($type === 'adjust') {
                $running = $amount;
            } elseif ($type === 'clearance') {
                $running = 0;
            }
            $row->balance_before = $before;
            $row->balance_after = $running;
            $row->save();
        }

        $account->balance = $running;
        $account->save();
    }
}
