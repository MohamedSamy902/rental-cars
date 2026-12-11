<?php

namespace App\Services\Operations;

use App\Models\AuditLog;
use App\Models\Employee;
use App\Models\Expense;
use App\Models\PettyCashAccount;

class EmployeeExpenseReportService
{
    public function __construct(
        private readonly PettyCashLedgerService $ledger,
        private readonly AuditNarrator $narrator,
    ) {}

    /**
     * Manager report: per-employee overview + optional single-employee full breakdown
     * with date range filter and totals calculated strictly from the returned records.
     *
     * @return array<string, mixed>
     */
    public function report(
        ?int $employeeId = null,
        ?string $from = null,
        ?string $to = null,
        bool $canSeeContracts = true,
    ): array {
        $accounts = PettyCashAccount::query()
            ->with('employee:id,name,job_title,status')
            ->orderBy('id')
            ->get()
            ->keyBy('employee_id');

        $expenseEmployeeIds = Expense::query()
            ->whereNotNull('employee_id')
            ->distinct()
            ->pluck('employee_id')
            ->all();

        $allEmployeeIds = array_values(array_unique(array_merge(
            $accounts->keys()->map(fn ($id) => (int) $id)->all(),
            array_map('intval', $expenseEmployeeIds),
            $employeeId ? [$employeeId] : [],
        )));

        $employees = Employee::query()
            ->when($employeeId, fn ($q) => $q->where('id', $employeeId))
            ->when(! $employeeId && $allEmployeeIds !== [], fn ($q) => $q->whereIn('id', $allEmployeeIds))
            ->orderBy('name')
            ->get(['id', 'name', 'job_title', 'status']);

        $overview = [];
        $selectedDossier = null;

        foreach ($employees as $emp) {
            /** @var PettyCashAccount|null $account */
            $account = $accounts->get($emp->id);
            $dossier = $account
                ? $this->ledger->dossier($account, $canSeeContracts, $from, $to)
                : null;

            $directExpensesQuery = Expense::query()
                ->with(['vehicle:id,brand,model,plate', 'recorder:id,name,phone,email,role_id,employee_id', 'recorder.role:id,name,label', 'recorder.employee:id,name'])
                ->where('employee_id', $emp->id)
                ->where('from_petty_cash', false);
            if ($from) {
                $directExpensesQuery->whereDate('spent_on', '>=', $from);
            }
            if ($to) {
                $directExpensesQuery->whereDate('spent_on', '<=', $to);
            }
            $directExpenses = $directExpensesQuery->orderByDesc('spent_on')->orderByDesc('id')->get();
            $directTotal = (int) $directExpenses->sum('amount');

            $summary = $dossier['summary'] ?? [
                'opening_balance' => 0,
                'total_topup' => 0,
                'total_spent' => 0,
                'total_returned' => 0,
                'balance' => 0,
                'current_balance' => 0,
                'ledger_count' => 0,
                'is_active' => false,
            ];

            $overview[] = [
                'employee_id' => $emp->id,
                'employee_name' => $emp->name,
                'job_title' => $emp->job_title,
                'status' => $emp->status,
                'petty_cash_account_id' => $account?->id,
                'has_petty_cash' => $account !== null,
                'opening_balance' => (int) $summary['opening_balance'],
                'total_topup' => (int) $summary['total_topup'],
                'total_spent' => (int) $summary['total_spent'],
                'total_returned' => (int) $summary['total_returned'],
                'remaining_balance' => (int) $summary['balance'],
                'current_balance' => (int) ($summary['current_balance'] ?? $summary['balance']),
                'direct_expenses_total' => $directTotal,
                'operations_count' => (int) $summary['ledger_count'] + $directExpenses->count(),
            ];

            if ($employeeId !== null && (int) $emp->id === $employeeId) {
                $auditRows = $this->employeeAuditLogs($emp->id, $account?->id, $from, $to);

                $selectedDossier = [
                    'employee' => [
                        'id' => $emp->id,
                        'name' => $emp->name,
                        'job_title' => $emp->job_title,
                        'status' => $emp->status,
                        'petty_cash_account_id' => $account?->id,
                        'is_active' => $account ? (bool) $account->is_active : false,
                    ],
                    'period' => [
                        'from' => $from,
                        'to' => $to,
                    ],
                    'summary' => [
                        'opening_balance' => (int) $summary['opening_balance'],
                        'total_topup' => (int) $summary['total_topup'],
                        'total_spent' => (int) $summary['total_spent'],
                        'total_returned' => (int) $summary['total_returned'],
                        'remaining_balance' => (int) $summary['balance'],
                        'current_balance' => (int) ($summary['current_balance'] ?? $summary['balance']),
                        'direct_expenses_total' => $directTotal,
                        'records_count' => count($dossier['ledger'] ?? []),
                    ],
                    'records' => $dossier['ledger'] ?? [],
                    'periods' => $dossier['periods'] ?? [],
                    'direct_expenses' => $directExpenses->map(fn (Expense $e) => [
                        'id' => $e->id,
                        'title' => $e->title,
                        'category' => $e->category,
                        'amount' => (int) $e->amount,
                        'spent_on' => $e->spent_on?->toDateString(),
                        'payment_method' => $e->payment_method,
                        'recorded_by_name' => $e->recorder?->displayName(),
                        'vehicle' => $e->vehicle ? [
                            'id' => $e->vehicle->id,
                            'plate' => $e->vehicle->plate,
                            'label' => trim(($e->vehicle->brand ?? '').' '.($e->vehicle->model ?? '')).' · '.($e->vehicle->plate ?? ''),
                        ] : null,
                        'notes' => $e->notes,
                    ])->values()->all(),
                    'audit_logs' => $auditRows,
                ];
            }
        }

        // Totals across overview (computed strictly from the overview rows)
        $grandTotals = [
            'employees_count' => count($overview),
            'total_topup' => array_sum(array_column($overview, 'total_topup')),
            'total_spent' => array_sum(array_column($overview, 'total_spent')),
            'total_returned' => array_sum(array_column($overview, 'total_returned')),
            'total_remaining' => array_sum(array_column($overview, 'remaining_balance')),
            'total_current_balance' => array_sum(array_column($overview, 'current_balance')),
        ];

        return [
            'period' => [
                'from' => $from,
                'to' => $to,
            ],
            'totals' => $grandTotals,
            'employees' => $overview,
            'selected' => $selectedDossier,
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function employeeAuditLogs(int $employeeId, ?int $accountId, ?string $from, ?string $to): array
    {
        $expenseIds = Expense::query()
            ->where('employee_id', $employeeId)
            ->pluck('id')
            ->all();

        $query = AuditLog::query()
            ->with([
                'user:id,name,phone,email,role_id,employee_id',
                'user.role:id,name,label',
                'user.employee:id,name,job_title',
            ])
            ->where(function ($q) use ($accountId, $expenseIds) {
                $hasCondition = false;
                if ($accountId) {
                    $q->where(function ($sub) use ($accountId) {
                        $sub->where('record_type', PettyCashAccount::class)
                            ->where('record_id', $accountId);
                    });
                    $hasCondition = true;
                }
                if ($expenseIds !== []) {
                    $method = $hasCondition ? 'orWhere' : 'where';
                    $q->{$method}(function ($sub) use ($expenseIds) {
                        $sub->where('record_type', Expense::class)
                            ->whereIn('record_id', $expenseIds);
                    });
                    $hasCondition = true;
                }
                if (! $hasCondition) {
                    $q->whereRaw('1 = 0');
                }
            });

        if ($from) {
            $query->whereDate('created_at', '>=', $from);
        }
        if ($to) {
            $query->whereDate('created_at', '<=', $to);
        }

        return $query->latest('id')->limit(100)->get()->map(function (AuditLog $log) {
            $user = $log->user;

            return [
                'id' => $log->id,
                'action' => $log->action,
                'summary' => $this->narrator->summarizeForUser($log, $user),
                'user_id' => $log->user_id,
                'user_name' => $user?->displayName(),
                'before' => $log->before,
                'after' => $log->after,
                'created_at' => $log->created_at?->toIso8601String(),
            ];
        })->values()->all();
    }
}
