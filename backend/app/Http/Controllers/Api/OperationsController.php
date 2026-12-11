<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Contract;
use App\Models\Customer;
use App\Models\Employee;
use App\Models\PettyCashAccount;
use App\Models\PrintSnapshot;
use App\Models\TenantSetting;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\VehicleDocumentHistory;
use App\Models\WorkOrder;
use App\Services\Contracts\ContractPricingService;
use App\Services\Fleet\VehicleAvailabilityService;
use App\Services\Fleet\VehicleQrVisitorService;
use App\Services\Fleet\VehicleService;
use App\Services\Operations\AuditNarrator;
use App\Services\Operations\PettyCashLedgerService;
use App\Services\Operations\PettyCashService;
use App\Support\PaginationInput;
use App\Support\PettyCashSpendGuard;
use App\Support\PublicAppUrl;
use App\Support\VehiclePrimaryPhoto;
use Carbon\Carbon;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class OperationsController extends Controller
{
    public function __construct(
        private readonly VehicleAvailabilityService $availability,
        private readonly PettyCashLedgerService $pettyCashLedger,
        private readonly PettyCashService $pettyCash,
        private readonly VehicleQrVisitorService $qrVisitor,
    ) {}

    public function showroom(Request $request): JsonResponse
    {
        $settings = TenantSetting::query()->first();
        $flags = $settings?->feature_flags ?? [];
        abort_unless(($flags['showroom'] ?? true) === true, 403, 'وضع المعرض غير مفعّل.');

        $periodFrom = $this->parseShowroomPeriodBound($request->input('from'), false);
        $periodTo = $this->parseShowroomPeriodBound($request->input('to'), true);
        $hasPeriod = $periodFrom !== null || $periodTo !== null;

        $ops = is_array($settings?->operational) ? $settings->operational : [];
        $halfMonthlyFactor = is_numeric($ops['showroom_half_monthly_factor'] ?? null)
            ? (float) $ops['showroom_half_monthly_factor']
            : (is_numeric($ops['showroom_weekly_factor'] ?? null)
                ? (float) $ops['showroom_weekly_factor'] // توافق إعداد قديم
                : ContractPricingService::DEFAULT_HALF_MONTHLY_FACTOR);
        $monthlyFactor = is_numeric($ops['showroom_monthly_factor'] ?? null)
            ? (float) $ops['showroom_monthly_factor']
            : ContractPricingService::DEFAULT_MONTHLY_FACTOR;
        $phone = is_string($ops['print_phone'] ?? null) && trim((string) $ops['print_phone']) !== ''
            ? trim((string) $ops['print_phone'])
            : (string) config('rpm.center_public_phone', '01125253888');

        $fleetQuery = Vehicle::query()->where('is_active', true)->orderBy('brand')->orderBy('model');
        if ($hasPeriod) {
            // من/إلى: استبعاد أي حجز معلّق/معتمد أو تأجير نشط يتقاطع مع المدة.
            $fleetQuery->where(function ($qq) {
                $qq->whereNull('manual_status')->orWhereNotIn('manual_status', ['maintenance', 'out_of_service', 'sold']);
            })->whereDoesntHave('contracts', function ($c) use ($periodFrom, $periodTo) {
                $c->whereIn('status', ['pending', 'approved', 'active']);
                if ($periodTo !== null) {
                    $c->where('starts_at', '<', $periodTo);
                }
                if ($periodFrom !== null) {
                    $c->where(function ($qq) use ($periodFrom) {
                        $qq->where(function ($inner) use ($periodFrom) {
                            $inner->whereNull('actual_ends_at')->where('planned_ends_at', '>', $periodFrom);
                        })->orWhere('actual_ends_at', '>', $periodFrom);
                    });
                }
            });
        }
        $fleet = $fleetQuery->get();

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
        $returningByVehicle = Contract::query()
            ->whereIn('status', ['active', 'approved'])
            ->whereIn('vehicle_id', $fleet->pluck('id')->all() ?: [0])
            ->orderBy('planned_ends_at')
            ->get(['vehicle_id', 'planned_ends_at'])
            ->groupBy('vehicle_id')
            ->map(fn ($group) => $group->first()->planned_ends_at);

        $photoUrls = VehiclePrimaryPhoto::urlsByVehicleIds($fleet->pluck('id')->all());

        $rows = $fleet->map(function (Vehicle $v) use (
            $activeIds,
            $reservedIds,
            $halfMonthlyFactor,
            $monthlyFactor,
            $blockingWo,
            $returningByVehicle,
            $photoUrls,
            $hasPeriod,
        ) {
            if ($hasPeriod) {
                // بعد فلتر المدة: كل الصفوف متاحة للفترة المطلوبة.
                $status = 'available';
            } else {
                $status = $this->availability->statusOnDate([
                    'manual_status' => $v->manual_status,
                    'has_active_handover' => $activeIds->has($v->id),
                    'has_approved_covering_date' => $reservedIds->has($v->id),
                    'open_work_order_blocks' => $v->manual_status === 'maintenance' || $blockingWo->has($v->id),
                ]);
            }

            $returning = $status !== 'available' ? $returningByVehicle->get($v->id) : null;

            $daily = (int) $v->daily_rate;
            $half = $v->half_monthly_rate !== null
                ? (int) $v->half_monthly_rate
                : (int) round($daily * $halfMonthlyFactor);
            $monthly = $v->monthly_rate !== null
                ? (int) $v->monthly_rate
                : (int) round($daily * $monthlyFactor);

            return [
                'id' => $v->id,
                'brand' => $v->brand,
                'model' => $v->model,
                'year' => $v->year,
                'category' => $v->category,
                'fuel_type' => $v->fuel_type,
                'transmission' => $v->transmission,
                'color' => $v->color,
                'seats' => $v->seats,
                'plate' => $v->plate,
                'daily_rate' => $daily,
                'half_monthly_rate' => $half,
                'monthly_rate' => $monthly,
                'default_deposit' => (int) $v->default_deposit,
                'status' => $status,
                'available' => $status === 'available',
                'returning_on' => $returning?->toDateString(),
                'primary_photo_url' => $photoUrls[(int) $v->id] ?? null,
            ];
        })->values();

        $minRentalDays = is_numeric($ops['default_min_days'] ?? null)
            ? max(1, (int) $ops['default_min_days'])
            : (is_numeric($ops['showroom_min_rental_days'] ?? null)
                ? max(1, (int) $ops['showroom_min_rental_days'])
                : 5);

        return response()->json([
            'data' => [
                'center_name' => $settings?->center_name,
                'center_phone' => $phone,
                'min_rental_days' => $minRentalDays,
                'period' => [
                    'from' => $periodFrom?->toDateString(),
                    'to' => $periodTo?->toDateString(),
                ],
                'vehicles' => $rows,
            ],
        ]);
    }

    private function parseShowroomPeriodBound(mixed $raw, bool $endOfDay): ?Carbon
    {
        if ($raw === null || $raw === '') {
            return null;
        }
        try {
            $c = Carbon::parse((string) $raw);
        } catch (\Throwable) {
            return null;
        }

        return $endOfDay ? $c->endOfDay() : $c->startOfDay();
    }

    public function departmentNotice(Request $request): JsonResponse
    {
        $settings = TenantSetting::query()->first();
        $flags = $settings?->feature_flags ?? [];
        abort_unless(($flags['department_notice'] ?? true) === true, 403, 'إخطار القسم غير مفعّل.');

        $filter = $request->string('filter', 'all')->toString();
        $ops = is_array($settings?->operational) ? $settings->operational : [];
        $phone = is_string($ops['print_phone'] ?? null) && trim((string) $ops['print_phone']) !== ''
            ? trim((string) $ops['print_phone'])
            : (string) config('rpm.center_public_phone', '01125253888');
        $phone2 = is_string($ops['print_phone_alt'] ?? null) && trim((string) $ops['print_phone_alt']) !== ''
            ? trim((string) $ops['print_phone_alt'])
            : '01150666901';
        $signerRaw = is_string($ops['print_signer_name'] ?? null) ? trim((string) $ops['print_signer_name']) : '';
        $legacyWrongSigners = [
            'محمد السيد عبد القادر',
            'أ/ محمد السيد عبد القادر',
            'أ/ محمد عبدالقادر',
            'أ/ محمد عبد القادر',
            'محمد عبدالقادر',
        ];
        $signer = ($signerRaw === '' || in_array($signerRaw, $legacyWrongSigners, true))
            ? 'محمد عبد القادر محمد'
            : $signerRaw;
        $tagline = is_string($ops['company_tagline'] ?? null) && trim((string) $ops['company_tagline']) !== ''
            ? trim((string) $ops['company_tagline'])
            : 'لتأجير وإيجار أحدث أنواع السيارات';

        $q = Contract::query()
            ->with([
                'customer:id,full_name,phone,national_id,address',
                'vehicle:id,brand,model,plate,year',
            ])
            ->whereIn('status', ['pending', 'approved', 'active', 'completed'])
            ->orderByDesc('starts_at');

        if ($filter === 'one') {
            $id = (int) $request->input('customer_id');
            $q->where('customer_id', $id);
        } elseif ($filter === 'today') {
            $q->whereDate('starts_at', now()->toDateString());
        } elseif ($filter === 'week') {
            $q->whereBetween('starts_at', [now()->startOfWeek(), now()->endOfWeek()]);
        } elseif ($filter === 'range') {
            $from = $request->date('from');
            $to = $request->date('to');
            if ($from && $to) {
                $q->whereBetween('starts_at', [$from, $to]);
            }
        }

        $statements = $q->limit(200)->get()->map(function (Contract $c) {
            $starts = $c->starts_at;
            $ends = $c->actual_ends_at ?? $c->planned_ends_at;
            $days = $c->approved_days ? (int) $c->approved_days : null;
            if ($days === null && $starts && $ends && $ends->gt($starts)) {
                $days = max(1, (int) ceil($starts->diffInSeconds($ends) / 86400));
            }

            $vehicleLabel = trim(implode(' ', array_filter([
                $c->vehicle?->brand,
                $c->vehicle?->model,
                $c->vehicle?->year ? (string) $c->vehicle->year : null,
            ])));

            return [
                'contract_id' => $c->id,
                'contract_number' => $c->number,
                'renter_name' => $c->customer?->full_name,
                'national_id' => $c->customer?->national_id,
                'vehicle_type' => $vehicleLabel !== '' ? $vehicleLabel : null,
                'plate' => $c->vehicle?->plate,
                'rental_duration_days' => $days,
                'starts_on' => $starts?->toDateString(),
                'ends_on' => $ends?->toDateString(),
                'address' => $c->customer?->address,
                'notes' => $c->notes,
                'status' => $c->status,
            ];
        })->values();

        return response()->json([
            'data' => [
                'center_name' => $settings?->center_name ?: 'شركة آر بي إم للنقل والسياحة',
                'signer_name' => $signer,
                'tagline' => $tagline,
                'logo_path' => $settings?->logo_path,
                'phones' => array_values(array_filter([$phone, $phone2])),
                'generated_at' => now()->toIso8601String(),
                'filter' => $filter,
                'statements' => $statements,
                // توافق خلفي للواجهات القديمة
                'customers' => [],
            ],
        ]);
    }

    public function updateOperational(Request $request): JsonResponse
    {
        $data = $request->validate([
            'center_name' => ['sometimes', 'string', 'max:200'],
            'print_footer' => ['nullable', 'string', 'max:2000'],
            'logo_path' => ['nullable', 'string', 'max:500'],
            'print_phone' => ['nullable', 'string', 'max:50'],
            'print_address' => ['nullable', 'string', 'max:500'],
            'print_commercial_register' => ['nullable', 'string', 'max:120'],
            'print_tax_info' => ['nullable', 'string', 'max:200'],
            'print_signer_name' => ['nullable', 'string', 'max:200'],
            'company_tagline' => ['nullable', 'string', 'max:200'],
            'contract_terms' => ['nullable', 'string', 'max:20000'],
            'operational' => ['nullable', 'array'],
        ]);

        $settings = TenantSetting::query()->firstOrCreate([]);

        $ops = is_array($settings->operational) ? $settings->operational : [];
        if (array_key_exists('operational', $data) && is_array($data['operational'])) {
            $ops = array_merge($ops, $data['operational']);
        }
        foreach ([
            'print_phone',
            'print_address',
            'print_commercial_register',
            'print_tax_info',
            'print_signer_name',
            'company_tagline',
            'contract_terms',
        ] as $key) {
            if (array_key_exists($key, $data)) {
                $ops[$key] = $data[$key];
                unset($data[$key]);
            }
        }
        unset($ops['default_contract_vehicle_value']);
        $data['operational'] = $ops;

        $settings->fill($data)->save();

        return response()->json(['data' => $settings->fresh(), 'message' => 'تم حفظ إعدادات التشغيل.']);
    }

    public function updateIntegrator(Request $request): JsonResponse
    {
        $data = $request->validate([
            'center_name' => ['sometimes', 'string', 'max:200'],
            'print_footer' => ['nullable', 'string', 'max:300'],
            'multi_branch' => ['sometimes', 'boolean'],
            'inventory_mode' => ['sometimes', 'in:unified,per_branch'],
            'colors' => ['nullable', 'array'],
            'feature_flags' => ['nullable', 'array'],
            'logo_path' => ['nullable', 'string', 'max:500'],
        ]);

        $settings = TenantSetting::query()->firstOrCreate([]);
        $settings->fill($data)->save();

        return response()->json(['data' => $settings->fresh(), 'message' => 'تم حفظ إعدادات المُدمج.']);
    }

    /** @deprecated استخدم updateOperational أو updateIntegrator */
    public function updateTenant(Request $request): JsonResponse
    {
        if ($request->user()?->role?->name === 'super_admin' && (
            $request->exists('feature_flags') || $request->exists('colors') || $request->exists('multi_branch')
        )) {
            return $this->updateIntegrator($request);
        }

        return $this->updateOperational($request);
    }

    public function estimatedOdometer(Request $request, Vehicle $vehicle): JsonResponse
    {
        $active = $vehicle->contracts()->where('status', 'active')->latest('id')->first();
        $canContracts = (bool) $request->user()?->hasPermission('contracts.view');
        if (! $canContracts || ! $active || ! $active->odometer_out || ! $active->starts_at) {
            return response()->json([
                'data' => [
                    'vehicle_id' => $vehicle->id,
                    'estimated' => (int) $vehicle->odometer,
                    'basis' => 'recorded',
                    'note' => $canContracts
                        ? 'لا عقد نشط — يُعرض العداد المسجّل.'
                        : 'العداد المسجّل.',
                ],
            ]);
        }

        $days = max(1, $active->starts_at->diffInDays(now()) + 1);
        $dailyKm = (int) ($active->frozen_daily_km_allowance ?: 200);
        $estimated = (int) $active->odometer_out + ($days * $dailyKm);

        return response()->json([
            'data' => [
                'vehicle_id' => $vehicle->id,
                'contract_id' => $active->id,
                'odometer_out' => (int) $active->odometer_out,
                'days_elapsed' => $days,
                'daily_km_allowance' => $dailyKm,
                'estimated' => $estimated,
                'basis' => 'active_contract_projection',
                'note' => 'تقدير أثناء التأجير للتنبيه فقط — المرجع الفعلي عند الاستلام.',
            ],
        ]);
    }

    public function auditLogs(Request $request, AuditNarrator $narrator): JsonResponse
    {
        if ($request->exists('per_page') || $request->exists('page')) {
            PaginationInput::perPage($request, 50, PaginationInput::MAX_PER_PAGE);
            PaginationInput::page($request);
        }

        $validated = $request->validate([
            'limit' => ['nullable', 'integer', 'min:1', 'max:200'],
            'user_id' => ['nullable', 'integer', 'exists:users,id'],
            'action' => ['nullable', 'string', 'max:80'],
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date', 'after_or_equal:date_from'],
        ]);

        $limit = (int) ($validated['limit'] ?? 50);

        $query = AuditLog::query()->with([
            'user:id,name,role_id,employee_id',
            'user.role:id,name,label',
            'user.employee:id,job_title',
        ]);

        if (! empty($validated['user_id'])) {
            $query->where('user_id', (int) $validated['user_id']);
        }
        if (! empty($validated['action'])) {
            $query->where('action', $validated['action']);
        }
        if (! empty($validated['date_from'])) {
            $query->whereDate('created_at', '>=', $validated['date_from']);
        }
        if (! empty($validated['date_to'])) {
            $query->whereDate('created_at', '<=', $validated['date_to']);
        }

        $rows = $query->latest('id')->limit($limit)->get();

        $data = $rows->map(function (AuditLog $log) use ($narrator) {
            $user = $log->user;
            $userName = $user?->displayName();
            $roleTitle = $user ? $narrator->resolveRoleTitle($user) : null;

            return [
                'id' => $log->id,
                'action' => $log->action,
                'summary' => $narrator->summarizeForUser($log, $user),
                'record_type' => $log->record_type,
                'record_id' => $log->record_id,
                'user_id' => $log->user_id,
                'user_name' => $userName,
                'user_role_title' => $roleTitle,
                'user_phrase' => $narrator->actorPhrase($userName, $roleTitle),
                'before' => $log->before,
                'after' => $log->after,
                'created_at' => $log->created_at?->toIso8601String(),
            ];
        })->values();

        $labels = $narrator->actionLabels();
        $seenActions = AuditLog::query()
            ->select('action')
            ->distinct()
            ->orderBy('action')
            ->pluck('action');

        $actions = $seenActions
            ->map(fn (string $key) => [
                'value' => $key,
                'label' => $labels[$key] ?? $key,
            ])
            ->values()
            ->all();

        // Prefer known catalog order, then any unseen keys that appeared in the DB.
        $catalog = collect($labels)
            ->map(fn (string $label, string $value) => ['value' => $value, 'label' => $label])
            ->values();
        $extra = collect($actions)->reject(
            fn (array $row) => $catalog->contains(fn (array $c) => $c['value'] === $row['value'])
        );
        $actionOptions = $catalog->concat($extra)->values()->all();

        $users = User::query()
            ->with(['role:id,name,label', 'employee:id,job_title'])
            ->where(function ($q) {
                $q->where('is_active', true)
                    ->orWhereIn('id', AuditLog::query()->whereNotNull('user_id')->distinct()->select('user_id'));
            })
            ->orderBy('name')
            ->get(['id', 'name', 'role_id', 'employee_id'])
            ->map(function (User $u) use ($narrator) {
                $title = $narrator->resolveRoleTitle($u);
                $person = $u->displayName();

                return [
                    'id' => $u->id,
                    'name' => $person,
                    'role_title' => $title,
                    'label' => $title && $title !== $person ? "{$person} — {$title}" : $person,
                ];
            })
            ->values()
            ->all();

        return response()->json([
            'data' => $data,
            'meta' => [
                'users' => $users,
                'actions' => $actionOptions,
                'filters' => [
                    'user_id' => $validated['user_id'] ?? null,
                    'action' => $validated['action'] ?? null,
                    'date_from' => $validated['date_from'] ?? null,
                    'date_to' => $validated['date_to'] ?? null,
                    'limit' => $limit,
                ],
            ],
        ]);
    }

    public function pettyCashIndex(Request $request): JsonResponse
    {
        $user = $request->user();
        // قائمة عهد كل الموظفين = سوبر أدمن فقط؛ غير كده عهدة حسابه فقط.
        $canViewAll = PettyCashSpendGuard::canBrowseEmployeeDirectory($user);

        $q = PettyCashAccount::query()->with('employee')->orderByDesc('id');
        if (! $canViewAll) {
            $ownEmpId = (int) ($user?->employee_id ?? 0);
            $q->where('employee_id', $ownEmpId > 0 ? $ownEmpId : 0);
        }

        $perPage = PaginationInput::perPage($request, 50, PaginationInput::MAX_PER_PAGE);
        $page = PaginationInput::page($request);
        $rows = $q->paginate($perPage, ['*'], 'page', $page);
        $items = $rows->items();
        $summaries = $this->pettyCash->summarizeAccountsFromDb($items);

        $data = collect($items)->map(function (PettyCashAccount $a) use ($summaries) {
            $arr = $a->toArray();
            $sum = $summaries[(int) $a->id] ?? null;
            if ($sum) {
                $arr['balance'] = $sum['balance'];
                $arr['total_topup'] = $sum['total_topup'];
                $arr['total_spent'] = $sum['total_spent'];
                $arr['total_returned'] = $sum['total_returned'];
                $arr['last_cleared_on'] = $sum['last_cleared_on'] ?? null;
            }

            return $arr;
        })->values();

        return response()->json([
            'data' => $data,
            'meta' => [
                'current_page' => $rows->currentPage(),
                'last_page' => $rows->lastPage(),
                'total' => $rows->total(),
            ],
        ]);
    }

    public function pettyCashShow(Request $request, PettyCashAccount $account): JsonResponse
    {
        $user = $request->user();
        $canViewAll = PettyCashSpendGuard::canBrowseEmployeeDirectory($user);
        if (! $canViewAll) {
            $ownEmpId = (int) ($user?->employee_id ?? 0);
            abort_unless($ownEmpId > 0 && $ownEmpId === (int) $account->employee_id, 403, 'يمكنك عرض عهدتك فقط.');
        }

        $from = trim($request->string('from')->toString()) ?: null;
        $to = trim($request->string('to')->toString()) ?: null;

        return response()->json([
            'data' => $this->pettyCashLedger->dossier(
                $account,
                (bool) $user?->hasPermission('contracts.view'),
                $from,
                $to,
            ),
        ]);
    }

    public function pettyCashStore(Request $request): JsonResponse
    {
        $data = $request->validate([
            'employee_id' => ['required', 'exists:employees,id'],
            'limit_amount' => ['nullable', 'integer', 'min:0'],
            'balance' => ['nullable', 'integer', 'min:0'],
            'topup_amount' => ['nullable', 'integer', 'min:0'],
            'moved_on' => ['nullable', 'date'],
            'notes' => ['nullable', 'string', 'max:500'],
        ], [], [
            'employee_id' => 'الموظف',
            'limit_amount' => 'حد العهدة',
            'balance' => 'المبلغ',
            'topup_amount' => 'مبلغ التغذية',
            'moved_on' => 'تاريخ الحركة',
        ]);

        $topup = (int) ($data['topup_amount'] ?? $data['balance'] ?? 0);
        $limit = array_key_exists('limit_amount', $data) ? (int) ($data['limit_amount'] ?? 0) : null;

        try {
            $actor = $request->user();
            if (! $actor) {
                throw new DomainException('تعذّر التحقق من صلاحية فتح العهدة.');
            }
            // غير السوبر أدمن: فتح/تغذية عهدته فقط (قائمة الموظفين للسوبر أدمن).
            $employeeId = PettyCashSpendGuard::resolveEmployeeId($actor, (int) $data['employee_id']);
            $row = $this->pettyCash->openOrTopup(
                $employeeId,
                $topup,
                $limit,
                $actor->id,
                $data['moved_on'] ?? null,
                $data['notes'] ?? null,
                'manual_topup',
            );
        } catch (DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['data' => $row, 'message' => 'تم حفظ العهدة.'], 201);
    }

    public function pettyCashSelfTopup(Request $request): JsonResponse
    {
        $data = $request->validate([
            'amount' => ['required', 'integer', 'min:1'],
            'moved_on' => ['nullable', 'date'],
            'notes' => ['nullable', 'string', 'max:500'],
        ], [], [
            'amount' => 'المبلغ',
            'moved_on' => 'تاريخ الاستلام',
            'notes' => 'ملاحظات',
        ]);

        try {
            $result = $this->pettyCash->selfTopup(
                $request->user(),
                (int) $data['amount'],
                $data['moved_on'] ?? null,
                $data['notes'] ?? null,
            );
        } catch (DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json([
            'data' => $result,
            'message' => 'تمت إضافة المبلغ إلى عهدتك بنجاح.',
        ], 201);
    }

    public function pettyCashMove(Request $request, PettyCashAccount $account): JsonResponse
    {
        $data = $request->validate([
            'type' => ['required', 'in:topup,spend,adjust,return'],
            'amount' => ['required', 'integer', 'min:1'],
            'moved_on' => ['nullable', 'date'],
            'notes' => ['nullable', 'string', 'max:500'],
        ], [], ['type' => 'نوع الحركة', 'amount' => 'المبلغ', 'moved_on' => 'تاريخ الحركة']);

        try {
            $result = $this->pettyCash->move(
                $account,
                (string) $data['type'],
                (int) $data['amount'],
                $request->user()?->id,
                $data['moved_on'] ?? null,
                $data['notes'] ?? null,
            );
        } catch (DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['data' => $result, 'message' => 'تم تسجيل حركة العهدة.']);
    }

    public function pettyCashClearance(Request $request, PettyCashAccount $account): JsonResponse
    {
        $data = $request->validate([
            'moved_on' => ['nullable', 'date'],
            'notes' => ['nullable', 'string', 'max:500'],
            'balance_after' => ['nullable', 'integer', 'min:0'],
        ], [], [
            'moved_on' => 'تاريخ التصفية',
            'notes' => 'ملاحظات',
            'balance_after' => 'الرصيد بعد التصفية',
        ]);

        try {
            $result = $this->pettyCash->clearAccount(
                $account,
                $request->user()?->id,
                $data['moved_on'] ?? null,
                $data['notes'] ?? null,
                array_key_exists('balance_after', $data) ? (int) $data['balance_after'] : null,
            );
        } catch (DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        $returned = (int) ($result['settled_amount'] ?? 0);
        $carried = (int) ($result['carried_amount'] ?? 0);
        $topup = (int) ($result['topup_amount'] ?? 0);
        $after = (int) ($result['balance_after'] ?? 0);

        if ($topup > 0) {
            $message = 'تم تصفية العهدة — الرصيد بعده '.$after.' (متبقي '.$carried.' + تغذية '.$topup.').';
        } elseif ($returned > 0 && $carried > 0) {
            $message = 'تم تصفية العهدة — استلام '.$returned.' وإبقاء '.$carried.' معه.';
        } elseif ($returned > 0) {
            $message = 'تم تصفية العهدة واستلام '.$returned.' — العدّ يبدأ من الصفر.';
        } elseif ($carried > 0) {
            $message = 'تم تصفية العهدة مع إبقاء المتبقي '.$carried.' معه — تبدأ فترة عدّ جديدة.';
        } else {
            $message = 'تم تصفية العهدة — العدّ يبدأ من الصفر.';
        }

        return response()->json([
            'data' => $result,
            'message' => $message,
        ]);
    }

    public function storeVehicleDocument(Request $request, Vehicle $vehicle): JsonResponse
    {
        $data = $request->validate([
            'type' => ['required', 'string', 'max:100'],
            'document_number' => ['nullable', 'string', 'max:80'],
            'file_path' => ['nullable', 'string', 'max:500'],
            'file_path_back' => ['nullable', 'string', 'max:500'],
            'issued_on' => ['nullable', 'date'],
            'expires_on' => ['nullable', 'date', 'after_or_equal:issued_on'],
            'notes' => ['nullable', 'string'],
        ], [
            'expires_on.after_or_equal' => 'تاريخ الانتهاء لا يمكن أن يسبق تاريخ الإصدار.',
        ], [
            'type' => 'نوع المستند',
            'document_number' => 'رقم المستند',
            'file_path' => 'وجه المستند',
            'file_path_back' => 'ظهر المستند',
            'issued_on' => 'تاريخ الإصدار',
            'expires_on' => 'تاريخ الانتهاء',
        ]);

        $doc = $vehicle->documents()->create([
            'type' => $data['type'],
            'document_number' => $data['document_number'] ?? null,
            'file_path' => $data['file_path'] ?? 'manual/'.$data['type'],
            'file_path_back' => $data['file_path_back'] ?? null,
            'issued_on' => $data['issued_on'] ?? null,
            'expires_on' => $data['expires_on'] ?? null,
            'notes' => $data['notes'] ?? null,
        ]);

        return response()->json(['data' => $doc, 'message' => 'تم تسجيل المستند.'], 201);
    }

    public function storeVehicleAccessory(Request $request, Vehicle $vehicle): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'default_qty' => ['nullable', 'integer', 'min:1', 'max:999'],
            'required_each_rental' => ['nullable', 'boolean'],
            'is_active' => ['nullable', 'boolean'],
            'notes' => ['nullable', 'string', 'max:500'],
            'sort_order' => ['nullable', 'integer', 'min:0', 'max:9999'],
        ], [], ['name' => 'اسم المستلزم', 'default_qty' => 'الكمية']);

        $row = $vehicle->accessories()->create([
            'name' => $data['name'],
            'default_qty' => $data['default_qty'] ?? 1,
            'required_each_rental' => $data['required_each_rental'] ?? true,
            'is_active' => $data['is_active'] ?? true,
            'notes' => $data['notes'] ?? null,
            'sort_order' => $data['sort_order'] ?? 0,
        ]);

        return response()->json(['data' => $row, 'message' => 'تم إضافة المستلزم.'], 201);
    }

    public function updateVehicleAccessory(Request $request, Vehicle $vehicle, int $accessory): JsonResponse
    {
        $row = $vehicle->accessories()->whereKey($accessory)->firstOrFail();
        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:120'],
            'default_qty' => ['nullable', 'integer', 'min:1', 'max:999'],
            'required_each_rental' => ['nullable', 'boolean'],
            'is_active' => ['nullable', 'boolean'],
            'notes' => ['nullable', 'string', 'max:500'],
            'sort_order' => ['nullable', 'integer', 'min:0', 'max:9999'],
        ], [], ['name' => 'اسم المستلزم', 'default_qty' => 'الكمية']);

        $row->update($data);

        return response()->json(['data' => $row->fresh(), 'message' => 'تم تحديث المستلزم.']);
    }

    public function destroyVehicleAccessory(Vehicle $vehicle, int $accessory): JsonResponse
    {
        $row = $vehicle->accessories()->whereKey($accessory)->firstOrFail();
        $row->delete();

        return response()->json(['message' => 'تم حذف المستلزم.']);
    }

    public function updateVehicleDocument(Request $request, Vehicle $vehicle, int $document): JsonResponse
    {
        $row = $vehicle->documents()->whereKey($document)->firstOrFail();
        $data = $request->validate([
            'type' => ['sometimes', 'string', 'max:100'],
            'document_number' => ['nullable', 'string', 'max:80'],
            'file_path' => ['nullable', 'string', 'max:500'],
            'file_path_back' => ['nullable', 'string', 'max:500'],
            'issued_on' => ['nullable', 'date'],
            'expires_on' => ['nullable', 'date'],
            'notes' => ['nullable', 'string'],
            'archive_previous' => ['nullable', 'boolean'],
        ], [], [
            'type' => 'نوع المستند',
            'document_number' => 'رقم المستند',
            'file_path' => 'وجه المستند',
            'file_path_back' => 'ظهر المستند',
        ]);

        $type = strtolower((string) ($data['type'] ?? $row->type));
        $isLicense = str_contains($type, 'license') || str_contains($type, 'رخص');
        $shouldArchive = $isLicense || ! empty($data['archive_previous']);

        if ($shouldArchive) {
            unset($data['archive_previous']);
            $row = app(VehicleService::class)
                ->renewLicense($vehicle, $row, $data, $request->user()?->id);

            return response()->json([
                'data' => $row,
                'message' => 'تم تحديث الرخصة مع حفظ السجل السابق.',
            ]);
        }

        unset($data['archive_previous']);
        $row->update($data);

        return response()->json(['data' => $row->fresh(), 'message' => 'تم تحديث المستند.']);
    }

    public function vehicleDocumentHistory(Vehicle $vehicle): JsonResponse
    {
        $rows = VehicleDocumentHistory::query()
            ->where('vehicle_id', $vehicle->id)
            ->latest('archived_at')
            ->limit(100)
            ->get();

        return response()->json(['data' => $rows]);
    }

    public function destroyVehicleDocument(Vehicle $vehicle, int $document): JsonResponse
    {
        $row = $vehicle->documents()->whereKey($document)->firstOrFail();
        $row->delete();

        return response()->json(['message' => 'تم حذف المستند.']);
    }

    public function qrPayload(Request $request): JsonResponse
    {
        $type = $request->string('type', 'vehicle')->toString();
        $id = (int) $request->input('id');

        if ($type === 'vehicle') {
            if (! $request->user()?->hasPermission('vehicles.view')) {
                return response()->json(['message' => 'ليست لديك صلاحية لتنفيذ هذا الإجراء.'], 403);
            }
            $v = Vehicle::query()->findOrFail($id);

            return response()->json([
                'data' => [
                    'qr' => $this->qrVisitor->payloadUrl($v),
                    'label' => $v->brand.' '.$v->model.' · '.$v->plate,
                ],
            ]);
        }

        if (! $request->user()?->hasPermission('customers.view')) {
            return response()->json(['message' => 'ليست لديك صلاحية لتنفيذ هذا الإجراء.'], 403);
        }

        $c = Customer::query()->findOrFail($id);

        return response()->json([
            'data' => [
                'qr' => PublicAppUrl::to('/department-notice?customer_id='.$c->id),
                'label' => $c->full_name,
            ],
        ]);
    }

    /** بطاقة الرمز السريع للزائر — عامة بلا مصادقة (RSD ٦). */
    public function vehicleQrVisitorCard(Vehicle $vehicle): JsonResponse
    {
        abort_unless($vehicle->is_active, 404);

        return response()->json([
            'data' => $this->qrVisitor->card($vehicle),
        ]);
    }

    public function employeesLookup(Request $request): JsonResponse
    {
        // دليل الموظفين الكامل للسوبر أدمن فقط — صلاحية المصروفات/العهدة لا تكشف زملاء العمل.
        if (! PettyCashSpendGuard::canBrowseEmployeeDirectory($request->user())) {
            return response()->json(['data' => []]);
        }

        return response()->json([
            'data' => Employee::query()->where('status', 'active')->orderBy('name')->get(['id', 'name', 'job_title']),
        ]);
    }

    public function storePrintSnapshot(Request $request): JsonResponse
    {
        $data = $request->validate([
            'type' => ['required', 'in:contract,invoice,receipt,handover,department_notice'],
            'record_type' => ['required', 'string', 'max:120'],
            'record_id' => ['required', 'integer', 'min:1'],
            'payload' => ['required', 'array'],
        ], [], ['type' => 'نوع المستند']);

        $row = PrintSnapshot::query()->create([
            ...$data,
            'printed_by' => $request->user()?->id,
            'printed_at' => now(),
        ]);

        return response()->json(['data' => $row, 'message' => 'تم حفظ نسخة الطباعة.'], 201);
    }
}
