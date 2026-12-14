<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\ExtendContractRequest;
use App\Http\Requests\StoreContractRequest;
use App\Http\Requests\UpdateContractPricingRequest;
use App\Http\Requests\UpdateContractVehicleValueRequest;
use App\Models\Contract;
use App\Models\Customer;
use App\Models\DocumentTemplate;
use App\Models\Payment;
use App\Models\TenantSetting;
use App\Models\Violation;
use App\Services\Contracts\ContractAutoLateCloseCorrectionService;
use App\Services\Contracts\ContractDossierService;
use App\Services\Contracts\ContractLedgerMath;
use App\Services\Contracts\ContractLifecycleService;
use App\Services\Contracts\ContractSoftDeleteService;
use App\Services\Contracts\RentalProgressService;
use App\Services\Documents\DocumentTemplateService;
use App\Support\NestedCustomerRedactor;
use App\Support\PaginationInput;
use App\Support\PerfReadCache;
use App\Support\SmartSearch;
use App\Support\VehicleOwnerVisibility;
use App\Support\VehiclePrimaryPhoto;
use DomainException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

class ContractController extends Controller
{
    public function __construct(
        private readonly ContractLifecycleService $lifecycle,
        private readonly RentalProgressService $progress,
        private readonly DocumentTemplateService $documentTemplates,
        private readonly ContractSoftDeleteService $softDelete,
        private readonly ContractLedgerMath $ledgerMath,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $view = $request->string('view')->toString();
        // Calendar needs only schedule fields — skip progress/ledger/dossier-weight payload.
        if ($view === 'calendar') {
            return $this->calendarIndex($request);
        }
        // Pickers (مخالفات / استعلامات): id + labels فقط.
        if ($view === 'options') {
            return $this->optionsIndex($request);
        }

        $q = Contract::query()->with([
            'customer:id,full_name,phone,national_id,status',
            'vehicle:id,brand,model,plate,code',
            'deposit:id,contract_id,original_amount,status,deductions_total',
            'salesUser:id,name,phone,email,role_id,employee_id',
            'salesUser.role:id,name,label',
            'salesUser.employee:id,name',
        ])->latest('id');
        $user = $request->user();
        if ($user && $user->role?->name === 'sales' && ! $user->hasPermission('contracts.approve')) {
            $q->where('sales_user_id', $user->id);
        }
        if ($status = $request->string('status')->toString()) {
            $q->where('status', $status);
        }
        if ($tab = $request->string('tab')->toString()) {
            if ($tab === 'upcoming') {
                $q->whereIn('status', ['pending', 'approved'])
                    ->where('starts_at', '>', now()->endOfDay());
            } elseif ($tab === 'handover_today') {
                $q->whereIn('status', ['pending', 'approved'])
                    ->whereDate('starts_at', now()->toDateString());
            } elseif ($tab === 'overdue_handover') {
                // متأخر = (١) معاد التسليم فات ولسه ما اتسلّمتش · أو (٢) عقد نشط فات موعد الاستلام.
                $q->where(function ($qq) {
                    $qq->where(function ($handover) {
                        $handover->whereIn('status', ['pending', 'approved'])
                            ->whereNotNull('starts_at')
                            ->where('starts_at', '<=', now());
                    })->orWhere(function ($ret) {
                        $ret->where('status', 'active')
                            ->whereNotNull('planned_ends_at')
                            ->where('planned_ends_at', '<', now());
                    });
                });
            } elseif ($tab === 'due_receive') {
                // تحتاج استلام: نشط · متأخر أو ينتهي اليوم أو بكرة — الأقدم أولاً.
                $q->where('status', 'active')
                    ->whereNotNull('planned_ends_at')
                    ->where('planned_ends_at', '<=', now()->copy()->addDay()->endOfDay())
                    ->reorder()
                    ->orderBy('planned_ends_at')
                    ->orderBy('id');
            } elseif ($tab === 'with_balance') {
                $this->scopeWithOutstandingBalance($q);
            }
        }
        if ($search = $request->string('search')->toString()) {
            // بحث ذكي على كل العقود (قبل الترقيم) — رقم · عميل · هاتف · لوحة/كود العربية.
            $q->where(function ($qq) use ($search) {
                SmartSearch::constrain($qq, ['number'], $search);
                $qq->orWhereHas('customer', function ($c) use ($search) {
                    SmartSearch::constrain($c, ['full_name', 'phone'], $search);
                })
                    ->orWhereHas('vehicle', function ($v) use ($search) {
                        SmartSearch::constrain($v, ['plate', 'code', 'brand', 'model'], $search);
                    });
            });
        }
        if ($vehicleId = $request->integer('vehicle_id')) {
            $q->where('vehicle_id', $vehicleId);
        }

        // فترة من/إلى: تقاطع مع نافذة الإيجار (يعمل مع أي تاب/حالة).
        $from = $request->string('from')->toString();
        $to = $request->string('to')->toString();
        if ($from !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $from)) {
            $q->whereDate('planned_ends_at', '>=', $from);
        }
        if ($to !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $to)) {
            $q->whereDate('starts_at', '<=', $to);
        }

        // ترتيب صريح يتجاوز ترتيب التاب الافتراضي (مثل due_receive).
        $sort = $request->string('sort')->toString();
        if ($sort !== '') {
            $q->reorder();
            match ($sort) {
                'id_asc' => $q->orderBy('id'),
                'starts_at_asc' => $q->orderBy('starts_at')->orderBy('id'),
                'starts_at_desc' => $q->orderByDesc('starts_at')->orderByDesc('id'),
                'ends_at_asc' => $q->orderBy('planned_ends_at')->orderBy('id'),
                'ends_at_desc' => $q->orderByDesc('planned_ends_at')->orderByDesc('id'),
                default => $q->orderByDesc('id'),
            };
        }

        $perPage = PaginationInput::perPage($request, 20, PaginationInput::MAX_PER_PAGE);
        $page = PaginationInput::page($request);
        $rows = $q->paginate($perPage, [
            'id', 'number', 'status', 'customer_id', 'vehicle_id', 'sales_user_id',
            'starts_at', 'scheduled_starts_at', 'planned_ends_at', 'actual_ends_at', 'balance_due_on',
            'rental_day_basis', 'booked_days', 'late_fee_amount', 'tagged_late_days',
            'frozen_daily_rate', 'frozen_half_monthly_rate', 'frozen_monthly_rate',
            'frozen_agreed_deposit', 'frozen_deposit_currency', 'rent_basis',
            'period_rent', 'final_total', 'approved_days',
            'prepaid_excess_km_amount', 'excess_km_amount', 'damage_fee',
            'frozen_operating_insurance_fee', 'other_fees', 'delivery_service_fee', 'discount',
        ], 'page', $page);
        $contractIds = collect($rows->items())->pluck('id')->all();
        $openViolationTotals = $contractIds === []
            ? collect()
            : Violation::query()
                ->selectRaw('contract_id, SUM(amount) as total_amount, COUNT(*) as cnt')
                ->whereIn('contract_id', $contractIds)
                ->open()
                ->groupBy('contract_id')
                ->get()
                ->keyBy('contract_id');
        $paymentNets = $this->paymentNetsFor($contractIds);

        $vehicleIds = collect($rows->items())->pluck('vehicle_id')->all();
        $openMaintenanceByVehicle = $this->progress->openMaintenanceByVehicleIds($vehicleIds);
        $primaryPhotoUrls = VehiclePrimaryPhoto::urlsByVehicleIds($vehicleIds);

        $data = collect($rows->items())->map(function (Contract $c) use ($openViolationTotals, $paymentNets, $user, $openMaintenanceByVehicle, $primaryPhotoUrls) {
            $customer = $c->customer ? Customer::normalizeDateOnlyFields([
                'id' => $c->customer->id,
                'full_name' => $c->customer->full_name,
                'phone' => $c->customer->phone,
                'national_id' => $c->customer->national_id,
                'status' => $c->customer->status,
            ]) : null;
            $deposit = $c->deposit ? [
                'id' => $c->deposit->id,
                'original_amount' => (int) $c->deposit->original_amount,
                'status' => $c->deposit->status,
                'deductions_total' => (int) ($c->deposit->deductions_total ?? 0),
                'remaining' => $c->deposit->remaining(),
            ] : null;
            $total = $this->ledgerMath->chargeTotal($c);
            $paid = (int) ($paymentNets[$c->id] ?? 0);
            $agg = $openViolationTotals->get($c->id);
            $arr = [
                'id' => $c->id,
                'number' => $c->number,
                'status' => $c->status,
                'starts_at' => $c->starts_at?->toIso8601String(),
                'scheduled_starts_at' => $c->scheduled_starts_at?->toIso8601String(),
                'planned_ends_at' => $c->planned_ends_at?->toIso8601String(),
                'actual_ends_at' => $c->actual_ends_at?->toIso8601String(),
                'rental_day_basis' => $c->rental_day_basis,
                'booked_days' => $c->booked_days !== null ? (int) $c->booked_days : null,
                'late_fee_amount' => $c->late_fee_amount !== null ? (int) $c->late_fee_amount : null,
                'tagged_late_days' => $c->tagged_late_days !== null ? (int) $c->tagged_late_days : null,
                'balance_due_on' => $c->balance_due_on?->toDateString(),
                'frozen_daily_rate' => (int) $c->frozen_daily_rate,
                'frozen_half_monthly_rate' => $c->frozen_half_monthly_rate !== null ? (int) $c->frozen_half_monthly_rate : null,
                'frozen_monthly_rate' => $c->frozen_monthly_rate !== null ? (int) $c->frozen_monthly_rate : null,
                'frozen_agreed_deposit' => (int) ($c->frozen_agreed_deposit ?? 0),
                'frozen_deposit_currency' => $c->frozen_deposit_currency,
                'rent_basis' => $c->rent_basis,
                'period_rent' => $c->period_rent !== null ? (int) $c->period_rent : null,
                'final_total' => $c->final_total !== null ? (int) $c->final_total : null,
                'customer' => $customer,
                'vehicle' => $c->vehicle ? [
                    'id' => $c->vehicle->id,
                    'brand' => $c->vehicle->brand,
                    'model' => $c->vehicle->model,
                    'plate' => $c->vehicle->plate,
                    'code' => $c->vehicle->code,
                    'primary_photo_url' => $primaryPhotoUrls[(int) $c->vehicle->id] ?? null,
                ] : null,
                'deposit' => $deposit,
                'progress' => $this->progress->forContract($c, null, $openMaintenanceByVehicle),
                'created_by' => $c->salesUser?->displayName(),
                'sales_user' => $c->salesUser
                    ? ['id' => $c->salesUser->id, 'name' => $c->salesUser->displayName()]
                    : null,
                'open_violations_total' => (int) ($agg->total_amount ?? 0),
                'open_violations_count' => (int) ($agg->cnt ?? 0),
                'ledger' => [
                    'contract_total' => $total,
                    'paid' => $paid,
                    'balance' => max(0, $total - $paid),
                ],
            ];

            return VehicleOwnerVisibility::redactEmbedded(NestedCustomerRedactor::contract($arr, $user), $user);
        })->all();

        return response()->json([
            'data' => $data,
            'meta' => [
                'current_page' => $rows->currentPage(),
                'last_page' => $rows->lastPage(),
                'total' => $rows->total(),
            ],
            'summary' => $this->contractsSummary(),
        ]);
    }

    /**
     * Compact picker feed (violations / inquiries) — no progress/ledger/sales nesting.
     */
    private function optionsIndex(Request $request): JsonResponse
    {
        $q = Contract::query()
            ->with([
                'customer:id,full_name',
                'vehicle:id,brand,model,plate',
            ])
            ->latest('id');

        $user = $request->user();
        if ($user && $user->role?->name === 'sales' && ! $user->hasPermission('contracts.approve')) {
            $q->where('sales_user_id', $user->id);
        }
        if ($status = $request->string('status')->toString()) {
            $q->where('status', $status);
        }
        if ($vehicleId = $request->integer('vehicle_id')) {
            $q->where('vehicle_id', $vehicleId);
        }

        $perPage = PaginationInput::perPage($request, 100, PaginationInput::MAX_PER_PAGE);
        $page = PaginationInput::page($request);
        $rows = $q->paginate($perPage, [
            'id', 'number', 'status', 'starts_at', 'planned_ends_at', 'customer_id', 'vehicle_id',
        ], 'page', $page);

        $data = collect($rows->items())->map(function (Contract $c) {
            return [
                'id' => $c->id,
                'number' => $c->number,
                'status' => $c->status,
                'starts_at' => $c->starts_at?->toIso8601String(),
                'planned_ends_at' => $c->planned_ends_at?->toIso8601String(),
                'vehicle_id' => $c->vehicle_id,
                'customer' => $c->customer ? [
                    'id' => $c->customer->id,
                    'full_name' => $c->customer->full_name,
                ] : null,
                'vehicle' => $c->vehicle ? [
                    'id' => $c->vehicle->id,
                    'brand' => $c->vehicle->brand,
                    'model' => $c->vehicle->model,
                    'plate' => $c->vehicle->plate,
                ] : null,
            ];
        })->all();

        return response()->json([
            'data' => $data,
            'meta' => [
                'current_page' => $rows->currentPage(),
                'last_page' => $rows->lastPage(),
                'total' => $rows->total(),
            ],
        ]);
    }

    /**
     * Lightweight schedule feed for CalendarPage (same visible fields, no progress/ledger).
     */
    private function calendarIndex(Request $request): JsonResponse
    {
        $q = Contract::query()
            ->with([
                'customer:id,full_name',
                'vehicle:id,brand,model,plate',
            ])
            ->whereIn('status', ['pending', 'approved', 'active'])
            ->latest('id');

        $user = $request->user();
        if ($user && $user->role?->name === 'sales' && ! $user->hasPermission('contracts.approve')) {
            $q->where('sales_user_id', $user->id);
        }
        if ($vehicleId = $request->integer('vehicle_id')) {
            $q->where('vehicle_id', $vehicleId);
        }

        $perPage = PaginationInput::perPage($request, 200, PaginationInput::MAX_PER_PAGE);
        $page = PaginationInput::page($request);
        $rows = $q->paginate($perPage, [
            'id', 'number', 'status', 'starts_at', 'planned_ends_at', 'customer_id', 'vehicle_id',
        ], 'page', $page);

        $data = collect($rows->items())->map(function (Contract $c) {
            return [
                'id' => $c->id,
                'number' => $c->number,
                'status' => $c->status,
                'starts_at' => $c->starts_at?->toIso8601String(),
                'planned_ends_at' => $c->planned_ends_at?->toIso8601String(),
                'customer' => $c->customer ? [
                    'full_name' => $c->customer->full_name,
                ] : null,
                'vehicle' => $c->vehicle ? [
                    'brand' => $c->vehicle->brand,
                    'model' => $c->vehicle->model,
                    'plate' => $c->vehicle->plate,
                ] : null,
            ];
        })->all();

        return response()->json([
            'data' => $data,
            'meta' => [
                'current_page' => $rows->currentPage(),
                'last_page' => $rows->lastPage(),
                'total' => $rows->total(),
            ],
        ]);
    }

    /**
     * Single aggregated summary (same keys/values as the former 9 separate COUNT queries).
     *
     * @return array<string, int>
     */
    private function contractsSummary(): array
    {
        return PerfReadCache::remember('contracts:summary', function () {
            $now = now()->toDateTimeString();
            $endOfDay = now()->endOfDay()->toDateTimeString();
            $todayStart = now()->startOfDay()->toDateTimeString();
            $tomorrowStart = now()->copy()->addDay()->startOfDay()->toDateTimeString();
            $tomorrowEnd = now()->copy()->addDay()->endOfDay()->toDateTimeString();

            $row = Contract::query()
                ->toBase()
                ->selectRaw(
                    'COUNT(*) as total,
                    SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) as pending,
                    SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) as approved,
                    SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) as active,
                    SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) as completed,
                    SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) as cancelled,
                    SUM(CASE WHEN status IN (?, ?) AND starts_at > ? THEN 1 ELSE 0 END) as upcoming,
                    SUM(CASE WHEN status IN (?, ?) AND starts_at >= ? AND starts_at < ? THEN 1 ELSE 0 END) as handover_today,
                    SUM(CASE WHEN (
                        (status IN (?, ?) AND starts_at IS NOT NULL AND starts_at <= ?)
                        OR (status = ? AND planned_ends_at IS NOT NULL AND planned_ends_at < ?)
                    ) THEN 1 ELSE 0 END) as overdue_handover,
                    SUM(CASE WHEN status = ? AND planned_ends_at IS NOT NULL AND planned_ends_at <= ? THEN 1 ELSE 0 END) as due_receive',
                    [
                        'pending',
                        'approved',
                        'active',
                        'completed',
                        'cancelled',
                        'pending', 'approved', $endOfDay,
                        'pending', 'approved', $todayStart, $tomorrowStart,
                        'pending', 'approved', $now,
                        'active', $now,
                        'active', $tomorrowEnd,
                    ]
                )
                ->first();

            return [
                'total' => (int) ($row->total ?? 0),
                'pending' => (int) ($row->pending ?? 0),
                'approved' => (int) ($row->approved ?? 0),
                'active' => (int) ($row->active ?? 0),
                'completed' => (int) ($row->completed ?? 0),
                'cancelled' => (int) ($row->cancelled ?? 0),
                'upcoming' => (int) ($row->upcoming ?? 0),
                'handover_today' => (int) ($row->handover_today ?? 0),
                'overdue_handover' => (int) ($row->overdue_handover ?? 0),
                'due_receive' => (int) ($row->due_receive ?? 0),
                'with_balance' => $this->countWithOutstandingBalance(),
            ];
        });
    }

    /**
     * @param  list<int|string>  $contractIds
     * @return Collection<int, int>
     */
    private function paymentNetsFor(array $contractIds): Collection
    {
        if ($contractIds === []) {
            return collect();
        }

        return Payment::query()
            ->where('link_type', 'contract')
            ->whereIn('link_id', $contractIds)
            ->groupBy('link_id')
            ->selectRaw("link_id, SUM(CASE WHEN direction = 'in' THEN amount ELSE -amount END) as net")
            ->pluck('net', 'link_id')
            ->mapWithKeys(fn ($net, $id) => [(int) $id => (int) $net]);
    }

    /**
     * Approximate outstanding rent balance using stored totals (same floor as notifications).
     *
     * @param  Builder<Contract>  $q
     */
    private function scopeWithOutstandingBalance($q): void
    {
        // SQLite (tests) lacks GREATEST — use CASE for max(0, period charge).
        $periodCharge = 'COALESCE(period_rent, 0)
            + COALESCE(prepaid_excess_km_amount, 0)
            + COALESCE(excess_km_amount, 0)
            + COALESCE(damage_fee, 0)
            + COALESCE(other_fees, 0)
            + COALESCE(delivery_service_fee, 0)
            + COALESCE(frozen_operating_insurance_fee, 0)
            - COALESCE(discount, 0)';

        // مفتوحة (معلّق/معتمد/نشط): الإجمالي حيّ من الأسعار المجمّدة فلا يُحسب بـSQL — نحدّد المتبقي منها بنفس صيغة دفتر العقد.
        $open = Contract::query()->whereIn('status', ['pending', 'approved', 'active'])->get();
        $nets = $this->paymentNetsFor($open->pluck('id')->all());
        $openWithBalanceIds = $open
            ->filter(fn (Contract $c) => $this->ledgerMath->chargeTotal($c) > (int) ($nets[(int) $c->id] ?? 0))
            ->pluck('id')
            ->all();

        $q->where(function ($w) use ($periodCharge, $openWithBalanceIds) {
            $w->where(function ($completed) use ($periodCharge) {
                $completed->where('status', 'completed')
                    ->whereRaw(
                        "(CASE
                            WHEN COALESCE(final_total, 0) > 0 THEN final_total
                            WHEN ({$periodCharge}) > 0 THEN ({$periodCharge})
                            ELSE 0
                        END) > COALESCE((
                            SELECT SUM(CASE WHEN direction = 'in' THEN amount ELSE -amount END)
                            FROM payments
                            WHERE payments.link_type = 'contract'
                              AND payments.link_id = contracts.id
                              AND payments.deleted_at IS NULL
                        ), 0)"
                    );
            })->orWhereIn('id', $openWithBalanceIds);
        });
    }

    private function countWithOutstandingBalance(): int
    {
        $q = Contract::query();
        $this->scopeWithOutstandingBalance($q);

        return (int) $q->count();
    }

    public function store(StoreContractRequest $request): JsonResponse
    {
        try {
            $allowOverride = (bool) $request->user()?->hasPermission('contracts_price.override');
            $contract = $this->lifecycle->create($request->validated(), $request->user()?->id, $allowOverride);
        } catch (DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['data' => $this->presentContract($contract), 'message' => 'تم إنشاء العقد.'], 201);
    }

    public function show(Request $request, Contract $contract, ContractDossierService $dossier): JsonResponse
    {
        $this->authorize('view', $contract);

        return response()->json(['data' => $dossier->build($contract, $request->user())]);
    }

    public function approve(Request $request, Contract $contract): JsonResponse
    {
        $this->authorize('view', $contract);
        try {
            $contract = $this->lifecycle->approve($contract, $request->user()?->id);
        } catch (DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['data' => $this->presentContract($contract), 'message' => 'تمّت موافقة الإدارة وتثبيت الأسعار.']);
    }

    public function updatePricing(UpdateContractPricingRequest $request, Contract $contract): JsonResponse
    {
        $this->authorize('view', $contract);
        try {
            $contract = $this->lifecycle->updateFrozenPricing($contract, $request->validated(), $request->user()?->id);
        } catch (DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['data' => $this->presentContract($contract), 'message' => 'تم تعديل الأسعار مع تسجيل في سجل التدقيق.']);
    }

    public function updateVehicleValue(UpdateContractVehicleValueRequest $request, Contract $contract): JsonResponse
    {
        $this->authorize('view', $contract);
        try {
            $contract = $this->lifecycle->updateVehicleValueObligation(
                $contract,
                $request->validated(),
                $request->user()?->id,
            );
        } catch (DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['data' => $this->presentContract($contract), 'message' => 'تم تحديث التزام ثمن العربية.']);
    }

    public function handover(Request $request, Contract $contract): JsonResponse
    {
        $this->authorize('view', $contract);
        if ($contract->status === 'pending' && ! $request->user()?->hasPermission('contracts.approve')) {
            return response()->json([
                'message' => 'التسليم يتطلب عقداً بموافقة الإدارة، ولا تملك صلاحية الموافقة.',
            ], 403);
        }

        $data = $request->validate([
            'odometer_out' => ['required', 'integer', 'min:0'],
            'notes' => ['nullable', 'string'],
            'signature_data' => ['nullable', 'string'],
            'payment_amount' => ['nullable', 'integer', 'min:0'],
            'payment_method' => ['nullable', 'string', 'in:cash,card,transfer'],
            'payment_reference' => ['nullable', 'string', 'max:100'],
            'balance_due_on' => ['nullable', 'date', 'after_or_equal:today'],
            'accessories' => ['nullable', 'array'],
            'accessories.*.name' => ['required_with:accessories', 'string'],
            'accessories.*.expected_qty' => ['nullable', 'integer', 'min:0'],
            'accessories.*.actual_qty' => ['nullable', 'integer', 'min:0'],
            'accessories.*.ok' => ['nullable', 'boolean'],
            'damages' => ['nullable', 'array'],
            'damages.*.position' => ['required_with:damages', 'string'],
            'damages.*.description' => ['required_with:damages', 'string'],
        ], [], [
            'odometer_out' => 'عداد الخروج',
            'payment_amount' => 'مبلغ الدفعة',
            'payment_method' => 'طريقة الدفع',
        ]);

        try {
            $contract = $this->lifecycle->activateOnHandover(
                $contract,
                (int) $data['odometer_out'],
                $request->user()?->id,
                $data,
            );
        } catch (DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['data' => $this->presentContract($contract), 'message' => 'تم التسليم وتفعيل العقد.']);
    }

    public function returnVehicle(Request $request, Contract $contract): JsonResponse
    {
        $this->authorize('view', $contract);
        $data = $request->validate([
            'odometer_in' => ['required', 'integer', 'min:0'],
            'returned_at' => ['nullable', 'date'],
            'damage_fee' => ['nullable', 'integer', 'min:0'],
            'excess_km_amount' => ['nullable', 'integer', 'min:0'],
            'late_fee_amount' => ['nullable', 'integer', 'min:0'],
            'period_rent_amount' => ['nullable', 'integer', 'min:0'],
            'remaining_collected' => ['nullable', 'boolean'],
            'remaining_payment_method' => ['nullable', 'in:cash,card,transfer'],
            'balance_due_on' => ['nullable', 'date'],
            'surplus_action' => ['nullable', 'in:credit,refund'],
            'surplus_payment_method' => ['nullable', 'in:cash,card,transfer'],
            'notes' => ['nullable', 'string'],
            'signature_data' => ['nullable', 'string'],
            'accessories' => ['nullable', 'array'],
            'accessories.*.name' => ['required_with:accessories', 'string'],
            'accessories.*.expected_qty' => ['nullable', 'integer', 'min:0'],
            'accessories.*.actual_qty' => ['nullable', 'integer', 'min:0'],
            'accessories.*.ok' => ['nullable', 'boolean'],
            'damages' => ['nullable', 'array'],
            'damages.*.position' => ['required_with:damages', 'string'],
            'damages.*.description' => ['required_with:damages', 'string'],
        ], [], [
            'odometer_in' => 'عداد العودة',
            'excess_km_amount' => 'رسوم كيلو الزيادة',
            'late_fee_amount' => 'رسوم التأخير',
            'period_rent_amount' => 'إيجار المدة النهائي',
            'remaining_payment_method' => 'طريقة تحصيل المتبقي',
            'balance_due_on' => 'تاريخ تحصيل المتبقي',
            'surplus_action' => 'مصير الفائض',
            'surplus_payment_method' => 'طريقة رد الفائض',
        ]);

        $returnedAt = isset($data['returned_at']) ? new \DateTimeImmutable($data['returned_at']) : null;
        $excessOverride = array_key_exists('excess_km_amount', $data)
            ? (int) $data['excess_km_amount']
            : null;

        $lateFeeOverride = array_key_exists('late_fee_amount', $data) && $data['late_fee_amount'] !== null
            ? (int) $data['late_fee_amount']
            : null;

        $periodRentOverride = array_key_exists('period_rent_amount', $data) && $data['period_rent_amount'] !== null
            ? (int) $data['period_rent_amount']
            : null;

        $remainingCollected = array_key_exists('remaining_collected', $data) && $data['remaining_collected'] !== null
            ? (bool) $data['remaining_collected']
            : false;
        $remainingMethod = isset($data['remaining_payment_method']) ? (string) $data['remaining_payment_method'] : null;
        $remainingDueOn = $data['balance_due_on'] ?? null;
        $surplusAction = isset($data['surplus_action']) ? (string) $data['surplus_action'] : 'credit';
        $surplusMethod = isset($data['surplus_payment_method']) ? (string) $data['surplus_payment_method'] : null;

        try {
            $contract = $this->lifecycle->completeOnReturn(
                $contract,
                (int) $data['odometer_in'],
                $returnedAt,
                $request->user()?->id,
                (int) ($data['damage_fee'] ?? 0),
                $data,
                $excessOverride,
                $lateFeeOverride,
                $periodRentOverride,
                $remainingCollected,
                $remainingMethod,
                $remainingDueOn,
                $surplusAction,
                $surplusMethod,
            );
        } catch (DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['data' => $this->presentContract($contract), 'message' => 'تم الاستلام وإقفال الإجمالي.']);
    }

    /**
     * إزالة رسوم/أيام التأخير التلقائية بعد الإقفال — سوبر أدمن فقط.
     */
    public function correctAutoLate(Request $request, Contract $contract): JsonResponse
    {
        $data = $request->validate([
            'surplus_action' => ['nullable', 'in:credit,refund'],
            'dry_run' => ['sometimes', 'boolean'],
        ], [], [
            'surplus_action' => 'تسوية الفائض',
        ]);

        $service = app(ContractAutoLateCloseCorrectionService::class);
        try {
            if ($request->boolean('dry_run')) {
                $preview = $service->preview($contract);
                if (! $preview) {
                    return response()->json(['message' => 'العقد لا يطابق نمط التأخير التلقائي.'], 422);
                }

                return response()->json(['data' => $preview]);
            }

            $result = $service->apply(
                $contract,
                $data['surplus_action'] ?? 'credit',
                $request->user()?->id,
            );
        } catch (DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        unset($result['contract']);

        return response()->json([
            'data' => [
                'correction' => $result,
                'contract' => $this->presentContract(
                    $contract->fresh(['customer', 'vehicle', 'deposit', 'inspections.damages', 'vehicleSwaps'])
                ),
            ],
            'message' => 'تم تصحيح رسوم/أيام التأخير التلقائية.',
        ]);
    }

    /**
     * قائمة العقود المكتملة المرشحة لتصحيح التأخير التلقائي — سوبر أدمن فقط.
     */
    public function autoLateCorrectionCandidates(): JsonResponse
    {
        $service = app(ContractAutoLateCloseCorrectionService::class);
        $rows = $service->candidates()
            ->map(fn ($c) => $service->preview($c))
            ->filter()
            ->values();

        return response()->json([
            'data' => $rows,
            'meta' => [
                'count' => $rows->count(),
                'total_delta' => (int) $rows->sum('delta_final'),
            ],
        ]);
    }

    /**
     * تطبيق تصحيح التأخير التلقائي على كل المرشحين (أو قائمة ids) — سوبر أدمن فقط.
     */
    public function applyAutoLateCorrections(Request $request): JsonResponse
    {
        $data = $request->validate([
            'surplus_action' => ['nullable', 'in:credit,refund'],
            'contract_ids' => ['nullable', 'array'],
            'contract_ids.*' => ['integer', 'exists:contracts,id'],
            'confirm' => ['required', 'in:تصحيح التأخير التلقائي'],
        ], [], [
            'surplus_action' => 'تسوية الفائض',
            'confirm' => 'تأكيد التنفيذ',
        ]);

        $service = app(ContractAutoLateCloseCorrectionService::class);
        $surplus = $data['surplus_action'] ?? 'credit';
        $candidates = $service->candidates();
        if (! empty($data['contract_ids'])) {
            $ids = array_map('intval', $data['contract_ids']);
            $candidates = $candidates->whereIn('id', $ids)->values();
        }

        $applied = [];
        $failed = [];
        foreach ($candidates as $contract) {
            try {
                $result = $service->apply($contract, $surplus, $request->user()?->id);
                unset($result['contract']);
                $applied[] = $result;
            } catch (DomainException $e) {
                $failed[] = [
                    'contract_id' => (int) $contract->id,
                    'number' => (string) $contract->number,
                    'message' => $e->getMessage(),
                ];
            }
        }

        return response()->json([
            'data' => [
                'applied' => $applied,
                'failed' => $failed,
            ],
            'message' => 'تم تطبيق التصحيح على '.count($applied).' عقداً.',
        ]);
    }

    /**
     * تصحيح عداد العودة / رسوم كم الزيادة بعد الإقفال — سوبر أدمن فقط (middleware integrator).
     */
    public function correctReturn(Request $request, Contract $contract): JsonResponse
    {
        $data = $request->validate([
            'odometer_in' => ['nullable', 'integer', 'min:0'],
            'excess_km_amount' => ['nullable', 'integer', 'min:0'],
            'surplus_action' => ['nullable', 'in:credit,refund'],
            'surplus_payment_method' => ['nullable', 'in:cash,card,transfer'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ], [], [
            'odometer_in' => 'عداد العودة',
            'excess_km_amount' => 'رسوم كيلو الزيادة',
        ]);

        if (! array_key_exists('odometer_in', $data) && ! array_key_exists('excess_km_amount', $data)) {
            return response()->json(['message' => 'أدخل عداد العودة أو مبلغ رسوم الزيادة للتصحيح.'], 422);
        }

        try {
            $contract = $this->lifecycle->correctCompletedReturn(
                $contract,
                $data,
                $request->user()?->id,
            );
        } catch (DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json([
            'data' => $this->presentContract($contract),
            'message' => 'تم تصحيح الاستلام ورسوم كم الزيادة.',
        ]);
    }

    public function printData(Request $request, Contract $contract): JsonResponse
    {
        $this->authorize('view', $contract);
        $contract->load(['customer', 'vehicle.documents', 'vehicle.accessories', 'deposit.deductions', 'inspections.damages']);
        $tenant = TenantSetting::query()->first();
        $ops = is_array($tenant?->operational) ? $tenant->operational : [];

        $payments = Payment::query()
            ->where('link_type', 'contract')
            ->where('link_id', $contract->id)
            ->orderBy('paid_at')
            ->orderBy('id')
            ->get()
            ->map(fn ($p) => [
                'amount' => (int) $p->amount,
                'direction' => $p->direction,
                'method' => $p->method,
                'reference' => $p->reference ?? null,
                'paid_at' => $p->paid_at?->toDateString(),
                'date' => $p->paid_at?->toDateString(),
            ])
            ->values()
            ->all();

        $violations = Violation::query()
            ->where('contract_id', $contract->id)
            ->orderBy('occurred_at')
            ->orderBy('id')
            ->get()
            ->map(fn (Violation $v) => [
                'id' => $v->id,
                'amount' => (int) $v->amount,
                'occurred_at' => $v->occurred_at?->toDateString(),
                'status' => (string) $v->status,
                'location' => $v->location,
            ])
            ->values()
            ->all();

        $payload = VehicleOwnerVisibility::redactEmbedded(
            NestedCustomerRedactor::contract($contract->toArray(), $request->user()),
            $request->user(),
        );
        $payload['payments'] = $payments;
        $payload['violations'] = $violations;
        // Ensure print consumers always see a stable document number.
        $payload['number'] = $contract->number ?: ('C-'.$contract->id);

        // Templates are optional for print: never fail the whole print payload
        // if the migration has not been applied yet or rendering hits an edge case.
        $templates = [
            'contract' => null,
            'handover_receipt' => null,
        ];
        try {
            $contractTpl = $this->documentTemplates->getActive(DocumentTemplate::TYPE_CONTRACT);
            $handoverTpl = $this->documentTemplates->getActive(DocumentTemplate::TYPE_HANDOVER_RECEIPT);
            if ($contractTpl) {
                $contractVars = NestedCustomerRedactor::printVariables(
                    $this->documentTemplates->variablesForContract($contract, $tenant, $contractTpl),
                    $request->user(),
                );
                $templates['contract'] = [
                    ...$this->documentTemplates->present($contractTpl),
                    'rendered_html' => $this->documentTemplates->renderForContract(
                        $contract,
                        $contractTpl,
                        $contractVars,
                    ),
                    'variables' => $contractVars,
                ];
            }
            if ($handoverTpl) {
                $handoverVars = NestedCustomerRedactor::printVariables(
                    $this->documentTemplates->variablesForContract($contract, $tenant, $handoverTpl),
                    $request->user(),
                );
                $templates['handover_receipt'] = [
                    ...$this->documentTemplates->present($handoverTpl),
                    'rendered_html' => $this->documentTemplates->renderForContract(
                        $contract,
                        $handoverTpl,
                        $handoverVars,
                    ),
                    'variables' => $handoverVars,
                ];
            }
        } catch (\Throwable $e) {
            report($e);
            $templates = [
                'contract' => null,
                'handover_receipt' => null,
            ];
            $templateError = 'تعذّر تجهيز قالب الطباعة.';
        }

        return response()->json([
            'data' => [
                'tenant' => [
                    'center_name' => $tenant?->center_name,
                    'print_footer' => $tenant?->print_footer,
                    'logo_path' => $tenant?->logo_path,
                    'print_phone' => $ops['print_phone'] ?? null,
                    'print_address' => $ops['print_address'] ?? null,
                    'print_commercial_register' => $ops['print_commercial_register'] ?? null,
                    'print_tax_info' => $ops['print_tax_info'] ?? null,
                    'print_signer_name' => $ops['print_signer_name'] ?? null,
                    'company_tagline' => $ops['company_tagline'] ?? null,
                    'contract_terms' => $ops['contract_terms'] ?? null,
                ],
                'contract' => $payload,
                'templates' => $templates,
                'templates_error' => $templateError ?? null,
            ],
        ]);
    }

    public function cancel(Request $request, Contract $contract): JsonResponse
    {
        $this->authorize('view', $contract);
        $data = $request->validate([
            'reason' => ['required', 'string', 'min:3'],
        ], [], ['reason' => 'سبب الإلغاء']);

        try {
            $contract = $this->lifecycle->cancel($contract, $data['reason'], $request->user()?->id);
        } catch (DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['data' => $this->presentContract($contract), 'message' => 'تم إلغاء العقد.']);
    }

    public function extend(ExtendContractRequest $request, Contract $contract): JsonResponse
    {
        $this->authorize('view', $contract);
        try {
            $updated = $this->lifecycle->extend($contract, $request->validated(), $request->user()?->id);
        } catch (DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['data' => $this->presentContract($updated), 'message' => 'تم تمديد العقد.']);
    }

    public function swap(Request $request, Contract $contract): JsonResponse
    {
        $this->authorize('view', $contract);
        $data = $request->validate([
            'replacement_vehicle_id' => ['required', 'exists:vehicles,id'],
            'odometer_in' => ['required', 'integer', 'min:0'],
            'odometer_out' => ['required', 'integer', 'min:0'],
            'planned_ends_at' => ['nullable', 'date'],
            'damage_fee' => ['nullable', 'integer', 'min:0'],
            'signature_data' => ['nullable', 'string'],
            'damages' => ['nullable', 'array'],
            'damages.*.position' => ['required_with:damages', 'string', 'max:120'],
            'damages.*.description' => ['required_with:damages', 'string', 'max:500'],
            'damages.*.photo_path' => ['nullable', 'string', 'max:500'],
            'accessories' => ['nullable', 'array'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ], [], [
            'replacement_vehicle_id' => 'العربية البديلة',
            'odometer_in' => 'عداد العربية القديمة',
            'odometer_out' => 'عداد العربية البديلة',
            'damages' => 'الأضرار',
        ]);

        try {
            $result = $this->lifecycle->swapDueToFault($contract, $data, $request->user()?->id);
        } catch (DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json([
            'data' => $this->presentContract($result),
            'message' => 'تم التبديل بسبب عطل على نفس العقد مع فتح أمر صيانة للعربية السابقة.',
        ]);
    }

    public function receiveDeposit(Request $request, Contract $contract): JsonResponse
    {
        $this->authorize('view', $contract);
        $data = $request->validate([
            'amount' => ['nullable', 'integer', 'min:1'],
            'method' => ['required', 'string'],
            'receipt_number' => ['required', 'string'],
            'collection_ref' => ['nullable', 'string'],
        ], [], [
            'method' => 'طريقة التحصيل',
            'receipt_number' => 'رقم الإيصال',
        ]);

        try {
            $deposit = $this->lifecycle->receiveDeposit($contract, $data, $request->user()?->id);
        } catch (DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['data' => $deposit, 'message' => 'تم قبض التأمين النقدي.'], 201);
    }

    public function deductDeposit(Request $request, Contract $contract): JsonResponse
    {
        $this->authorize('view', $contract);
        $data = $request->validate([
            'reason' => ['required', 'string'],
            'amount' => ['required', 'integer', 'min:1'],
        ], [], ['reason' => 'سبب الخصم', 'amount' => 'المبلغ']);

        $deposit = $contract->deposit;
        if (! $deposit) {
            return response()->json(['message' => 'لا يوجد تأمين نقدي على العقد.'], 422);
        }

        try {
            $deposit = $this->lifecycle->deductDeposit($deposit, $data, (int) $request->user()->id);
        } catch (DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['data' => $deposit, 'message' => 'تم خصم المبلغ من التأمين.']);
    }

    public function returnDeposit(Request $request, Contract $contract): JsonResponse
    {
        $this->authorize('view', $contract);
        $data = $request->validate([
            'method' => ['required', 'string'],
            'receipt_number' => ['required', 'string'],
        ], [], ['method' => 'طريقة الرد', 'receipt_number' => 'رقم إيصال الرد']);

        $deposit = $contract->deposit;
        if (! $deposit) {
            return response()->json(['message' => 'لا يوجد تأمين نقدي على العقد.'], 422);
        }

        try {
            $deposit = $this->lifecycle->returnDeposit($deposit, $data['method'], $data['receipt_number'], $request->user()?->id);
        } catch (DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['data' => $deposit, 'message' => 'تم رد متبقي التأمين النقدي.']);
    }

    /**
     * حذف ناعم للعقد وكل ما يخصه — سوبر أدمن فقط (middleware integrator).
     */
    public function destroy(Request $request, Contract $contract): JsonResponse
    {
        $result = $this->softDelete->softDelete($contract, $request->user());

        return response()->json([
            'message' => 'تم الحذف الناعم للعقد وكل ما يخصه (ماليات · مخالفات · فحوصات · صيانة مرتبطة).',
            'data' => $result,
        ]);
    }

    /**
     * مسح كل العقود ناعماً + أوامر الشغل المتبقية — سوبر أدمن فقط.
     */
    public function softPurgeAll(Request $request): JsonResponse
    {
        $request->validate([
            'confirm' => ['required', 'string', 'in:حذف الكل'],
        ], [], [
            'confirm' => 'تأكيد الحذف',
        ]);

        $result = $this->softDelete->softPurgeAll($request->user());

        return response()->json([
            'message' => 'تم الحذف الناعم لكل العقود والصيانات المرتبطة/المتبقية.',
            'data' => $result,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function presentContract(mixed $contract): array
    {
        $payload = $contract instanceof Contract ? $contract->toArray() : (array) $contract;
        if (isset($payload['customer']) && is_array($payload['customer'])) {
            $payload['customer'] = Customer::normalizeDateOnlyFields($payload['customer']);
        }

        return VehicleOwnerVisibility::redactEmbedded(
            NestedCustomerRedactor::contract($payload, request()->user()),
            request()->user(),
        );
    }
}
