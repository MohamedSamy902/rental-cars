<?php

namespace App\Services\Fleet;

use App\Models\Contract;
use App\Models\Expense;
use App\Models\JournalLine;
use App\Models\Vehicle;
use App\Models\WorkOrder;
use App\Services\Accounting\MonthAllocationService;
use App\Services\Accounting\VehicleReceiptsService;
use Carbon\CarbonImmutable;
use DateTimeImmutable;

/**
 * ملخص تشغيلي شهري لعربية واحدة: أيام إيجار · مجموع المبالغ · مستحق · مستلم فعلاً · غير مستلم · صيانة · مصروفات · مستحق المالك · صافي ربح.
 * الربح = مجموع المبالغ (إيجار + رسوم الشهر) − صيانة − مصروفات − مستحق المالك، سواء استُلم المبلغ أو لا. المستلم وغير المستلم يُعرضان للمتابعة.
 * القراءة فقط — بلا كتابة قيود (ك٫١).
 */
class VehicleMonthlySummaryService
{
    public function __construct(
        private readonly MonthAllocationService $allocation,
        private readonly OwnerRentSchedule $ownerSchedule,
        private readonly VehicleOwnerService $owners,
        private readonly VehicleReceiptsService $receipts,
    ) {}

    /**
     * @return array{
     *   vehicle_id: int,
     *   months: list<array<string, mixed>>
     * }
     */
    public function forVehicle(Vehicle $vehicle, int $monthsBack = 12, bool $includeDetails = true): array
    {
        $monthsBack = max(1, min(36, $monthsBack));
        $tz = config('app.timezone', 'Africa/Cairo');
        $today = CarbonImmutable::now($tz)->startOfDay();
        $oldest = $today->startOfMonth()->subMonths($monthsBack - 1);
        $rangeStart = $oldest->toDateString();
        $rangeEnd = $today->endOfMonth()->toDateString();

        $daysByYm = $this->rentedDaysByMonth($vehicle->id, $oldest, $today);
        $incomeByYm = $this->journalIncomeByMonth($vehicle->id, $rangeStart, $rangeEnd, $tz);
        $maintenanceByYm = $this->maintenanceByMonth($vehicle->id, $rangeStart, $rangeEnd);
        $expensesByYm = $this->expensesByMonth($vehicle->id, $rangeStart, $rangeEnd);
        $ownerCostByYm = $this->ownerCostByMonth($vehicle, $today);
        $receivedByYm = $this->receipts->netByVehicleAndMonth($rangeStart, $rangeEnd, (int) $vehicle->id)[(int) $vehicle->id] ?? [];

        $contractsByYm = $includeDetails
            ? $this->contractDetailsByMonth($vehicle->id, $oldest, $today)
            : [];
        $workOrdersByYm = $includeDetails
            ? $this->workOrderDetailsByMonth($vehicle->id, $rangeStart, $rangeEnd)
            : [];
        $expenseRowsByYm = $includeDetails
            ? $this->expenseDetailsByMonth($vehicle->id, $rangeStart, $rangeEnd)
            : [];

        $months = [];
        for ($i = 0; $i < $monthsBack; $i++) {
            $cursor = $today->startOfMonth()->subMonths($i);
            $ym = $cursor->format('Y-m');
            $rent = (int) ($incomeByYm[$ym]['rent'] ?? 0);
            $fees = (int) ($incomeByYm[$ym]['fees'] ?? 0);
            $maintenance = (int) ($maintenanceByYm[$ym] ?? 0);
            $expenses = (int) ($expensesByYm[$ym] ?? 0);
            $ownerCost = (int) ($ownerCostByYm[$ym] ?? 0);
            $days = (int) ($daysByYm[$ym] ?? 0);
            $revenue = $rent + $fees;
            $received = (int) ($receivedByYm[$ym] ?? 0);
            $uncollected = max(0, $revenue - $received);
            $amountsTotal = $revenue;
            $profit = $amountsTotal - $maintenance - $expenses - $ownerCost;

            $hasActivity = $days > 0 || $revenue !== 0 || $received !== 0 || $maintenance !== 0 || $expenses !== 0 || $ownerCost !== 0
                || ! empty($contractsByYm[$ym]) || ! empty($workOrdersByYm[$ym]) || ! empty($expenseRowsByYm[$ym]);

            $row = [
                'year' => (int) $cursor->format('Y'),
                'month' => (int) $cursor->format('n'),
                'year_month' => $ym,
                'label' => $cursor->locale(app()->getLocale() ?: 'ar')->translatedFormat('F Y'),
                'is_current' => $i === 0,
                'has_activity' => $hasActivity,
                'rented_days' => $days,
                'rent_revenue' => $rent,
                'fees_revenue' => $fees,
                'revenue' => $revenue,
                'amounts_total' => $amountsTotal,
                'received' => $received,
                'uncollected' => $uncollected,
                'maintenance' => $maintenance,
                'expenses' => $expenses,
                'owner_cost' => $ownerCost,
                'profit' => $profit,
                'contracts_count' => count($contractsByYm[$ym] ?? []),
                'work_orders_count' => count($workOrdersByYm[$ym] ?? []),
                'expenses_count' => count($expenseRowsByYm[$ym] ?? []),
            ];
            if ($includeDetails) {
                $row['details'] = [
                    'contracts' => $contractsByYm[$ym] ?? [],
                    'work_orders' => $workOrdersByYm[$ym] ?? [],
                    'expenses' => $expenseRowsByYm[$ym] ?? [],
                ];
            }
            $months[] = $row;
        }

        return [
            'vehicle_id' => (int) $vehicle->id,
            'months' => $months,
        ];
    }

    /**
     * مستحق المالك للعربية لكل شهر (نفس جدول المستحقات) — يشمل الشهر الحالي كاملاً.
     *
     * @return array<string, int>
     */
    private function ownerCostByMonth(Vehicle $vehicle, CarbonImmutable $today): array
    {
        $monthly = (int) ($vehicle->owner_monthly_amount ?? 0);
        if (! $vehicle->owner_id || $monthly < 1) {
            return [];
        }

        return $this->ownerSchedule->shares(
            $vehicle->owner_agreement_starts_on?->toDateString(),
            $vehicle->owner_agreement_ends_on?->toDateString(),
            $monthly,
            $today->startOfMonth()->addMonth()->toDateString(),
            $this->owners->duesCountsFrom(),
        );
    }

    /**
     * @return array<string, int>
     */
    private function rentedDaysByMonth(int $vehicleId, CarbonImmutable $fromMonth, CarbonImmutable $today): array
    {
        $horizonEnd = $today->endOfDay();
        $contracts = Contract::query()
            ->where('vehicle_id', $vehicleId)
            ->whereIn('status', ['active', 'completed'])
            ->whereNotNull('starts_at')
            ->get(['id', 'starts_at', 'planned_ends_at', 'actual_ends_at', 'period_rent', 'approved_days', 'status']);

        $byYm = [];
        foreach ($contracts as $contract) {
            $start = $contract->starts_at?->toDateTimeImmutable();
            if (! $start) {
                continue;
            }
            $endRaw = $contract->actual_ends_at ?? $contract->planned_ends_at;
            $end = $endRaw
                ? DateTimeImmutable::createFromInterface($endRaw)
                : $horizonEnd->toDateTimeImmutable();
            if ($contract->status === 'active' && $end > $horizonEnd->toDateTimeImmutable()) {
                $end = $horizonEnd->toDateTimeImmutable();
            }
            if ($end <= $start) {
                continue;
            }

            $periodRent = (int) ($contract->period_rent ?: 0);
            if ($periodRent < 1) {
                $periodRent = max(1, (int) ($contract->approved_days ?: 1));
            }

            foreach ($this->allocation->allocateRentByMonth($start, $end, $periodRent) as $slice) {
                $ym = sprintf('%04d-%02d', $slice['year'], $slice['month']);
                if ($ym < $fromMonth->format('Y-m') || $ym > $today->format('Y-m')) {
                    continue;
                }
                $byYm[$ym] = ($byYm[$ym] ?? 0) + (int) $slice['days'];
            }
        }

        return $byYm;
    }

    /**
     * @return array<string, array{rent: int, fees: int}>
     */
    private function journalIncomeByMonth(int $vehicleId, string $rangeStart, string $rangeEnd, string $tz): array
    {
        $feeCodes = ['4100', '4200', '4300', '4400'];
        $rows = JournalLine::query()
            ->join('journal_entries', 'journal_entries.id', '=', 'journal_lines.journal_entry_id')
            ->join('accounts', 'accounts.id', '=', 'journal_lines.account_id')
            ->whereNull('journal_lines.deleted_at')
            ->whereNull('journal_entries.deleted_at')
            ->where('journal_lines.vehicle_id', $vehicleId)
            ->whereIn('accounts.code', array_merge(['4000'], $feeCodes))
            ->whereBetween('journal_entries.entry_date', [$rangeStart, $rangeEnd])
            ->get([
                'accounts.code as account_code',
                'journal_entries.entry_date as entry_date',
                'journal_lines.debit as debit',
                'journal_lines.credit as credit',
            ]);

        $byYm = [];
        foreach ($rows as $row) {
            $ym = CarbonImmutable::parse((string) $row->entry_date, $tz)->format('Y-m');
            if (! isset($byYm[$ym])) {
                $byYm[$ym] = ['rent' => 0, 'fees' => 0];
            }
            $net = (int) $row->credit - (int) $row->debit;
            if ((string) $row->account_code === '4000') {
                $byYm[$ym]['rent'] += $net;
            } else {
                $byYm[$ym]['fees'] += $net;
            }
        }

        return $byYm;
    }

    /**
     * إجماليات عمر العربية بنفس قواعد الملخص الشهري: الصيانة = تكلفة أوامر الشغل،
     * والمصروفات = مصروفات العربية بدون مرايا صيانة أوامر الشغل (تفاديًا للعدّ المزدوج).
     *
     * @return array{maintenance: int, expenses: int}
     */
    public function lifetimeTotals(int $vehicleId): array
    {
        $maintenance = (int) WorkOrder::query()
            ->where('vehicle_id', $vehicleId)
            ->selectRaw('COALESCE(SUM(parts_cost), 0) + COALESCE(SUM(labor_cost), 0) as total')
            ->value('total');

        $expenses = (int) Expense::query()
            ->where('vehicle_id', $vehicleId)
            ->where(function ($q) {
                $q->where('category', '!=', 'صيانة')
                    ->orWhereNull('category')
                    ->orWhereNull('work_order_id');
            })
            ->sum('amount');

        return ['maintenance' => $maintenance, 'expenses' => $expenses];
    }

    /**
     * @return array<string, int>
     */
    public function maintenanceByMonth(int $vehicleId, string $rangeStart, string $rangeEnd): array
    {
        $orders = WorkOrder::query()
            ->where('vehicle_id', $vehicleId)
            ->where(function ($q) use ($rangeStart, $rangeEnd) {
                $q->where(function ($closed) use ($rangeStart, $rangeEnd) {
                    $closed->whereNotNull('closed_on')
                        ->whereBetween('closed_on', [$rangeStart, $rangeEnd]);
                })->orWhere(function ($open) use ($rangeStart, $rangeEnd) {
                    $open->whereNull('closed_on')
                        ->whereBetween('opened_on', [$rangeStart, $rangeEnd]);
                });
            })
            ->get(['closed_on', 'opened_on', 'parts_cost', 'labor_cost']);

        $byYm = [];
        foreach ($orders as $order) {
            $on = $order->closed_on?->toDateString() ?: $order->opened_on?->toDateString();
            if (! $on) {
                continue;
            }
            $ym = substr($on, 0, 7);
            $byYm[$ym] = ($byYm[$ym] ?? 0)
                + (int) $order->parts_cost
                + (int) $order->labor_cost;
        }

        return $byYm;
    }

    /**
     * @return array<string, int>
     */
    public function expensesByMonth(int $vehicleId, string $rangeStart, string $rangeEnd): array
    {
        $rows = Expense::query()
            ->where('vehicle_id', $vehicleId)
            ->whereBetween('spent_on', [$rangeStart, $rangeEnd])
            ->get(['spent_on', 'amount', 'category', 'work_order_id']);

        $byYm = [];
        foreach ($rows as $row) {
            // مصروف صيانة مربوط بأمر شغل يُحسب ضمن الصيانة عبر تكلفة الأمر — نتجنب العدّ المزدوج.
            if ((string) $row->category === 'صيانة' && $row->work_order_id) {
                continue;
            }
            $ym = $row->spent_on?->format('Y-m');
            if (! $ym) {
                continue;
            }
            $byYm[$ym] = ($byYm[$ym] ?? 0) + (int) $row->amount;
        }

        return $byYm;
    }

    /**
     * @return array<string, list<array<string, mixed>>>
     */
    private function contractDetailsByMonth(int $vehicleId, CarbonImmutable $fromMonth, CarbonImmutable $today): array
    {
        $contracts = Contract::query()
            ->with('customer:id,full_name')
            ->where('vehicle_id', $vehicleId)
            ->whereIn('status', ['active', 'completed'])
            ->whereNotNull('starts_at')
            ->get();

        $byYm = [];
        foreach ($contracts as $contract) {
            $start = $contract->starts_at?->toDateTimeImmutable();
            if (! $start) {
                continue;
            }
            $endRaw = $contract->actual_ends_at ?? $contract->planned_ends_at;
            $end = $endRaw
                ? DateTimeImmutable::createFromInterface($endRaw)
                : $today->endOfDay()->toDateTimeImmutable();
            if ($contract->status === 'active' && $end > $today->endOfDay()->toDateTimeImmutable()) {
                $end = $today->endOfDay()->toDateTimeImmutable();
            }
            if ($end <= $start) {
                continue;
            }
            $periodRent = max(1, (int) ($contract->period_rent ?: $contract->approved_days ?: 1));
            foreach ($this->allocation->allocateRentByMonth($start, $end, $periodRent) as $slice) {
                $ym = sprintf('%04d-%02d', $slice['year'], $slice['month']);
                if ($ym < $fromMonth->format('Y-m') || $ym > $today->format('Y-m')) {
                    continue;
                }
                $byYm[$ym][] = [
                    'id' => (int) $contract->id,
                    'number' => $contract->number,
                    'status' => $contract->status,
                    'customer' => $contract->customer?->full_name,
                    'days_in_month' => (int) $slice['days'],
                    'rent_share' => (int) $slice['amount'],
                    'starts_at' => $contract->starts_at?->toDateString(),
                    'ends_at' => ($contract->actual_ends_at ?? $contract->planned_ends_at)?->toDateString(),
                ];
            }
        }

        return $byYm;
    }

    /**
     * @return array<string, list<array<string, mixed>>>
     */
    private function workOrderDetailsByMonth(int $vehicleId, string $rangeStart, string $rangeEnd): array
    {
        $orders = WorkOrder::query()
            ->where('vehicle_id', $vehicleId)
            ->where(function ($q) use ($rangeStart, $rangeEnd) {
                $q->where(function ($closed) use ($rangeStart, $rangeEnd) {
                    $closed->whereNotNull('closed_on')
                        ->whereBetween('closed_on', [$rangeStart, $rangeEnd]);
                })->orWhere(function ($open) use ($rangeStart, $rangeEnd) {
                    $open->whereNull('closed_on')
                        ->whereBetween('opened_on', [$rangeStart, $rangeEnd]);
                });
            })
            ->orderByDesc('id')
            ->get();

        $byYm = [];
        foreach ($orders as $order) {
            $on = $order->closed_on?->toDateString() ?: $order->opened_on?->toDateString();
            if (! $on) {
                continue;
            }
            $ym = substr($on, 0, 7);
            $cost = (int) $order->parts_cost + (int) $order->labor_cost;
            $byYm[$ym][] = [
                'id' => (int) $order->id,
                'status' => $order->status,
                'opened_on' => $order->opened_on?->toDateString(),
                'closed_on' => $order->closed_on?->toDateString(),
                'parts_cost' => (int) $order->parts_cost,
                'labor_cost' => (int) $order->labor_cost,
                'amount' => $cost,
                'workshop' => $order->workshop,
            ];
        }

        return $byYm;
    }

    /**
     * @return array<string, list<array<string, mixed>>>
     */
    private function expenseDetailsByMonth(int $vehicleId, string $rangeStart, string $rangeEnd): array
    {
        $rows = Expense::query()
            ->where('vehicle_id', $vehicleId)
            ->whereBetween('spent_on', [$rangeStart, $rangeEnd])
            ->orderByDesc('spent_on')
            ->get();

        $byYm = [];
        foreach ($rows as $row) {
            if ((string) $row->category === 'صيانة' && $row->work_order_id) {
                continue;
            }
            $ym = $row->spent_on?->format('Y-m');
            if (! $ym) {
                continue;
            }
            $byYm[$ym][] = [
                'id' => (int) $row->id,
                'title' => $row->title,
                'category' => $row->category,
                'amount' => (int) $row->amount,
                'spent_on' => $row->spent_on?->toDateString(),
                'payment_method' => $row->payment_method,
            ];
        }

        return $byYm;
    }
}
