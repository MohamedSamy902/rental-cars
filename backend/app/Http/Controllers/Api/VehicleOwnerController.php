<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreVehicleOwnerRequest;
use App\Http\Requests\UpdateVehicleOwnerRequest;
use App\Models\MediaFile;
use App\Models\OwnerPayout;
use App\Models\Vehicle;
use App\Models\VehicleOwner;
use App\Services\Fleet\VehicleOwnerService;
use App\Support\PaginationInput;
use App\Support\SmartSearch;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class VehicleOwnerController extends Controller
{
    public function __construct(private readonly VehicleOwnerService $owners) {}

    public function index(Request $request): JsonResponse
    {
        $q = VehicleOwner::query()->withCount('vehicles')->latest('id');
        $canViewNid = (bool) $request->user()?->hasPermission('sensitive.view_national_id');
        if ($search = $request->string('search')->toString()) {
            SmartSearch::constrain($q, ['full_name', 'phone', 'national_id'], $search);
        }
        if ($request->boolean('active_only', false)) {
            $q->where('is_active', true);
        }

        $perPage = PaginationInput::perPage($request, 50, PaginationInput::MAX_PER_PAGE);
        $page = PaginationInput::page($request);
        $rows = $q->paginate($perPage, ['*'], 'page', $page);
        $data = collect($rows->items())->map(function (VehicleOwner $o) use ($canViewNid) {
            // نفس حساب العرض/التفصيل: شهور مكتملة من الجدول − مصروف (بلا owner_month_dues)
            return $this->present($o, $this->owners->balance($o), $canViewNid);
        });

        return response()->json([
            'data' => $data,
            'meta' => [
                'current_page' => $rows->currentPage(),
                'last_page' => $rows->lastPage(),
                'total' => $rows->total(),
            ],
        ]);
    }

    public function store(StoreVehicleOwnerRequest $request): JsonResponse
    {
        $owner = $this->owners->createOwner($request->validated());

        $canViewNid = (bool) $request->user()?->hasPermission('sensitive.view_national_id');

        return response()->json(['data' => $this->present($owner, null, $canViewNid), 'message' => 'تم تسجيل المالك.'], 201);
    }

    public function show(Request $request, VehicleOwner $owner): JsonResponse
    {
        $ym = $request->string('month')->toString() ?: now()->format('Y-m');
        $owner->load(['vehicles' => fn ($q) => $q->orderBy('code')]);
        $balance = $this->owners->balance($owner, $ym);
        // ملف المالك بلا ترحيل محاسبي (dues) — الصرف فقط + جدول عقد الإدارة الحي
        $payouts = $owner->payouts()->with('vehicle:id,code,plate')->orderByDesc('paid_on')->orderByDesc('id')->limit(50)->get();
        $canViewNid = (bool) $request->user()?->hasPermission('sensitive.view_national_id');
        $primaryPhotoUrls = $this->primaryPhotoUrlsByVehicle(
            $owner->vehicles->pluck('id')->map(fn ($id) => (int) $id)->all(),
        );

        return response()->json([
            'data' => [
                ...$this->present($owner, $balance, $canViewNid),
                'vehicles' => $owner->vehicles->map(function ($v) use ($balance, $primaryPhotoUrls) {
                    $row = collect($balance['vehicles_breakdown'] ?? [])->firstWhere('vehicle_id', $v->id);

                    return [
                        'id' => $v->id,
                        'code' => $v->code,
                        'plate' => $v->plate,
                        'brand' => $v->brand,
                        'model' => $v->model,
                        'primary_photo_url' => $primaryPhotoUrls[(int) $v->id] ?? null,
                        'owner_monthly_amount' => $v->owner_monthly_amount,
                        'owner_since' => $v->owner_since?->toDateString(),
                        'owner_agreement_starts_on' => $v->owner_agreement_starts_on?->toDateString(),
                        'owner_agreement_ends_on' => $v->owner_agreement_ends_on?->toDateString(),
                        'earned_completed' => (int) ($row['earned'] ?? 0),
                        'earned_shares' => $row['shares'] ?? [],
                        'is_active' => $v->is_active,
                    ];
                }),
                'payouts' => $payouts,
            ],
        ]);
    }

    public function update(UpdateVehicleOwnerRequest $request, VehicleOwner $owner): JsonResponse
    {
        $owner = $this->owners->updateOwner($owner, $request->validated());
        $canViewNid = (bool) $request->user()?->hasPermission('sensitive.view_national_id');

        return response()->json(['data' => $this->present($owner, null, $canViewNid), 'message' => 'تم تحديث المالك.']);
    }

    public function destroy(VehicleOwner $owner): JsonResponse
    {
        try {
            $this->owners->deleteOwner($owner);
        } catch (DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['message' => 'تم حذف المالك.']);
    }

    public function balance(Request $request, VehicleOwner $owner): JsonResponse
    {
        $ym = $request->string('month')->toString() ?: now()->format('Y-m');

        return response()->json(['data' => $this->owners->balance($owner, $ym)]);
    }

    public function accrue(Request $request, VehicleOwner $owner): JsonResponse
    {
        $data = $request->validate([
            'through' => ['nullable', 'regex:/^\d{4}-\d{2}$/'],
        ], [], [
            'through' => 'الشهر',
        ]);

        try {
            $created = $this->owners->ensureAccruedThrough(
                $owner,
                (string) ($data['through'] ?? now()->timezone(config('app.timezone', 'Africa/Cairo'))->format('Y-m')),
                $request->user()?->id,
            );
        } catch (DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json([
            'data' => $this->owners->balance($owner),
            'created' => $created,
            'message' => $created > 0 ? 'تم ترحيل الاستحقاق.' : 'لا يوجد استحقاق جديد.',
        ]);
    }

    public function payout(Request $request, VehicleOwner $owner): JsonResponse
    {
        $data = $request->validate([
            'amount' => ['required', 'integer', 'min:1'],
            'paid_on' => ['nullable', 'date'],
            'payment_method' => ['nullable', 'string', 'max:40'],
            'vehicle_id' => ['nullable', 'integer', 'exists:vehicles,id'],
            'notes' => ['nullable', 'string'],
        ], [], [
            'amount' => 'المبلغ',
            'paid_on' => 'تاريخ الصرف',
        ]);

        try {
            $rows = $this->owners->payout($owner, $data, $request->user()?->id);
        } catch (DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        $balance = $this->owners->balance($owner);
        $message = count($rows) > 1
            ? 'تم تسجيل الصرف وتوزيعه على الشهور (تصفية السابق ثم الزيادة على الحالي).'
            : 'تم تسجيل صرف للمالك.';

        return response()->json([
            'data' => $rows[0] ?? null,
            'payouts' => $rows,
            'balance' => $balance,
            'message' => $message,
        ], 201);
    }

    public function destroyPayout(Request $request, VehicleOwner $owner, OwnerPayout $payout): JsonResponse
    {
        try {
            $this->owners->voidPayout($owner, $payout, $request->user()?->id);
        } catch (DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json([
            'balance' => $this->owners->balance($owner),
            'message' => 'تم حذف الصرف وعكسه من الحسابات.',
        ]);
    }

    public function payoutsIndex(Request $request): JsonResponse
    {
        $q = OwnerPayout::query()->with(['owner:id,full_name', 'vehicle:id,code,plate'])->latest('paid_on')->latest('id');
        if ($ownerId = $request->integer('owner_id')) {
            $q->where('owner_id', $ownerId);
        }
        if ($month = $request->string('month')->toString()) {
            $q->whereBetween('paid_on', [$month.'-01', $month.'-31']);
        }

        return response()->json(['data' => $q->limit(100)->get()]);
    }

    /**
     * @param  list<int>  $vehicleIds
     * @return array<int, string> vehicle_id => media file URL
     */
    private function primaryPhotoUrlsByVehicle(array $vehicleIds): array
    {
        if ($vehicleIds === []) {
            return [];
        }

        $rows = MediaFile::query()
            ->where('attachable_type', Vehicle::class)
            ->whereIn('attachable_id', $vehicleIds)
            ->where(function ($q) {
                $q->where('collection', 'vehicle_photos')
                    ->orWhereIn('purpose', ['photo', 'primary', 'gallery']);
            })
            ->orderByRaw("case when purpose = 'primary' then 0 else 1 end")
            ->orderBy('id')
            ->get(['id', 'attachable_id', 'purpose']);

        $map = [];
        foreach ($rows as $media) {
            $vehicleId = (int) $media->attachable_id;
            if (isset($map[$vehicleId])) {
                continue;
            }
            $map[$vehicleId] = url('/api/media/'.$media->id.'/file');
        }

        return $map;
    }

    /**
     * @param  array<string, mixed>|null  $balance
     * @return array<string, mixed>
     */
    private function present(VehicleOwner $o, ?array $balance = null, bool $canViewNationalId = false): array
    {
        $nid = $o->national_id;
        if ($nid !== null && $nid !== '' && ! $canViewNationalId) {
            $nid = (string) $nid;
            $len = mb_strlen($nid);
            $visible = min(4, $len);
            $nid = str_repeat('*', max(0, $len - $visible)).mb_substr($nid, -$visible);
        }

        return [
            'id' => $o->id,
            'full_name' => $o->full_name,
            'phone' => $o->phone,
            'phone_alt' => $o->phone_alt,
            'national_id' => $nid,
            'nationality' => $o->nationality,
            'id_front_path' => $o->id_front_path,
            'id_back_path' => $o->id_back_path,
            'notes' => $o->notes,
            'is_active' => $o->is_active,
            'vehicles_count' => $o->vehicles_count ?? $o->vehicles()->count(),
            'balance' => $balance,
        ];
    }
}
