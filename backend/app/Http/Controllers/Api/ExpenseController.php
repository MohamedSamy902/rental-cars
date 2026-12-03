<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Expense;
use App\Services\Operations\ExpenseService;
use App\Support\PaginationInput;
use App\Support\SmartSearch;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ExpenseController extends Controller
{
    public function __construct(private readonly ExpenseService $service) {}

    public function index(Request $request): JsonResponse
    {
        $q = Expense::query()->with(['vehicle', 'employee', 'workOrder', 'recorder.role', 'recorder.employee']);

        if ($vehicleId = $request->integer('vehicle_id')) {
            $q->where('vehicle_id', $vehicleId);
        }
        if ($employeeId = $request->integer('employee_id')) {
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

        // Compute summary totals from the exact same filtered DB query (not a single page in JS).
        $monthStart = now()->timezone(config('app.timezone', 'Africa/Cairo'))->startOfMonth()->toDateString();
        $monthEnd = now()->timezone(config('app.timezone', 'Africa/Cairo'))->endOfMonth()->toDateString();

        $summaryBase = clone $q;
        $totalAmount = (int) (clone $summaryBase)->sum('amount');
        $pettyAmount = (int) (clone $summaryBase)->where('from_petty_cash', true)->sum('amount');
        $monthQuery = (clone $summaryBase)->whereDate('spent_on', '>=', $monthStart)->whereDate('spent_on', '<=', $monthEnd);
        $monthTotal = (int) (clone $monthQuery)->sum('amount');
        $monthCount = (int) (clone $monthQuery)->count();
        $totalCount = (int) (clone $summaryBase)->count();
        $topCategoryRow = (clone $summaryBase)
            ->selectRaw('category, SUM(amount) as cat_total')
            ->groupBy('category')
            ->orderByDesc('cat_total')
            ->first();

        $perPage = PaginationInput::perPage($request, 50, PaginationInput::MAX_PER_PAGE);
        $page = PaginationInput::page($request);
        $rows = $q->latest('spent_on')->latest('id')->paginate($perPage, ['*'], 'page', $page);
        $data = collect($rows->items())->map(function (Expense $e) {
            $arr = $e->toArray();
            $arr['recorded_by_name'] = $e->recorder?->displayName();
            $arr['employee_name'] = $e->employee?->name;
            $arr['scope'] = $e->vehicle_id ? 'vehicle' : 'general';

            return $arr;
        })->values();

        return response()->json([
            'data' => $data,
            'summary' => [
                'total' => $totalAmount,
                'petty_total' => $pettyAmount,
                'non_petty_total' => $totalAmount - $pettyAmount,
                'count' => $totalCount,
                'month_total' => $monthTotal,
                'month_count' => $monthCount,
                'top_category' => $topCategoryRow?->category,
                'top_category_total' => (int) ($topCategoryRow?->cat_total ?? 0),
            ],
            'meta' => [
                'current_page' => $rows->currentPage(),
                'last_page' => $rows->lastPage(),
                'total' => $rows->total(),
            ],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->validated($request);

        try {
            $row = $this->service->create($data, $request->user()?->id);
        } catch (DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['data' => $row, 'message' => 'تم تسجيل المصروف.'], 201);
    }

    public function update(Request $request, Expense $expense): JsonResponse
    {
        $data = $this->validated($request);

        try {
            $row = $this->service->update($expense, $data, $request->user()?->id);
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
