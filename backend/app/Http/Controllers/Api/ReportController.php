<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Contract;
use App\Models\Customer;
use App\Models\JournalLine;
use App\Models\Payment;
use App\Models\Vehicle;
use App\Models\Violation;
use App\Models\WorkOrder;
use App\Services\Accounting\ProfitabilityService;
use App\Services\Accounting\ReportQueryService;
use App\Services\Contracts\ContractLedgerMath;
use App\Services\Fleet\OccupancyService;
use App\Services\Fleet\VehicleAvailabilityService;
use App\Services\Operations\EmployeeExpenseReportService;
use App\Support\PettyCashSpendGuard;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ReportController extends Controller
{
    public function __construct(
        private readonly OccupancyService $occupancy,
        private readonly ProfitabilityService $profitability,
        private readonly ReportQueryService $reports,
        private readonly VehicleAvailabilityService $availability,
        private readonly EmployeeExpenseReportService $employeeExpenses,
        private readonly ContractLedgerMath $ledgerMath,
    ) {}

    public function summary(): JsonResponse
    {
        $arDebit = (int) JournalLine::query()
            ->whereHas('account', fn ($q) => $q->where('code', '1200'))
            ->sum('debit');
        $arCredit = (int) JournalLine::query()
            ->whereHas('account', fn ($q) => $q->where('code', '1200'))
            ->sum('credit');

        // صافي الإيجار المعترف به (دائن − مدين: خصومات وعكوس) للشهور حتى الشهر الحالي فقط.
        $currentYm = now()->format('Y-m');
        $rentByMonth = JournalLine::query()
            ->whereHas('account', fn ($q) => $q->where('code', '4000'))
            ->with('entry:id,entry_date')
            ->get()
            ->groupBy(fn ($line) => optional($line->entry?->entry_date)->format('Y-m') ?: 'unknown')
            ->map(fn ($group, $ym) => ['ym' => $ym, 'total' => (int) $group->sum('credit') - (int) $group->sum('debit')])
            ->filter(fn (array $row, $ym) => $ym !== 'unknown' && $ym <= $currentYm)
            ->sortKeysDesc()
            ->take(6)
            ->values();

        $fleet = $this->fleetStatusCounts();

        $from = now()->startOfMonth();
        $to = now();

        return response()->json([
            'data' => [
                'receivables' => max(0, $arDebit - $arCredit),
                'payments_in' => (int) Payment::query()->cashMovement()->where('direction', 'in')->sum('amount'),
                'payments_out' => (int) Payment::query()->cashMovement()->where('direction', 'out')->sum('amount'),
                'active_contracts' => Contract::query()->where('status', 'active')->count(),
                'completed_contracts' => Contract::query()->where('status', 'completed')->count(),
                'customers' => Customer::query()->count(),
                'blacklisted_customers' => Customer::query()->whereIn('status', ['blacklist', 'blacklisted'])->count(),
                'open_violations' => Violation::query()->whereNotIn('status', ['confirmed', 'paid'])->count(),
                'fleet' => $fleet,
                'rent_by_month' => $rentByMonth,
                'occupancy_pct' => $this->occupancy->percent($from, $to),
                'expected_revenue_active' => (int) Contract::query()
                    ->where('status', 'active')
                    ->get()
                    ->sum(fn (Contract $c) => $this->ledgerMath->displayPeriodRent($c)),
            ],
        ]);
    }

    public function profitabilityCompare(Request $request): JsonResponse
    {
        $anchor = $request->filled('month')
            ? Carbon::createFromFormat('Y-m', $request->string('month')->toString())->startOfMonth()
            : now()->startOfMonth();

        return response()->json(['data' => $this->profitability->monthOverMonth($anchor)]);
    }

    /**
     * Unique-vehicle operational status buckets — same rules as the dashboard.
     *
     * @return array{total:int,available:int,reserved:int,rented:int,maintenance:int,out_of_service:int}
     */
    private function fleetStatusCounts(): array
    {
        $vehicles = Vehicle::query()->where('is_active', true)->get(['id', 'manual_status']);
        $activeIds = Contract::query()->where('status', 'active')->pluck('vehicle_id')->flip();
        $reservedIds = Contract::query()
            ->whereIn('status', ['pending', 'approved'])
            ->pluck('vehicle_id')
            ->flip();
        $blockingWo = WorkOrder::query()
            ->where('puts_in_maintenance', true)
            ->whereIn('status', ['open', 'in_progress'])
            ->pluck('vehicle_id')
            ->flip();

        $counts = [
            'total' => $vehicles->count(),
            'available' => 0,
            'reserved' => 0,
            'rented' => 0,
            'maintenance' => 0,
            'out_of_service' => 0,
        ];

        foreach ($vehicles as $v) {
            $status = $this->availability->statusOnDate([
                'manual_status' => $v->manual_status,
                'has_active_handover' => $activeIds->has($v->id),
                'has_approved_covering_date' => $reservedIds->has($v->id),
                'open_work_order_blocks' => $v->manual_status === 'maintenance' || $blockingWo->has($v->id),
            ]);
            if ($status === VehicleAvailabilityService::STATUS_SOLD) {
                // Sold vehicles are inactive in the active fleet query; ignore if present.
                continue;
            }
            if (isset($counts[$status])) {
                $counts[$status]++;
            }
        }

        return $counts;
    }

    public function trialBalance(Request $request): JsonResponse
    {
        [$from, $to] = $this->range($request);

        return response()->json(['data' => $this->reports->trialBalance($from, $to)]);
    }

    public function incomeStatement(Request $request): JsonResponse
    {
        [$from, $to] = $this->range($request);

        return response()->json(['data' => $this->reports->incomeStatement($from, $to)]);
    }

    public function paymentMethodBalances(Request $request): JsonResponse
    {
        [$from, $to] = $this->range($request);

        return response()->json(['data' => $this->reports->paymentMethodBalances($from, $to)]);
    }

    public function customerStatement(Customer $customer): JsonResponse
    {
        return response()->json(['data' => $this->reports->customerStatement($customer)]);
    }

    public function pettyCashBalances(): JsonResponse
    {
        return response()->json(['data' => $this->reports->pettyCashBalances()]);
    }

    public function employeeExpenses(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'employee_id' => ['nullable', 'integer', 'exists:employees,id'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
        ], [], [
            'employee_id' => 'الموظف',
            'from' => 'من تاريخ',
            'to' => 'إلى تاريخ',
        ]);

        $actor = $request->user();
        $employeeId = isset($validated['employee_id']) ? (int) $validated['employee_id'] : null;
        if (! PettyCashSpendGuard::canBrowseEmployeeDirectory($actor)) {
            $own = (int) ($actor?->employee_id ?? 0);
            $employeeId = $own > 0 ? $own : 0;
            if ($employeeId < 1) {
                return response()->json([
                    'data' => [
                        'employees' => [],
                        'totals' => [
                            'total_topup' => 0,
                            'total_spent' => 0,
                            'total_remaining' => 0,
                        ],
                        'selected' => null,
                    ],
                ]);
            }
        }

        return response()->json([
            'data' => $this->employeeExpenses->report(
                $employeeId,
                $validated['from'] ?? null,
                $validated['to'] ?? null,
                (bool) $actor?->hasPermission('contracts.view'),
            ),
        ]);
    }

    /**
     * @return array{0:?Carbon,1:?Carbon}
     */
    private function range(Request $request): array
    {
        $from = $request->filled('from') ? Carbon::parse($request->string('from')->toString())->startOfDay() : null;
        $to = $request->filled('to') ? Carbon::parse($request->string('to')->toString())->endOfDay() : null;

        return [$from, $to];
    }
}
