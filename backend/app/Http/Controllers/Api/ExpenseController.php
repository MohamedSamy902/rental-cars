<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Expense;
use App\Models\PettyCashAccount;
use App\Services\Operations\ExpenseService;
use App\Services\Operations\PettyCashPeriodService;
use App\Services\Operations\PettyCashService;
use App\Support\PaginationInput;
use App\Support\PettyCashSpendGuard;
use App\Support\SmartSearch;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ExpenseController extends Controller
{
    public function __construct(
        private readonly ExpenseService $service,
        private readonly PettyCashService $pettyCash,
        private readonly PettyCashPeriodService $periods,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $q = Expense::query()->with(['vehicle', 'employee', 'workOrder', 'recorder.role', 'recorder.employee']);

        $actor = $request->user();
        $requestedEmployeeId = $request->integer('employee_id') ?: null;
        // غير السوبر أدمن: مصروفات/ملخص عهدته فقط — بلا تصفّح زملاء عبر الفلتر.
        if (! PettyCashSpendGuard::canBrowseEmployeeDirectory($actor)) {
            $own = (int) ($actor?->employee_id ?? 0);
            $employeeId = $own > 0 ? $own : -1;
        } else {
            $employeeId = $requestedEmployeeId;
        }
        if ($vehicleId = $request->integer('vehicle_id')) {
            $q->where('vehicle_id', $vehicleId);
        }
        if ($employeeId) {
            $q->where('employee_id', $employeeId);
        }
        if ($scope = $request->string('scope')->toString()) {
            if ($scope === 'general') {
                $q->whereNull('vehicle_id');
            } elseif ($scope === 'vehicle') {
                $q->whereNotNull('vehicle_id');
            }
        }
        if ($request->filled('from_petty_cash')) {
            $q->where('from_petty_cash', $request->boolean('from_petty_cash'));
        }
        if ($from = trim($request->string('from')->toString())) {
            $q->whereDate('spent_on', '>=', $from);
        }
        if ($to = trim($request->string('to')->toString())) {
            $q->whereDate('spent_on', '<=', $to);
        }
        if ($search = trim($request->string('search')->toString())) {
            $q->where(function ($sub) use ($search) {
                SmartSearch::constrain($sub, ['title', 'category', 'notes'], $search);
                $sub->orWhereHas('vehicle', function ($vq) use ($search) {
                    SmartSearch::constrain($vq, ['plate', 'brand', 'model', 'code'], $search);
                })->orWhereHas('employee', function ($eq) use ($search) {
                    SmartSearch::constrain($eq, ['name'], $search);
                })->orWhereHas('recorder', function ($rq) use ($search) {
                    SmartSearch::constrain($rq, ['name'], $search);
                });
            });
        }

        $summaryBase = clone $q;
        $totalCount = (int) (clone $summaryBase)->count();
        $listSpent = (int) (clone $summaryBase)->sum('amount');
        $custody = $this->custodySummaryForIndex($employeeId);

        $perPage = PaginationInput::perPage($request, 50, PaginationInput::MAX_PER_PAGE);
        $page = PaginationInput::page($request);
        $rows = $q->latest('spent_on')->latest('id')->paginate($perPage, ['*'], 'page', $page);
        $data = collect($rows->items())->map(function (Expense $e) {
            $arr = $e->toArray();
            $arr['recorded_by_name'] = $e->recorder?->displayName();
            $arr['employee_name'] = $e->employee?->name;
            $arr['scope'] = $e->vehicle_id ? 'vehicle' : 'general';
            $clearance = $this->periods->expenseClearanceInfo($e);
            $arr['period_locked'] = (bool) ($clearance['period_locked'] ?? false);
            $arr['clearance_status'] = $clearance['clearance_status'] ?? null;
            $arr['clearance_no'] = $clearance['clearance_no'] ?? null;
            $arr['clearance_on'] = $clearance['clearance_on'] ?? null;
            $arr['clearance_label'] = $clearance['clearance_label'] ?? null;

            return $arr;
        })->values();

        return response()->json([
            'data' => $data,
            'summary' => [
                // كروت العهدة (من حسابات DB) منفصلة عن إجمالي قائمة المصروفات المفلترة
                'total_topup' => $custody['total_topup'],
                'total_spent' => $custody['total_spent'],
                'balance' => $custody['balance'],
                'count' => $totalCount,
                'list_spent' => $listSpent,
                'employee_id' => $custody['employee_id'],
                'employee_name' => $custody['employee_name'],
                'is_aggregated' => $custody['is_aggregated'],
            ],
            'meta' => [
                'current_page' => $rows->currentPage(),
                'last_page' => $rows->lastPage(),
                'total' => $rows->total(),
            ],
        ]);
    }

    /**
     * @return array{total_topup:int,total_spent:int,balance:int,employee_id:?int,employee_name:?string,is_aggregated:bool}
     */
    private function custodySummaryForIndex(?int $employeeId): array
    {
        $accountsQuery = PettyCashAccount::query()->with('employee')->orderBy('id');
        if ($employeeId) {
            $accountsQuery->where('employee_id', $employeeId);
        }
        $accounts = $accountsQuery->get()->all();
        if ($accounts === []) {
            return [
                'total_topup' => 0,
                'total_spent' => 0,
                'balance' => 0,
                'employee_id' => $employeeId,
                'employee_name' => null,
                'is_aggregated' => $employeeId === null || $employeeId <= 0,
            ];
        }

        $byId = $this->pettyCash->summarizeAccountsFromDb($accounts);
        $totalTopup = 0;
        $totalSpent = 0;
        $balance = 0;
        foreach ($byId as $row) {
            $totalTopup += (int) $row['total_topup'];
            $totalSpent += (int) $row['total_spent'];
            $balance += (int) $row['balance'];
        }

        $employeeName = null;
        if ($employeeId && count($accounts) === 1) {
            $employeeName = $accounts[0]->employee?->name;
        }

        return [
            'total_topup' => $totalTopup,
            'total_spent' => $totalSpent,
            'balance' => $balance,
            'employee_id' => $employeeId,
            'employee_name' => $employeeName,
            'is_aggregated' => $employeeId === null || $employeeId <= 0,
        ];
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->validated($request);
        $canOverride = (bool) (
            $request->user()?->hasPermission('expenses.update_locked_period')
            || PettyCashSpendGuard::canBrowseEmployeeDirectory($request->user())
        );

        try {
            $row = $this->service->create($data, $request->user()?->id, $canOverride);
        } catch (DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['data' => $row, 'message' => 'تم تسجيل المصروف.'], 201);
    }

    public function update(Request $request, Expense $expense): JsonResponse
    {
        $data = $this->validated($request);
        $canOverride = (bool) (
            $request->user()?->hasPermission('expenses.update_locked_period')
            || PettyCashSpendGuard::canBrowseEmployeeDirectory($request->user())
        );

        try {
            $row = $this->service->update($expense, $data, $request->user()?->id, $canOverride);
        } catch (DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['data' => $row, 'message' => 'تم تحديث المصروف.']);
    }

    /**
     * @return array<string, mixed>
     */
    private function validated(Request $request): array
    {
        return $request->validate([
            'title' => ['required', 'string', 'max:200'],
            'scope' => ['nullable', 'in:general,vehicle'],
            'category' => ['nullable', 'string', 'max:100'],
            'amount' => ['required', 'integer', 'min:1'],
            'spent_on' => ['required', 'date'],
            'payment_method' => ['nullable', 'string', 'max:50'],
            'vehicle_id' => ['nullable', 'exists:vehicles,id'],
            'work_order_id' => ['nullable', 'exists:work_orders,id'],
            'employee_id' => ['nullable', 'exists:employees,id'],
            'from_petty_cash' => ['nullable', 'boolean'],
            'notes' => ['nullable', 'string'],
        ], [], [
            'title' => 'العنوان',
            'scope' => 'نطاق المصروف',
            'amount' => 'المبلغ',
            'spent_on' => 'تاريخ الصرف',
            'vehicle_id' => 'العربية',
            'work_order_id' => 'أمر الشغل',
            'employee_id' => 'موظف العهدة',
        ]);
    }
}
