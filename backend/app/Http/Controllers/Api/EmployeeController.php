<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Models\EmployeeAssignment;
use App\Models\PayrollLine;
use App\Models\PettyCashAccount;
use App\Models\SalaryAdvance;
use App\Models\User;
use App\Services\Hr\EmployeeMergeService;
use App\Services\Operations\PettyCashLedgerService;
use App\Services\Operations\PettyCashPeriodService;
use App\Support\EmployeeName;
use App\Support\PaginationInput;
use App\Support\PettyCashSpendGuard;
use App\Support\SmartSearch;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class EmployeeController extends Controller
{
    public function __construct(
        private readonly EmployeeMergeService $mergeService,
        private readonly PettyCashLedgerService $ledger,
        private readonly PettyCashPeriodService $periods,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $q = Employee::query()->latest('id');

        if ($search = $request->string('search')->toString()) {
            SmartSearch::constrain($q, ['name', 'job_title'], $search);
        }

        if ($status = $request->string('status')->toString()) {
            $q->where('status', $status);
        }

        $perPage = PaginationInput::perPage($request, 100, PaginationInput::MAX_PER_PAGE);
        $page = PaginationInput::page($request);
        $rows = $q->paginate($perPage, ['*'], 'page', $page);
        $canSalary = $this->canSeeSalary($request);

        return response()->json([
            'data' => collect($rows->items())->map(function (Employee $employee) use ($canSalary) {
                $row = $employee->toArray();
                if (! $canSalary) {
                    unset($row['base_salary']);
                }

                return $row;
            })->values(),
            'meta' => [
                'current_page' => $rows->currentPage(),
                'last_page' => $rows->lastPage(),
                'total' => $rows->total(),
            ],
        ]);
    }

    public function show(Request $request, Employee $employee): JsonResponse
    {
        $user = User::query()
            ->with(['role:id,name,label', 'role.permissions:id,key,label,module', 'directPermissions:id,key,label,module'])
            ->where('employee_id', $employee->id)
            ->first();

        $advances = SalaryAdvance::query()
            ->where('employee_id', $employee->id)
            ->whereNull('payroll_line_id')
            ->latest('advanced_on')
            ->limit(50)
            ->get();

        $assignments = EmployeeAssignment::query()
            ->with(['assignedBy:id,name', 'acknowledgedBy:id,name'])
            ->where('employee_id', $employee->id)
            ->latest('id')
            ->limit(50)
            ->get();

        $petty = PettyCashAccount::query()
            ->where('employee_id', $employee->id)
            ->first();

        $payrollHistory = PayrollLine::query()
            ->with(['run:id,year,month,status', 'payouts'])
            ->where('employee_id', $employee->id)
            ->latest('id')
            ->limit(24)
            ->get()
            ->map(function (PayrollLine $line) use ($request) {
                if (! $this->canSeeSalary($request)) {
                    return [
                        'id' => $line->id,
                        'year' => $line->run?->year,
                        'month' => $line->run?->month,
                        'run_status' => $line->run?->status,
                    ];
                }

                return [
                    'id' => $line->id,
                    'base_salary' => $line->base_salary,
                    'allowances' => $line->allowances,
                    'deductions' => $line->deductions,
                    'advances' => $line->advances,
                    'net_amount' => $line->net_amount,
                    'paid_amount' => $line->paid_amount,
                    'carried_over' => $line->carried_over,
                    'year' => $line->run?->year,
                    'month' => $line->run?->month,
                    'run_status' => $line->run?->status,
                    'payouts' => $line->payouts,
                ];
            });

        if (! $this->canSeeSalary($request)) {
            $employee->makeHidden(['base_salary']);
            $advances = [];
        }
        if (! $this->canSeeCustody($request)) {
            $petty = null;
        }

        $custodyReview = null;
        if ($petty) {
            $dossier = $this->ledger->dossier(
                $petty,
                (bool) $request->user()?->hasPermission('contracts.view'),
            );
            $custodyReview = $this->periods->employeeCustodyReview($petty, $dossier);
        }

        return response()->json([
            'data' => [
                'employee' => $employee,
                'user' => $user ? [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                    'phone' => $user->phone,
                    'is_active' => $user->is_active,
                    'direct_permission_keys' => $user->directPermissions->pluck('key')->values()->all(),
                    'role' => $user->role ? [
                        'id' => $user->role->id,
                        'name' => $user->role->name,
                        'label' => $user->role->label,
                        'permissions' => $user->role->permissions
                            ?->map(fn ($p) => ['id' => $p->id, 'key' => $p->key, 'label' => $p->label, 'module' => $p->module])
                            ->values()
                            ->all() ?? [],
                    ] : null,
                ] : null,
                'advances' => $advances,
                'assignments' => $assignments,
                'petty_cash' => $petty,
                'custody_review' => $custodyReview,
                'payroll_history' => $payrollHistory,
            ],
        ]);
    }

    public function custodyReview(Request $request, Employee $employee): JsonResponse
    {
        if (! $this->canSeeCustody($request)) {
            return response()->json(['message' => 'ليس لديك صلاحية مراجعة العهدة.'], 403);
        }

        $petty = PettyCashAccount::query()->where('employee_id', $employee->id)->first();
        if (! $petty) {
            return response()->json(['message' => 'لا توجد عهدة نقدية لهذا الموظف.'], 404);
        }

        $claimed = $request->filled('claimed_spent') ? $request->integer('claimed_spent') : null;
        $dossier = $this->ledger->dossier(
            $petty,
            (bool) $request->user()?->hasPermission('contracts.view'),
        );

        return response()->json([
            'data' => $this->periods->employeeCustodyReview($petty, $dossier, $claimed),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:200'],
            'job_title' => ['nullable', 'string', 'max:120'],
            'hired_on' => ['nullable', 'date'],
            'base_salary' => ['required', 'integer', 'min:0'],
            'status' => ['sometimes', 'in:active,ended'],
        ], [], [
            'name' => 'الاسم',
            'job_title' => 'المسمى الوظيفي',
            'hired_on' => 'تاريخ التعيين',
            'base_salary' => 'الراتب الأساسي',
            'status' => 'الحالة',
        ]);

        $data['name'] = EmployeeName::normalize($data['name']);
        if ($data['name'] === '') {
            return response()->json([
                'message' => 'اسم الموظف مطلوب.',
                'errors' => ['name' => ['اسم الموظف مطلوب.']],
            ], 422);
        }

        if (($data['status'] ?? 'active') === 'active'
            && $this->mergeService->findActiveByName($data['name'])) {
            return response()->json([
                'message' => 'يوجد موظف نشط بنفس الاسم. افتح سجله أو ادمجه بدل إنشاء مكرر.',
                'errors' => ['name' => ['يوجد موظف نشط بنفس الاسم.']],
            ], 422);
        }

        $employee = Employee::query()->create([
            ...$data,
            'status' => $data['status'] ?? 'active',
        ]);

        return response()->json([
            'data' => $employee,
            'message' => 'تم تسجيل الموظف في الموارد البشرية.',
        ], 201);
    }

    /**
     * Super-admin only: merge duplicate HR employee into the kept one (login/custody).
     */
    public function merge(Request $request): JsonResponse
    {
        $actor = $request->user();
        if (! PettyCashSpendGuard::isSuperAdmin($actor)) {
            return response()->json(['message' => 'دمج الموظفين متاح لمدير النظام فقط.'], 403);
        }

        $data = $request->validate([
            'from_employee_id' => ['required', 'integer', 'different:to_employee_id', 'exists:employees,id'],
            'to_employee_id' => ['required', 'integer', 'exists:employees,id'],
        ], [], [
            'from_employee_id' => 'الموظف المكرر',
            'to_employee_id' => 'الموظف الأساسي',
        ]);

        $from = Employee::query()->findOrFail((int) $data['from_employee_id']);
        $to = Employee::query()->findOrFail((int) $data['to_employee_id']);

        try {
            $result = $this->mergeService->mergeInto($from, $to, $actor);
        } catch (DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json([
            'data' => $result,
            'message' => 'تم دمج الموظف المكرر في السجل الأساسي مع نقل العهدة والحركات.',
        ]);
    }

    public function update(Request $request, Employee $employee): JsonResponse
    {
        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:200'],
            'job_title' => ['nullable', 'string', 'max:120'],
            'hired_on' => ['nullable', 'date'],
            'base_salary' => ['sometimes', 'integer', 'min:0'],
            'status' => ['sometimes', 'in:active,ended'],
        ], [], [
            'name' => 'الاسم',
            'job_title' => 'المسمى الوظيفي',
            'hired_on' => 'تاريخ التعيين',
            'base_salary' => 'الراتب الأساسي',
            'status' => 'الحالة',
        ]);

        $employee->update($data);

        return response()->json([
            'data' => $employee->fresh(),
            'message' => 'تم تحديث بيانات الموظف.',
        ]);
    }

    private function canSeeSalary(Request $request): bool
    {
        $user = $request->user();

        return (bool) ($user?->hasPermission('sensitive.view_salaries') || $user?->hasPermission('hr.salaries'));
    }

    private function canSeeCustody(Request $request): bool
    {
        $user = $request->user();

        return (bool) (
            $user?->hasPermission('petty_cash.view')
            || $user?->hasPermission('petty_cash.manage')
            || $user?->hasPermission('hr.custody')
            || $user?->hasPermission('expenses.view')
            || $user?->hasPermission('reports.view')
            || PettyCashSpendGuard::canBrowseEmployeeDirectory($user)
            || $this->canSeeSalary($request)
        );
    }
}
