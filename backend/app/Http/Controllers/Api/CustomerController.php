<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreCustomerRequest;
use App\Http\Requests\UpdateCustomerRequest;
use App\Models\Customer;
use App\Models\CustomerCreditMovement;
use App\Models\Violation;
use App\Services\Contracts\ContractLedgerMath;
use App\Services\Customers\CustomerCreditService;
use App\Support\PaginationInput;
use App\Support\SmartSearch;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CustomerController extends Controller
{
    public function __construct(
        private readonly CustomerCreditService $credits,
        private readonly ContractLedgerMath $ledgerMath,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $q = Customer::query()->latest('id');
        if ($search = $request->string('search')->toString()) {
            SmartSearch::constrain($q, ['full_name', 'phone', 'national_id'], $search);
        }
        if ($status = $request->string('status')->toString()) {
            $q->where('status', $status);
        }

        $perPage = PaginationInput::perPage($request, 50, PaginationInput::MAX_PER_PAGE);
        $page = PaginationInput::page($request);
        $rows = $q->paginate($perPage, ['*'], 'page', $page);
        $canViewNid = (bool) $request->user()?->hasPermission('sensitive.view_national_id');

        return response()->json([
            'data' => collect($rows->items())->map(
                fn (Customer $c) => $this->presentCustomer($c, $canViewNid)
            )->values(),
            'meta' => [
                'current_page' => $rows->currentPage(),
                'last_page' => $rows->lastPage(),
                'total' => $rows->total(),
            ],
        ]);
    }

    public function store(StoreCustomerRequest $request): JsonResponse
    {
        $data = $this->resolveMediaPaths($request->validated());
        $customer = Customer::query()->create([
            ...$data,
            'status' => 'active',
        ]);

        $canViewNid = (bool) $request->user()?->hasPermission('sensitive.view_national_id');

        return response()->json([
            'data' => $this->presentCustomer($customer, $canViewNid),
            'message' => 'تم تسجيل العميل.',
        ], 201);
    }

    public function show(Request $request, Customer $customer): JsonResponse
    {
        $this->authorize('view', $customer);
        $canViewNid = (bool) $request->user()?->hasPermission('sensitive.view_national_id');

        $customer->load([
            'contracts' => fn ($q) => $q->with('vehicle:id,brand,model,plate,code')->latest('id')->limit(50),
        ]);

        $violations = Violation::query()
            ->with(['vehicle:id,brand,model,plate', 'contract:id,number'])
            ->where('customer_id', $customer->id)
            ->latest('id')
            ->limit(50)
            ->get()
            ->map(function ($v) {
                $row = $v->toArray();
                if (isset($row['contract']) && is_array($row['contract'])) {
                    $row['contract']['code'] = $row['contract']['number'] ?? null;
                }

                return $row;
            })
            ->values();

        $payload = $this->presentCustomer($customer, $canViewNid);

        // أرقام الفلوس لا تُكشف بصلاحية customers.view وحدها.
        $user = $request->user();
        $canMoney = $user !== null && ($user->hasPermission('payments.view')
            || $user->hasPermission('accounting.view')
            || $user->hasPermission('contracts.view'));

        $payload['contracts'] = $customer->contracts->map(function ($c) use ($canMoney) {
            $ledger = $canMoney ? $this->ledgerMath->forContract($c) : null;
            $total = $ledger ? (int) $ledger['total'] : null;
            $paid = $ledger ? max(0, (int) $ledger['paid']) : null;
            $remaining = $ledger ? (int) $ledger['balance'] : null;

            return [
                'id' => $c->id,
                'code' => $c->number,
                'number' => $c->number,
                'status' => $c->status,
                'starts_at' => optional($c->starts_at)?->toDateString(),
                'planned_ends_at' => optional($c->planned_ends_at)?->toDateString(),
                'actual_ends_at' => optional($c->actual_ends_at)?->toDateString(),
                'daily_rate' => $canMoney ? $c->frozen_daily_rate : null,
                'deposit' => $canMoney ? $c->frozen_agreed_deposit : null,
                'period_rent' => $canMoney ? (int) ($c->period_rent ?: 0) : null,
                'final_total' => $canMoney ? (int) ($c->final_total ?: 0) : null,
                'total' => $total,
                'paid' => $paid,
                'remaining' => $remaining,
                'balance_due_on' => $canMoney ? optional($c->balance_due_on)?->toDateString() : null,
                'vehicle' => $c->vehicle,
            ];
        })->values();

        $creditLedger = collect($canMoney ? $this->credits->ledger($customer) : [])->map(function (CustomerCreditMovement $m) {
            return [
                'id' => $m->id,
                'direction' => $m->direction,
                'amount' => (int) $m->amount,
                'reason' => $m->reason,
                'contract_id' => $m->contract_id,
                'moved_at' => optional($m->moved_at)?->toIso8601String(),
                'notes' => $m->notes,
            ];
        })->values();

        $payload['accounts'] = $canMoney ? [
            ...$this->ledgerMath->customerTotals((int) $customer->id),
            'credit_balance' => (int) $customer->credit_balance,
        ] : null;
        if (! $canMoney) {
            unset($payload['credit_balance']);
        }
        $payload['credit_ledger'] = $creditLedger;
        $payload['violations'] = $violations;

        return response()->json([
            'data' => $payload,
            'credit_ledger' => $creditLedger,
        ]);
    }

    public function applyCredit(Request $request, Customer $customer): JsonResponse
    {
        $data = $request->validate([
            'contract_id' => ['required', 'exists:contracts,id'],
            'amount' => ['required', 'integer', 'min:1'],
        ], [], [
            'contract_id' => 'العقد',
            'amount' => 'المبلغ',
        ]);

        try {
            $result = $this->credits->applyToContract(
                $customer,
                (int) $data['contract_id'],
                (int) $data['amount'],
                $request->user()?->id,
            );
        } catch (DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json([
            'data' => $result,
            'message' => 'تم خصم الرصيد الدائن لسداد العقد.',
        ]);
    }

    public function refundCredit(Request $request, Customer $customer): JsonResponse
    {
        $data = $request->validate([
            'amount' => ['required', 'integer', 'min:1'],
            'method' => ['required', 'in:cash,card,transfer'],
            'contract_id' => ['nullable', 'integer', 'exists:contracts,id'],
            'notes' => ['nullable', 'string', 'max:300'],
        ], [], [
            'amount' => 'المبلغ',
            'method' => 'طريقة الرد',
            'contract_id' => 'العقد',
            'notes' => 'ملاحظات',
        ]);

        try {
            $result = $this->credits->refund(
                $customer,
                (int) $data['amount'],
                (string) $data['method'],
                isset($data['contract_id']) ? (int) $data['contract_id'] : null,
                $data['notes'] ?? null,
                $request->user()?->id,
            );
        } catch (DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json([
            'data' => $result,
            'message' => 'تم رد الرصيد الدائن للعميل وتسجيل الحركة في الحسابات.',
        ]);
    }

    public function update(UpdateCustomerRequest $request, Customer $customer): JsonResponse
    {
        $data = $this->resolveMediaPaths($request->validated());

        if (($data['status'] ?? null) === 'blacklist') {
            $data['blacklisted_at'] = now();
            $data['blacklisted_by'] = $request->user()?->id;
        }

        $customer->update($data);

        $canViewNid = (bool) $request->user()?->hasPermission('sensitive.view_national_id');

        return response()->json([
            'data' => $this->presentCustomer($customer->fresh(), $canViewNid),
            'message' => 'تم تحديث العميل.',
        ]);
    }

    public function destroy(Customer $customer): JsonResponse
    {
        $this->authorize('delete', $customer);
        $hasActive = $customer->contracts()
            ->whereIn('status', ['pending', 'approved', 'active'])
            ->exists();

        if ($hasActive) {
            return response()->json([
                'message' => 'لا يمكن حذف العميل لوجود عقود نشطة.',
            ], 422);
        }

        $stamp = '__del_'.$customer->id;
        $customer->forceFill([
            'phone' => mb_substr((string) $customer->phone, 0, 200).$stamp,
            'national_id' => $customer->national_id
                ? mb_substr((string) $customer->national_id, 0, 200).$stamp
                : null,
        ])->save();
        $customer->delete();

        return response()->json(['message' => 'تم حذف العميل.']);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function resolveMediaPaths(array $data): array
    {
        if (! empty($data['national_id_media_id'])) {
            $data['national_id_image_path'] = '/media/'.(int) $data['national_id_media_id'].'/file';
        }
        if (! empty($data['license_media_id'])) {
            $data['license_image_path'] = '/media/'.(int) $data['license_media_id'].'/file';
        }
        unset($data['national_id_media_id'], $data['license_media_id']);

        return $data;
    }

    /**
     * @return array<string, mixed>
     */
    private function presentCustomer(Customer $customer, bool $canViewNationalId): array
    {
        $data = $customer->toArray();
        unset($data['contracts']);
        $nid = $data['national_id'] ?? null;

        if ($nid !== null && $nid !== '' && ! $canViewNationalId) {
            $nid = (string) $nid;
            $len = mb_strlen($nid);
            $visible = min(4, $len);
            $data['national_id'] = str_repeat('*', max(0, $len - $visible)).mb_substr($nid, -$visible);
        }

        return Customer::normalizeDateOnlyFields($data);
    }
}
