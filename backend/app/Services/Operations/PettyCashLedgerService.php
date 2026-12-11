<?php

namespace App\Services\Operations;

use App\Models\Expense;
use App\Models\PettyCashAccount;
use App\Models\PettyCashMovement;
use App\Models\WorkOrder;
use App\Models\WorkOrderLine;
use App\Support\MaintenanceContractLabel;

class PettyCashLedgerService
{
    public function __construct(
        private readonly PettyCashPeriodService $periods,
    ) {}

    /**
     * Full custody dossier: KPIs + chronological ledger with running balance,
     * actor attribution, source tracing, and optional date range filter.
     *
     * @return array<string, mixed>
     */
    public function dossier(
        PettyCashAccount $account,
        bool $canSeeContracts = true,
        ?string $from = null,
        ?string $to = null,
    ): array {
        $account->load('employee:id,name,job_title,status');

        $movements = PettyCashMovement::query()
            ->with([
                'performer:id,name,phone,email,role_id,employee_id',
                'performer.role:id,name,label',
                'performer.employee:id,name',
                'expense:id,title,category,amount,spent_on,vehicle_id,work_order_id,notes',
                'expense.vehicle:id,brand,model,plate',
            ])
            ->where('petty_cash_account_id', $account->id)
            ->orderBy('moved_on')
            ->orderBy('id')
            ->get();

        $expenses = Expense::query()
            ->with([
                'vehicle:id,brand,model,plate',
                'workOrder:id,workshop,status,opened_on,vehicle_id',
                'recorder:id,name,phone,email,role_id,employee_id',
                'recorder.role:id,name,label',
                'recorder.employee:id,name',
            ])
            ->where('from_petty_cash', true)
            ->where('employee_id', $account->employee_id)
            ->orderBy('spent_on')
            ->orderBy('id')
            ->get();

        $workOrderLines = WorkOrderLine::query()
            ->with([
                'workOrder:id,vehicle_id,workshop,opened_on,opened_at,status,notes',
                'workOrder.vehicle:id,brand,model,plate',
            ])
            ->where('from_petty_cash', true)
            ->where('petty_cash_employee_id', $account->employee_id)
            ->orderBy('id')
            ->get();

        $expensesById = $expenses->keyBy('id');
        $expensesByKey = [];
        foreach ($expenses as $expense) {
            $day = $expense->spent_on?->toDateString() ?? '';
            $expensesByKey[$day.'|'.(int) $expense->amount][] = $expense;
        }

        $woById = [];
        foreach ($workOrderLines as $line) {
            $woId = (int) ($line->work_order_id ?? $line->workOrder?->id ?? 0);
            if ($woId > 0) {
                $woById[$woId][] = $line;
            }
        }

        $workOrderIds = $movements->pluck('work_order_id')->filter()->unique()->values()->all();
        $workOrdersById = $workOrderIds !== []
            ? WorkOrder::query()->with('vehicle:id,brand,model,plate')->whereIn('id', $workOrderIds)->get()->keyBy('id')
            : collect();

        $usedExpenseIds = [];
        foreach ($movements as $m) {
            if ($m->expense_id) {
                $usedExpenseIds[(int) $m->expense_id] = true;
            }
        }

        $ledger = [];
        $running = (int) ($account->opening_balance ?? 0);

        foreach ($movements as $movement) {
            $type = (string) $movement->type;
            $sourceType = (string) ($movement->source_type ?? '');
            $amount = (int) $movement->amount;
            $day = $movement->moved_on?->toDateString() ?? now()->toDateString();
            $direction = 'in';
            $category = 'topup';
            $label = 'إيداع / تغذية عهدة';
            $sourceLabel = $this->resolveSourceLabel($type, $sourceType, $movement);
            $delta = $amount;

            $expense = null;
            $workOrder = null;
            $vehicle = null;
            $parts = [];

            if ($type === 'topup') {
                $direction = 'in';
                $category = 'topup';
                $label = match ($sourceType) {
                    'self_topup' => 'إضافة عهدة ذاتية',
                    'clearance_carry' => 'متبقي مع الموظف بعد التصفية',
                    'clearance_topup' => 'تغذية مع التصفية',
                    default => 'إيداع / تغذية عهدة',
                };
                $delta = $amount;
            } elseif ($type === 'reversal') {
                $direction = 'in';
                $category = 'reversal';
                $label = 'عكس تعديل مصروف';
                $delta = $amount;
                if ($movement->expense_id) {
                    $expense = $expensesById->get($movement->expense_id) ?? $movement->expense;
                    if ($expense) {
                        $label = 'عكس تعديل مصروف · '.$expense->title;
                        $vehicle = $expense->vehicle;
                    }
                }
            } elseif ($type === 'return') {
                $direction = 'out';
                $category = 'settlement';
                $label = 'رد عهدة / تسوية';
                $delta = -$amount;
            } elseif ($type === 'clearance') {
                $direction = 'out';
                $category = 'clearance';
                $label = 'تصفية عهدة';
                // signed delta zeros the running balance regardless of stored amount.
                $delta = -$running;
            } elseif ($type === 'adjust') {
                $delta = $amount - $running;
                if ($delta >= 0) {
                    $direction = 'in';
                    $category = 'topup';
                    $label = 'تعديل رصيد (زيادة)';
                } else {
                    $direction = 'out';
                    $category = 'settlement';
                    $label = 'تسوية / رد مبلغ';
                }
            } else { // spend
                $direction = 'out';
                $delta = -$amount;

                $woId = (int) ($movement->work_order_id ?? 0);
                if ($woId > 0) {
                    $category = 'maintenance';
                    $label = 'أمر شغل صيانة';
                    $lines = $woById[$woId] ?? [];
                    $workOrder = $workOrdersById->get($woId);
                    $vehicle = $workOrder?->vehicle;
                    foreach ($lines as $line) {
                        $parts[] = [
                            'id' => $line->id,
                            'description' => MaintenanceContractLabel::present($line->description, $canSeeContracts),
                            'quantity' => $line->quantity,
                            'unit_price' => $line->unit_price,
                            'amount' => (int) ($line->petty_cash_amount ?: ((int) $line->quantity * (int) $line->unit_price)),
                        ];
                    }
                    if ($workOrder?->workshop) {
                        $label = 'أمر شغل صيانة · '.MaintenanceContractLabel::present($workOrder->workshop, $canSeeContracts);
                    }
                    $sourceLabel = 'أمر شغل #'.$woId;
                } elseif ($sourceType === 'inventory_batch' || str_starts_with((string) ($movement->notes ?? ''), 'شراء مخزون')) {
                    $category = 'inventory';
                    $label = $movement->notes ?: 'شراء مخزون من العهدة';
                    $sourceLabel = 'شراء مخزون';
                } else {
                    $category = 'expense';
                    $label = 'مصروف من العهدة';
                    if ($movement->expense_id) {
                        $expense = $expensesById->get($movement->expense_id) ?? $movement->expense;
                    }
                    if (! $expense) {
                        $bucket = $expensesByKey[$day.'|'.$amount] ?? [];
                        foreach ($bucket as $candidate) {
                            if (isset($usedExpenseIds[$candidate->id])) {
                                continue;
                            }
                            $usedExpenseIds[$candidate->id] = true;
                            $expense = $candidate;
                            break;
                        }
                    }
                    if (! $expense) {
                        $notes = (string) ($movement->notes ?? '');
                        if (str_starts_with($notes, 'مصروف:')) {
                            $title = trim(mb_substr($notes, strlen('مصروف:')));
                            $expense = $expenses->first(function (Expense $e) use ($title, $usedExpenseIds) {
                                return ! isset($usedExpenseIds[$e->id]) && $e->title === $title;
                            });
                            if ($expense) {
                                $usedExpenseIds[$expense->id] = true;
                            }
                        }
                    }
                    if ($expense) {
                        $label = 'مصروف · '.$expense->title;
                        $vehicle = $expense->vehicle;
                        $sourceLabel = 'مصروف #'.$expense->id.($expense->category ? ' · '.$expense->category : '');
                    } elseif (trim((string) ($movement->notes ?? '')) !== '') {
                        // حركات يدوية/بذرة بلا رابط مصروف — البيان من الملاحظات حتى لا تبقى غامضة.
                        $label = trim((string) $movement->notes);
                        $sourceLabel = 'صرف عهدة بلا رابط مصروف';
                    }
                }
            }

            $beforeRow = $running;
            if ($type === 'adjust') {
                $running = $amount;
            } elseif ($type === 'clearance') {
                $running = 0;
            } else {
                $running = $running + $delta;
            }
            $performedByName = $movement->performer?->displayName();
            $signedAmount = $type === 'adjust' || $type === 'clearance'
                ? $delta
                : ($direction === 'in' ? $amount : -$amount);

            $ledger[] = [
                'id' => 'm-'.$movement->id,
                'sort_kind' => 1,
                'sort_num' => (int) $movement->id,
                'movement_id' => $movement->id,
                'occurred_on' => $day,
                'created_at' => $movement->created_at?->toIso8601String(),
                'type' => $type,
                'source_type' => $sourceType !== '' ? $sourceType : $category,
                'source_label' => $sourceLabel,
                'category' => $category,
                'direction' => $direction,
                'label' => $label,
                'amount' => abs($type === 'adjust' || $type === 'clearance' ? $delta : $amount),
                'signed_amount' => $signedAmount,
                'balance_before' => $beforeRow,
                'balance_after' => $running,
                'running_balance' => $running,
                'performed_by_id' => $movement->performed_by,
                'performed_by_name' => $performedByName,
                'notes' => $movement->notes,
                'expense' => $expense ? [
                    'id' => $expense->id,
                    'title' => $expense->title,
                    'category' => $expense->category,
                    'amount' => (int) $expense->amount,
                    'spent_on' => $expense->spent_on?->toDateString(),
                    'vehicle_id' => $expense->vehicle_id,
                    'work_order_id' => $expense->work_order_id,
                ] : null,
                'work_order' => $workOrder ? [
                    'id' => $workOrder->id,
                    'workshop' => MaintenanceContractLabel::present($workOrder->workshop, $canSeeContracts),
                    'status' => $workOrder->status,
                    'opened_on' => $workOrder->opened_on?->toDateString() ?? ($workOrder->opened_at?->toDateString()),
                    'vehicle_id' => $workOrder->vehicle_id,
                ] : null,
                'vehicle' => $vehicle ? [
                    'id' => $vehicle->id,
                    'brand' => $vehicle->brand,
                    'model' => $vehicle->model,
                    'plate' => $vehicle->plate,
                    'label' => trim(($vehicle->brand ?? '').' '.($vehicle->model ?? '')).' · '.($vehicle->plate ?? ''),
                ] : null,
                'parts' => $parts,
            ];
        }

        // Historical orphan expenses without a matching movement row
        foreach ($expenses as $expense) {
            if (isset($usedExpenseIds[$expense->id])) {
                continue;
            }
            $amount = (int) $expense->amount;
            $day = $expense->spent_on?->toDateString() ?? now()->toDateString();
            $vehicle = $expense->vehicle;
            $ledger[] = [
                'id' => 'e-'.$expense->id,
                'sort_kind' => 2,
                'sort_num' => (int) $expense->id,
                'movement_id' => null,
                'occurred_on' => $day,
                'created_at' => $expense->created_at?->toIso8601String(),
                'type' => 'spend',
                'source_type' => 'expense',
                'source_label' => 'مصروف #'.$expense->id.($expense->category ? ' · '.$expense->category : ''),
                'category' => 'expense',
                'direction' => 'out',
                'label' => 'مصروف · '.$expense->title,
                'amount' => $amount,
                'signed_amount' => -$amount,
                'balance_before' => 0,
                'balance_after' => 0,
                'running_balance' => 0,
                'performed_by_id' => $expense->recorded_by,
                'performed_by_name' => $expense->recorder?->displayName(),
                'notes' => $expense->notes,
                'expense' => [
                    'id' => $expense->id,
                    'title' => $expense->title,
                    'category' => $expense->category,
                    'amount' => $amount,
                    'spent_on' => $day,
                    'vehicle_id' => $expense->vehicle_id,
                    'work_order_id' => $expense->work_order_id,
                ],
                'work_order' => null,
                'vehicle' => $vehicle ? [
                    'id' => $vehicle->id,
                    'brand' => $vehicle->brand,
                    'model' => $vehicle->model,
                    'plate' => $vehicle->plate,
                    'label' => trim(($vehicle->brand ?? '').' '.($vehicle->model ?? '')).' · '.($vehicle->plate ?? ''),
                ] : null,
                'parts' => [],
            ];
        }

        // Strict numeric chronological sort (fixes strcmp 'm-10' < 'm-2' bug)
        usort($ledger, static function (array $a, array $b): int {
            $cmp = strcmp((string) $a['occurred_on'], (string) $b['occurred_on']);
            if ($cmp !== 0) {
                return $cmp;
            }
            if ($a['sort_kind'] !== $b['sort_kind']) {
                return $a['sort_kind'] <=> $b['sort_kind'];
            }

            return $a['sort_num'] <=> $b['sort_num'];
        });

        $movementNet = 0;
        foreach ($ledger as $row) {
            $movementNet += (int) $row['signed_amount'];
        }

        $storedBalance = (int) $account->balance;
        $explicitOpening = (int) ($account->opening_balance ?? 0);
        $opening = $explicitOpening !== 0 ? $explicitOpening : ($storedBalance - $movementNet);

        if ($opening !== 0) {
            $openingDay = $ledger[0]['occurred_on'] ?? $account->created_at?->toDateString() ?? now()->toDateString();
            array_unshift($ledger, [
                'id' => 'opening',
                'sort_kind' => 0,
                'sort_num' => 0,
                'movement_id' => null,
                'occurred_on' => $openingDay,
                'created_at' => $account->created_at?->toIso8601String(),
                'type' => 'opening',
                'source_type' => 'opening',
                'source_label' => 'رصيد افتتاحي',
                'category' => 'opening',
                'direction' => $opening >= 0 ? 'in' : 'out',
                'label' => 'رصيد افتتاحي (فرق غير مُسجَّل كحركة)',
                'amount' => abs($opening),
                'signed_amount' => $opening,
                'balance_before' => 0,
                'balance_after' => $opening,
                'running_balance' => $opening,
                'is_computed' => true,
                'performed_by_id' => null,
                'performed_by_name' => null,
                'notes' => 'يوضّح الفرق بين رصيد الحساب ومجموع الحركات دون إنشاء حركة أو تعديل الرصيد.',
                'expense' => null,
                'work_order' => null,
                'vehicle' => null,
                'parts' => [],
            ]);
        }

        // Recompute exact running balance after chronological sort.
        $running = 0;
        foreach ($ledger as &$row) {
            $row['balance_before'] = $running;
            $running += (int) $row['signed_amount'];
            $row['balance_after'] = $running;
            $row['running_balance'] = $running;
            unset($row['sort_kind'], $row['sort_num']);
        }
        unset($row);

        $currentBalance = $running;

        // Optional period filter — preserve opening balance strictly before $from
        $openingBeforePeriod = 0;
        $visibleLedger = [];
        foreach ($ledger as $row) {
            $day = (string) $row['occurred_on'];
            if ($from !== null && $from !== '' && $day < $from) {
                $openingBeforePeriod += (int) $row['signed_amount'];

                continue;
            }
            if ($to !== null && $to !== '' && $day > $to) {
                continue;
            }
            $visibleLedger[] = $row;
        }

        // Compute KPI totals strictly from the returned ledger rows so summary === sum(rows)
        // بلا فلتر تاريخ: الملخص الظاهر يبدأ من آخر تصفية (إن وُجدت) مع الإبقاء على السجل الكامل.
        $kpiRows = $visibleLedger;
        $lastClearedOn = null;
        $hasDateFilter = ($from !== null && $from !== '') || ($to !== null && $to !== '');
        if (! $hasDateFilter) {
            $cutIndex = null;
            foreach ($visibleLedger as $idx => $row) {
                if ((string) $row['type'] === 'clearance' || (string) $row['category'] === 'clearance') {
                    $cutIndex = $idx;
                    $lastClearedOn = (string) $row['occurred_on'];
                }
            }
            if ($cutIndex !== null) {
                $kpiRows = array_slice($visibleLedger, $cutIndex + 1);
            }
        }

        $lifetimeTopup = 0;
        $lifetimeSpent = 0;
        $lifetimeReturned = 0;
        foreach ($visibleLedger as $row) {
            $cat = (string) $row['category'];
            $signed = (int) $row['signed_amount'];
            $hasMovement = array_key_exists('movement_id', $row) && $row['movement_id'] !== null;
            if ($cat === 'opening' || $cat === 'clearance') {
                continue;
            }
            if (! $hasMovement) {
                continue;
            }
            if ($cat === 'topup') {
                $lifetimeTopup += abs($signed);
            } elseif ($cat === 'reversal') {
                $lifetimeSpent = max(0, $lifetimeSpent - abs($signed));
            } elseif ($cat === 'settlement') {
                $lifetimeReturned += abs($signed);
            } else {
                $lifetimeSpent += abs($signed);
            }
        }

        $totalTopup = 0;
        $totalSpent = 0;
        $totalReturned = 0;
        $openingInPeriod = 0;
        foreach ($kpiRows as $row) {
            $cat = (string) $row['category'];
            $signed = (int) $row['signed_amount'];
            $hasMovement = array_key_exists('movement_id', $row) && $row['movement_id'] !== null;

            // رصيد افتتاحي محسوب للتوفيق مع مصروفات يتيمة = للتدقيق في السجل فقط، لا يدخل كروت الملخص.
            if ($cat === 'opening') {
                if (! empty($row['is_computed'])) {
                    continue;
                }
                $openingInPeriod += $signed;

                continue;
            }

            // مصروف/بند بدون حركة عهدة يظهر في السجل للتدقيق ولا يضخّم إجمالي المنصرف الظاهر.
            if (! $hasMovement && $cat !== 'clearance') {
                continue;
            }

            if ($cat === 'topup') {
                $totalTopup += abs($signed);
            } elseif ($cat === 'reversal') {
                $totalSpent -= abs($signed);
            } elseif ($cat === 'settlement') {
                $totalReturned += abs($signed);
            } elseif ($cat === 'clearance') {
                // التصفية نفسها لا تدخل إجماليات الفترة الجديدة.
                continue;
            } else {
                $totalSpent += abs($signed);
            }
        }
        $totalSpent = max(0, $totalSpent);

        $periodRemaining = ($from !== null && $from !== '')
            ? ($openingBeforePeriod + $openingInPeriod + $totalTopup - $totalSpent - $totalReturned)
            : ($hasDateFilter
                ? ($opening + $totalTopup - $totalSpent - $totalReturned)
                : $currentBalance);

        // opening_balance يُظهر فرق التوفيق المحسوب (إن وُجد) للتدقيق دون إعادة كتابة الرصيد (ك٫١ / V4-04).
        // بعد التصفية: الفترة الجديدة تبدأ من صفر ظاهر.
        $summaryOpening = ($from !== null && $from !== '')
            ? ($openingBeforePeriod + $openingInPeriod)
            : ($lastClearedOn !== null ? 0 : $opening);

        $ledgerNewestFirst = array_reverse($visibleLedger);
        $periods = $this->periods->buildPeriods($ledgerNewestFirst);
        $openPeriod = $periods[0] ?? null;

        return [
            'account' => $account,
            'summary' => [
                'employee_name' => $account->employee?->name,
                'employee_role' => $account->employee?->job_title,
                'limit_amount' => (int) $account->limit_amount,
                'opening_balance' => $summaryOpening,
                'total_topup' => $totalTopup,
                'total_spent' => $totalSpent,
                'total_returned' => $totalReturned,
                'lifetime_topup' => $lifetimeTopup,
                'lifetime_spent' => $lifetimeSpent,
                'lifetime_returned' => $lifetimeReturned,
                'balance' => ($from !== null || $to !== null) ? $periodRemaining : $currentBalance,
                'current_balance' => $currentBalance,
                'last_cleared_on' => $lastClearedOn,
                'is_active' => (bool) $account->is_active,
                'ledger_count' => count($visibleLedger),
                'movements_after_clearance' => (int) ($openPeriod['items_count'] ?? 0),
                'spent_after_clearance' => (int) ($openPeriod['spend_total'] ?? 0),
            ],
            'ledger' => $ledgerNewestFirst, // newest first while preserving exact chronological running balance
            'periods' => $periods,
            'movements' => $movements->sortByDesc('id')->values(),
            'linked_expenses' => $expenses->sortByDesc('id')->values(),
            'linked_work_orders' => $workOrderLines->sortByDesc('id')->values(),
        ];
    }

    private function resolveSourceLabel(string $type, string $sourceType, PettyCashMovement $movement): string
    {
        return match ($sourceType) {
            'self_topup' => 'إضافة عهدة ذاتية',
            'manual_topup' => 'تغذية إدارية',
            'clearance_carry' => 'متبقي مع الموظف بعد التصفية',
            'clearance_topup' => 'تغذية مع التصفية',
            'expense' => $movement->expense_id ? 'مصروف #'.$movement->expense_id : 'مصروف من العهدة',
            'expense_reversal' => $movement->expense_id ? 'عكس تعديل مصروف #'.$movement->expense_id : 'عكس مصروف',
            'work_order' => $movement->work_order_id ? 'أمر شغل #'.$movement->work_order_id : 'أمر شغل صيانة',
            'inventory_batch' => 'شراء مخزون',
            'return' => 'رد / استرداد عهدة',
            'adjust' => 'تسوية رصيد',
            'clearance' => 'تصفية عهدة',
            default => match ($type) {
                'topup' => 'تغذية عهدة',
                'reversal' => 'عكس تعديل مصروف',
                'return' => 'رد عهدة',
                'adjust' => 'تسوية رصيد',
                'clearance' => 'تصفية عهدة',
                default => $movement->work_order_id ? 'أمر شغل #'.$movement->work_order_id : 'صرف عهدة',
            },
        };
    }
}
