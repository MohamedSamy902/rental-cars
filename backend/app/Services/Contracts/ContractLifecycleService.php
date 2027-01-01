<?php

namespace App\Services\Contracts;

use App\Models\AuditLog;
use App\Models\Contract;
use App\Models\ContractVehicleSwap;
use App\Models\Customer;
use App\Models\CustomerCreditMovement;
use App\Models\Deposit;
use App\Models\DepositDeduction;
use App\Models\Inspection;
use App\Models\Payment;
use App\Models\TenantSetting;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\Violation;
use App\Services\Accounting\AccountingService;
use App\Services\Accounting\PaymentMethodNormalizer;
use App\Services\Customers\CustomerCreditService;
use App\Services\Fleet\VehicleAvailabilityService;
use App\Services\Maintenance\WorkOrderService;
use App\Services\Notifications\NotificationDispatchService;
use App\Support\DepositCurrency;
use Carbon\Carbon;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class ContractLifecycleService
{
    private const DEFAULT_DAILY_KM_ALLOWANCE = 200;

    private const DEFAULT_EXCESS_KM_RATE = 5;

    public function __construct(
        private readonly ContractPricingService $pricing,
        private readonly VehicleAvailabilityService $availability,
        private readonly AccountingService $accounting,
        private readonly InspectionService $inspections,
        private readonly NotificationDispatchService $notifications,
        private readonly CustomerCreditService $credits,
        private readonly WorkOrderService $workOrders,
        private readonly ContractLedgerMath $ledgerMath,
    ) {}

    private function fractionDayThreshold(): ?int
    {
        $ops = TenantSetting::query()->first()?->operational ?? [];
        if (! is_array($ops)) {
            return null;
        }
        $hours = $ops['rental_fraction_extra_day_hours'] ?? null;
        if ($hours === null || $hours === '' || (int) $hours <= 0) {
            return null;
        }

        return (int) $hours;
    }

    /** عقود قديمة بلا عمود/قيمة → elapsed_24h (ك٫١). */
    private function dayBasisFor(?Contract $contract): string
    {
        return $this->pricing->normalizeDayBasis($contract?->rental_day_basis);
    }

    private function normalizeBookedDays(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }
        $days = (int) $value;
        if ($days < 1 || $days > 3650) {
            throw new DomainException('عدد الأيام يجب أن يكون بين ١ و ٣٦٥٠.');
        }

        return $days;
    }

    /** نهاية متوقعة = البداية + عدد الأيام (نفس الساعة الجدارية، ٢٤ ساعة لكل يوم). */
    private function plannedEndFromDuration(mixed $startsAt, int $days): Carbon
    {
        return Carbon::parse($startsAt)->addDays($days);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function create(array $data, ?int $userId = null, bool $allowPriceOverride = false): Contract
    {
        // $allowPriceOverride محفوظ للتوافق؛ سعر/وديعة الإنشاء من النموذج دائماً (ن٫٥).
        unset($allowPriceOverride);

        return DB::transaction(function () use ($data, $userId) {
            $bookedDays = $this->normalizeBookedDays($data['duration_days'] ?? null);
            if ($bookedDays !== null) {
                $data['planned_ends_at'] = $this->plannedEndFromDuration($data['starts_at'], $bookedDays);
            }

            /** @var Vehicle $vehicle */
            $vehicle = Vehicle::query()->whereKey($data['vehicle_id'])->lockForUpdate()->firstOrFail();
            if (! $vehicle->is_active) {
                throw new DomainException('العربية غير نشطة.');
            }
            if (in_array($vehicle->manual_status, [
                VehicleAvailabilityService::STATUS_MAINTENANCE,
                VehicleAvailabilityService::STATUS_OUT_OF_SERVICE,
                VehicleAvailabilityService::STATUS_SOLD,
            ], true)) {
                throw new DomainException('العربية غير متاحة للعقد في حالتها الحالية.');
            }

            $customer = Customer::query()->findOrFail($data['customer_id']);
            if (in_array($customer->status, ['blacklist', 'blacklisted'], true)) {
                throw new DomainException('العميل في القائمة السوداء.');
            }

            $this->assertOwnerAgreementCoversRental($vehicle, $data['planned_ends_at']);
            $this->assertNoOverlap(
                (int) $data['vehicle_id'],
                $data['starts_at'],
                $data['planned_ends_at'],
                isset($data['extended_from_contract_id']) ? (int) $data['extended_from_contract_id'] : null,
            );
            $number = $data['number'] ?? $this->nextNumber();

            // ن٫٥: السعر اليومي والوديعة من النموذج عند الإنشاء بلا اشتراط صلاحية تجاوز السعر.
            // صلاحية contracts_price.override محصورة بتعديل أسعار عقد معتمد لاحقاً.
            $dailyRate = array_key_exists('daily_rate', $data) && $data['daily_rate'] !== null
                ? (int) $data['daily_rate']
                : (int) $vehicle->daily_rate;
            $deposit = array_key_exists('deposit', $data) && $data['deposit'] !== null
                ? (int) $data['deposit']
                : (int) $vehicle->default_deposit;
            $depositCurrency = DepositCurrency::normalize(
                array_key_exists('deposit_currency', $data) ? ($data['deposit_currency'] ?? null) : null
            );
            $ops = TenantSetting::query()->first()?->operational ?? [];
            $halfFactor = is_numeric($ops['showroom_half_monthly_factor'] ?? null)
                ? (float) $ops['showroom_half_monthly_factor']
                : ContractPricingService::DEFAULT_HALF_MONTHLY_FACTOR;
            $monthlyFactor = is_numeric($ops['showroom_monthly_factor'] ?? null)
                ? (float) $ops['showroom_monthly_factor']
                : ContractPricingService::DEFAULT_MONTHLY_FACTOR;
            $halfMonthlyRate = array_key_exists('half_monthly_rate', $data) && $data['half_monthly_rate'] !== null
                ? (int) $data['half_monthly_rate']
                : (array_key_exists('weekly_rate', $data) && $data['weekly_rate'] !== null
                    ? (int) $data['weekly_rate'] // توافق مؤقت إن وصل الطلب بالاسم القديم
                    : ($vehicle->half_monthly_rate !== null
                        ? (int) $vehicle->half_monthly_rate
                        : (int) round($dailyRate * $halfFactor)));
            $monthlyRate = array_key_exists('monthly_rate', $data) && $data['monthly_rate'] !== null
                ? (int) $data['monthly_rate']
                : ($vehicle->monthly_rate !== null
                    ? (int) $vehicle->monthly_rate
                    : (int) round($dailyRate * $monthlyFactor));
            $dayBasis = $bookedDays !== null
                ? ContractPricingService::DAY_BASIS_HANDOVER_24H
                : ContractPricingService::DAY_BASIS_CALENDAR;
            $plannedDays = $bookedDays ?? $this->pricing->countRentalDays(
                Carbon::parse($data['starts_at']),
                Carbon::parse($data['planned_ends_at']),
                $this->fractionDayThreshold(),
                $dayBasis,
            );
            $rentBasis = $this->pricing->resolveRentBasisFromDays($plannedDays);
            // بدل الكم وسعر الزيادة يُحدَّدان عند الإنشاء لأي منشئ (بلا صلاحية تجاوز السعر).
            // مفاتيح الإعدادات: default_daily_km / excess_km_rate (الواجهة) مع توافق الأسماء القديمة.
            $defaultKmAllowance = (int) (
                $ops['default_daily_km_allowance']
                ?? $ops['default_daily_km']
                ?? self::DEFAULT_DAILY_KM_ALLOWANCE
            );
            $defaultExcessRate = (int) (
                $ops['default_excess_km_rate']
                ?? $ops['excess_km_rate']
                ?? self::DEFAULT_EXCESS_KM_RATE
            );
            $kmAllowance = array_key_exists('daily_km_allowance', $data) && $data['daily_km_allowance'] !== null
                ? (int) $data['daily_km_allowance']
                : $defaultKmAllowance;
            $excessRate = array_key_exists('excess_km_rate', $data) && $data['excess_km_rate'] !== null
                ? (int) $data['excess_km_rate']
                : $defaultExcessRate;
            $prepaidExcessKm = max(0, (int) ($data['prepaid_excess_km'] ?? 0));
            $prepaidExcessAmount = $this->pricing->prepaidExcessAmount($prepaidExcessKm, $excessRate);

            $accessories = $this->resolveAccessoriesSnapshot($vehicle, $data['accessory_ids'] ?? null);
            $delivery = $this->pricing->normalizeDeliveryService($data);
            [$includeVehicleValue, $vehicleValueText] = $this->normalizeVehicleValueObligation($data);

            if (array_key_exists('odometer', $data) && $data['odometer'] !== null) {
                $odo = (int) $data['odometer'];
                if ($odo < (int) $vehicle->odometer) {
                    throw new DomainException('العداد الحالي أقل من عداد العربية المسجّل.');
                }
                $vehicle->update(['odometer' => $odo, 'odometer_source' => 'manual']);
            }

            $contract = Contract::query()->create([
                'number' => $number,
                'customer_id' => $data['customer_id'],
                'vehicle_id' => $data['vehicle_id'],
                'guarantor_customer_id' => $data['guarantor_customer_id'] ?? null,
                'status' => $data['status'] ?? 'pending',
                'starts_at' => $data['starts_at'],
                'planned_ends_at' => $data['planned_ends_at'],
                'min_days' => $data['min_days'] ?? null,
                'rental_day_basis' => $dayBasis,
                'booked_days' => $bookedDays,
                'frozen_daily_rate' => $dailyRate,
                'rent_basis' => $rentBasis,
                'frozen_half_monthly_rate' => $halfMonthlyRate,
                'frozen_monthly_rate' => $monthlyRate,
                'frozen_daily_km_allowance' => $kmAllowance,
                'frozen_excess_km_rate' => $excessRate,
                'prepaid_excess_km' => $prepaidExcessKm,
                'prepaid_excess_km_amount' => $prepaidExcessAmount,
                'frozen_agreed_deposit' => $deposit,
                'frozen_deposit_currency' => $depositCurrency,
                'frozen_operating_insurance_fee' => $data['operating_insurance_fee'] ?? null,
                'include_vehicle_value_obligation' => $includeVehicleValue,
                'frozen_vehicle_value_text' => $vehicleValueText,
                'discount' => $data['discount'] ?? 0,
                'other_fees' => $data['other_fees'] ?? 0,
                'other_fees_description' => $data['other_fees_description'] ?? null,
                'has_delivery_service' => $delivery['has_delivery_service'],
                'delivery_service_fee' => $delivery['delivery_service_fee'],
                'delivery_service_notes' => $delivery['delivery_service_notes'],
                'sales_user_id' => $userId,
                'notes' => $data['notes'] ?? null,
                'balance_due_on' => $data['balance_due_on'] ?? null,
                'accessories_json' => $accessories,
                'extended_from_contract_id' => $data['extended_from_contract_id'] ?? null,
                'swapped_from_contract_id' => $data['swapped_from_contract_id'] ?? null,
                'swap_reason' => $data['swap_reason'] ?? null,
            ]);

            AuditLog::query()->create([
                'user_id' => $userId,
                'action' => 'created',
                'record_type' => Contract::class,
                'record_id' => $contract->id,
                'after' => [
                    'number' => $contract->number,
                    'vehicle_id' => $contract->vehicle_id,
                    'plate' => $vehicle->plate,
                    'customer_id' => $contract->customer_id,
                ],
            ]);

            $paymentAmount = (int) ($data['payment_amount'] ?? 0);
            if ($paymentAmount > 0) {
                $this->accounting->recordPayment([
                    'amount' => $paymentAmount,
                    'method' => $data['payment_method'] ?? 'cash',
                    'direction' => 'in',
                    'reference' => $data['payment_reference'] ?? ('NEW-'.$contract->number),
                    'link_type' => 'contract',
                    'link_id' => $contract->id,
                    'notes' => $data['payment_notes'] ?? 'دفعة عند إنشاء الحجز',
                    'balance_due_on' => $data['balance_due_on'] ?? null,
                ], $userId);

                AuditLog::query()->create([
                    'user_id' => $userId,
                    'action' => 'payment_recorded',
                    'record_type' => Contract::class,
                    'record_id' => $contract->id,
                    'after' => [
                        'number' => $contract->number,
                        'amount' => $paymentAmount,
                        'method' => $data['payment_method'] ?? 'cash',
                        'balance_due_on' => $data['balance_due_on'] ?? null,
                    ],
                ]);
            } else {
                $this->syncBalanceDueOn($contract, $data['balance_due_on'] ?? null);
            }

            return $contract->fresh()->load(['customer', 'vehicle', 'salesUser:id,name']);
        });
    }

    /**
     * يضبط أو يمسح تاريخ تحصيل المتبقي حسب الرصيد الحالي.
     */
    public function syncBalanceDueOn(Contract $contract, mixed $dueOn = null): void
    {
        $remaining = app(ContractLedgerMath::class)->remainingCollectible($contract->fresh());
        if ($remaining < 1) {
            if ($contract->balance_due_on !== null) {
                $contract->balance_due_on = null;
                $contract->save();
            }

            return;
        }

        if ($dueOn === null || $dueOn === '') {
            return;
        }

        $contract->balance_due_on = Carbon::parse((string) $dueOn)->toDateString();
        $contract->save();
    }

    /**
     * @param  list<int|string>|null  $accessoryIds
     * @return list<array{id:int,name:string,qty:int}>
     */
    private function resolveAccessoriesSnapshot(Vehicle $vehicle, ?array $accessoryIds): array
    {
        $vehicle->loadMissing('accessories');
        $all = $vehicle->accessories->where('is_active', true);
        if ($accessoryIds === null) {
            return $all->map(fn ($a) => [
                'id' => (int) $a->id,
                'name' => (string) $a->name,
                'qty' => (int) ($a->default_qty ?? 1),
            ])->values()->all();
        }
        $wanted = collect($accessoryIds)->map(fn ($id) => (int) $id)->filter()->all();

        return $all->whereIn('id', $wanted)->map(fn ($a) => [
            'id' => (int) $a->id,
            'name' => (string) $a->name,
            'qty' => (int) ($a->default_qty ?? 1),
        ])->values()->all();
    }

    public function approve(Contract $contract, ?int $userId = null, bool $reSnapshotRatesFromVehicle = false): Contract
    {
        // $reSnapshotRatesFromVehicle مُهمَل عمداً: الأسعار المجمّدة لا تُستبدل بسعر العربية أبداً.
        unset($reSnapshotRatesFromVehicle);

        return DB::transaction(function () use ($contract, $userId) {
            /** @var Contract $locked */
            $locked = Contract::query()->whereKey($contract->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== 'pending') {
                throw new DomainException('لا يمكن منح موافقة الإدارة على هذا العقد في حالته الحالية.');
            }

            /** @var Vehicle $vehicle */
            $vehicle = Vehicle::query()->whereKey($locked->vehicle_id)->lockForUpdate()->firstOrFail();

            $this->assertOwnerAgreementCoversRental($vehicle, $locked->planned_ends_at);
            $this->assertNoOverlap(
                (int) $locked->vehicle_id,
                $locked->starts_at,
                $locked->planned_ends_at,
                $locked->id,
                $locked->extended_from_contract_id !== null ? (int) $locked->extended_from_contract_id : null,
            );

            $days = $this->pricing->countRentalDays(
                $locked->starts_at,
                $locked->planned_ends_at,
                $this->fractionDayThreshold(),
                $this->dayBasisFor($locked),
            );

            // ن٫٥ / RSD ٣٫٤: الأسعار المجمّدة عند الإنشاء تبقى بلا استثناء — لا تُستبدل بسعر العربية الحيّ.
            $rate = (int) $locked->frozen_daily_rate;
            $deposit = (int) $locked->frozen_agreed_deposit;
            if ($rate < 1) {
                throw new DomainException('لا يمكن منح موافقة الإدارة بدون سعر يومي مثبّت على العقد.');
            }

            $locked->fill([
                'status' => 'approved',
                'approved_days' => $days,
                'frozen_daily_rate' => $rate,
                'frozen_agreed_deposit' => $deposit,
                'frozen_min_days' => $locked->min_days,
                'allowed_km' => $this->pricing->allowedKilometers(
                    (int) $locked->frozen_daily_km_allowance,
                    $days,
                ),
            ])->save();

            AuditLog::query()->create([
                'user_id' => $userId,
                'action' => 'approved',
                'record_type' => Contract::class,
                'record_id' => $locked->id,
                'after' => [
                    'status' => 'approved',
                    'approved_days' => $days,
                    'frozen_daily_rate' => $locked->frozen_daily_rate,
                    'frozen_agreed_deposit' => $locked->frozen_agreed_deposit,
                ],
            ]);

            $this->notifyLifecycle(
                'موافقة الإدارة على عقد',
                "العقد {$locked->number} بانتظار التسليم بعد موافقة الإدارة.",
                $locked,
                $userId,
            );

            return $locked->fresh(['customer', 'vehicle', 'deposit']);
        });
    }

    /**
     * تعديل عقد قيد المراجعة فقط — بعد الاعتماد تُثبَّت الحقول والأسعار.
     *
     * @param  array<string, mixed>  $data
     */
    public function updatePending(Contract $contract, array $data, ?int $userId = null, bool $allowPriceOverride = false): Contract
    {
        if ($contract->status !== 'pending') {
            throw new DomainException('يمكن تعديل بيانات العقد فقط وهو قيد المراجعة — بعد موافقة الإدارة تُثبَّت الأسعار والحقول.');
        }

        // $allowPriceOverride للتوافق؛ تعديل قيد المراجعة يقبل السعر المكتوب دائماً.
        unset($allowPriceOverride);

        return DB::transaction(function () use ($contract, $data, $userId) {
            /** @var Contract $locked */
            $locked = Contract::query()->whereKey($contract->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== 'pending') {
                throw new DomainException('يمكن تعديل بيانات العقد فقط وهو قيد المراجعة — بعد موافقة الإدارة تُثبَّت الأسعار والحقول.');
            }

            $vehicleId = (int) ($data['vehicle_id'] ?? $locked->vehicle_id);
            $startsAt = (string) ($data['starts_at'] ?? $locked->starts_at);
            $endsAt = (string) ($data['planned_ends_at'] ?? $locked->planned_ends_at);
            $isHandoverBasis = $this->dayBasisFor($locked) === ContractPricingService::DAY_BASIS_HANDOVER_24H;
            $bookedDays = $isHandoverBasis
                ? ($this->normalizeBookedDays($data['duration_days'] ?? null) ?? (int) ($locked->booked_days ?? 0))
                : null;
            if ($isHandoverBasis && $bookedDays !== null && $bookedDays > 0) {
                $endsAt = (string) $this->plannedEndFromDuration($startsAt, $bookedDays);
            } else {
                $bookedDays = null;
            }

            /** @var Vehicle $vehicle */
            $vehicle = Vehicle::query()->whereKey($vehicleId)->lockForUpdate()->firstOrFail();
            if (! $vehicle->is_active) {
                throw new DomainException('العربية غير نشطة.');
            }
            if (in_array($vehicle->manual_status, [
                VehicleAvailabilityService::STATUS_MAINTENANCE,
                VehicleAvailabilityService::STATUS_OUT_OF_SERVICE,
                VehicleAvailabilityService::STATUS_SOLD,
            ], true)) {
                throw new DomainException('العربية غير متاحة للعقد في حالتها الحالية.');
            }

            $customerId = (int) ($data['customer_id'] ?? $locked->customer_id);
            $customer = Customer::query()->findOrFail($customerId);
            if (in_array($customer->status, ['blacklist', 'blacklisted'], true)) {
                throw new DomainException('العميل في القائمة السوداء.');
            }

            $this->assertOwnerAgreementCoversRental($vehicle, $endsAt);
            $this->assertNoOverlap($vehicleId, $startsAt, $endsAt, $locked->id);

            // قيد المراجعة: أي سعر مُرسل من النموذج يُثبَّت على العقد (نفس قاعدة الإنشاء).
            $dailyRate = array_key_exists('daily_rate', $data) && $data['daily_rate'] !== null
                ? (int) $data['daily_rate']
                : (int) $locked->frozen_daily_rate;
            $halfMonthlyRate = array_key_exists('half_monthly_rate', $data) && $data['half_monthly_rate'] !== null
                ? (int) $data['half_monthly_rate']
                : (array_key_exists('weekly_rate', $data) && $data['weekly_rate'] !== null
                    ? (int) $data['weekly_rate']
                    : (int) ($locked->frozen_half_monthly_rate ?? 0));
            $monthlyRate = array_key_exists('monthly_rate', $data) && $data['monthly_rate'] !== null
                ? (int) $data['monthly_rate']
                : (int) ($locked->frozen_monthly_rate ?? 0);
            $rentBasis = $this->pricing->resolveRentBasisFromDays(
                $this->pricing->countRentalDays(
                    Carbon::parse($startsAt),
                    Carbon::parse($endsAt),
                    $this->fractionDayThreshold(),
                    $this->dayBasisFor($locked),
                ),
            );

            $deposit = array_key_exists('deposit', $data) && $data['deposit'] !== null
                ? (int) $data['deposit']
                : (int) $locked->frozen_agreed_deposit;
            $depositCurrency = array_key_exists('deposit_currency', $data)
                ? DepositCurrency::normalize($data['deposit_currency'] ?? null)
                : DepositCurrency::normalize($locked->frozen_deposit_currency ?? null);
            $kmAllowance = array_key_exists('daily_km_allowance', $data) && $data['daily_km_allowance'] !== null
                ? (int) $data['daily_km_allowance']
                : (int) ($locked->frozen_daily_km_allowance ?? 200);
            $excessRate = array_key_exists('excess_km_rate', $data) && $data['excess_km_rate'] !== null
                ? (int) $data['excess_km_rate']
                : (int) ($locked->frozen_excess_km_rate ?? 5);
            $prepaidExcessKm = array_key_exists('prepaid_excess_km', $data) && $data['prepaid_excess_km'] !== null
                ? max(0, (int) $data['prepaid_excess_km'])
                : (int) ($locked->prepaid_excess_km ?? 0);
            $prepaidExcessAmount = $this->pricing->prepaidExcessAmount($prepaidExcessKm, $excessRate);

            if (array_key_exists('accessory_ids', $data)) {
                $accessories = $this->resolveAccessoriesSnapshot($vehicle, $data['accessory_ids']);
            } else {
                $accessories = is_array($locked->accessories_json) ? $locked->accessories_json : [];
            }

            if (array_key_exists('odometer', $data) && $data['odometer'] !== null) {
                $odo = (int) $data['odometer'];
                if ($odo < (int) $vehicle->odometer && $vehicleId === (int) $locked->vehicle_id) {
                    // السماح بنفس العداد أو أعلى؛ إن تغيّرت العربية استخدم عدادها الحالي كحد أدنى.
                }
                if ($odo < (int) $vehicle->odometer) {
                    throw new DomainException('العداد الحالي أقل من عداد العربية المسجّل.');
                }
                $vehicle->update(['odometer' => $odo, 'odometer_source' => 'manual']);
            }

            $before = [
                'customer_id' => $locked->customer_id,
                'vehicle_id' => $locked->vehicle_id,
                'starts_at' => (string) $locked->starts_at,
                'planned_ends_at' => (string) $locked->planned_ends_at,
                'frozen_daily_rate' => $locked->frozen_daily_rate,
                'frozen_agreed_deposit' => $locked->frozen_agreed_deposit,
            ];

            $locked->fill([
                'customer_id' => $customerId,
                'vehicle_id' => $vehicleId,
                'guarantor_customer_id' => array_key_exists('guarantor_customer_id', $data)
                    ? $data['guarantor_customer_id']
                    : $locked->guarantor_customer_id,
                'starts_at' => $startsAt,
                'planned_ends_at' => $endsAt,
                'booked_days' => $bookedDays ?? $locked->booked_days,
                'min_days' => array_key_exists('min_days', $data) ? $data['min_days'] : $locked->min_days,
                'frozen_daily_rate' => $dailyRate,
                'rent_basis' => $rentBasis,
                'frozen_half_monthly_rate' => $halfMonthlyRate > 0 ? $halfMonthlyRate : $locked->frozen_half_monthly_rate,
                'frozen_monthly_rate' => $monthlyRate > 0 ? $monthlyRate : $locked->frozen_monthly_rate,
                'frozen_daily_km_allowance' => $kmAllowance,
                'frozen_excess_km_rate' => $excessRate,
                'prepaid_excess_km' => $prepaidExcessKm,
                'prepaid_excess_km_amount' => $prepaidExcessAmount,
                'frozen_agreed_deposit' => $deposit,
                'frozen_deposit_currency' => $depositCurrency,
                'discount' => array_key_exists('discount', $data) ? (int) $data['discount'] : $locked->discount,
                'other_fees' => array_key_exists('other_fees', $data) ? (int) $data['other_fees'] : $locked->other_fees,
                'other_fees_description' => array_key_exists('other_fees_description', $data)
                    ? $data['other_fees_description']
                    : $locked->other_fees_description,
                'notes' => array_key_exists('notes', $data) ? $data['notes'] : $locked->notes,
                'accessories_json' => $accessories,
            ]);
            if (
                array_key_exists('has_delivery_service', $data)
                || array_key_exists('delivery_service_fee', $data)
                || array_key_exists('delivery_service_notes', $data)
            ) {
                $delivery = $this->pricing->normalizeDeliveryService(
                    $data,
                    (bool) $locked->has_delivery_service,
                    (int) ($locked->delivery_service_fee ?? 0),
                    $locked->delivery_service_notes,
                );
                $locked->fill($delivery);
            }
            if (
                array_key_exists('include_vehicle_value_obligation', $data)
                || array_key_exists('vehicle_value_text', $data)
            ) {
                [$includeVehicleValue, $vehicleValueText] = $this->normalizeVehicleValueObligation([
                    'include_vehicle_value_obligation' => array_key_exists('include_vehicle_value_obligation', $data)
                        ? $data['include_vehicle_value_obligation']
                        : $locked->include_vehicle_value_obligation,
                    'vehicle_value_text' => array_key_exists('vehicle_value_text', $data)
                        ? $data['vehicle_value_text']
                        : $locked->frozen_vehicle_value_text,
                ]);
                $locked->fill([
                    'include_vehicle_value_obligation' => $includeVehicleValue,
                    'frozen_vehicle_value_text' => $vehicleValueText,
                ]);
            }
            $locked->save();

            if (array_key_exists('balance_due_on', $data)) {
                $this->syncBalanceDueOn($locked, $data['balance_due_on']);
            }

            AuditLog::query()->create([
                'user_id' => $userId,
                'action' => 'updated',
                'record_type' => Contract::class,
                'record_id' => $locked->id,
                'before' => $before,
                'after' => [
                    'customer_id' => $locked->customer_id,
                    'vehicle_id' => $locked->vehicle_id,
                    'starts_at' => (string) $locked->starts_at,
                    'planned_ends_at' => (string) $locked->planned_ends_at,
                    'frozen_daily_rate' => $locked->frozen_daily_rate,
                    'frozen_agreed_deposit' => $locked->frozen_agreed_deposit,
                ],
            ]);

            return $locked->fresh()->load(['customer', 'vehicle', 'salesUser:id,name', 'deposit']);
        });
    }

    /**
     * تعديل أسعار العقد. قيد المراجعة كما هو. بعد الموافقة للسوبر أدمن فقط،
     * ويُعاد احتساب الإيجار والإجمالي وتُسوَّى قيود الإيراد بقيد تصحيحي.
     *
     * @param  array<string, mixed>  $data
     */
    public function updateFrozenPricing(Contract $contract, array $data, ?int $userId = null): Contract
    {
        if (! in_array($contract->status, ['pending', 'approved', 'active', 'completed'], true)) {
            throw new DomainException('لا يمكن تعديل أسعار عقد ملغي.');
        }

        return DB::transaction(function () use ($contract, $data, $userId) {
            /** @var Contract $locked */
            $locked = Contract::query()->whereKey($contract->id)->lockForUpdate()->firstOrFail();
            if (! in_array($locked->status, ['pending', 'approved', 'active', 'completed'], true)) {
                throw new DomainException('لا يمكن تعديل أسعار عقد ملغي.');
            }

            $before = [
                'frozen_daily_rate' => (int) $locked->frozen_daily_rate,
                'frozen_half_monthly_rate' => (int) ($locked->frozen_half_monthly_rate ?? 0),
                'frozen_monthly_rate' => (int) ($locked->frozen_monthly_rate ?? 0),
                'period_rent' => (int) ($locked->period_rent ?? 0),
                'discount' => (int) $locked->discount,
                'other_fees' => (int) $locked->other_fees,
                'delivery_service_fee' => (int) ($locked->delivery_service_fee ?? 0),
                'excess_km_amount' => (int) $locked->excess_km_amount,
                'final_total' => (int) ($locked->final_total ?? 0),
                'frozen_daily_km_allowance' => (int) ($locked->frozen_daily_km_allowance ?? 0),
                'frozen_excess_km_rate' => (int) ($locked->frozen_excess_km_rate ?? 0),
                'prepaid_excess_km_amount' => (int) ($locked->prepaid_excess_km_amount ?? 0),
                'frozen_agreed_deposit' => (int) ($locked->frozen_agreed_deposit ?? 0),
            ];
            $prepaidWasIncluded = $this->completedFinalIncludesPrepaid($locked);

            $daily = array_key_exists('daily_rate', $data) ? (int) $data['daily_rate'] : (int) $locked->frozen_daily_rate;
            $half = array_key_exists('half_monthly_rate', $data) && $data['half_monthly_rate'] !== null
                ? (int) $data['half_monthly_rate']
                : (int) ($locked->frozen_half_monthly_rate ?? 0);
            $monthly = array_key_exists('monthly_rate', $data) && $data['monthly_rate'] !== null
                ? (int) $data['monthly_rate']
                : (int) ($locked->frozen_monthly_rate ?? 0);
            $kmAllowance = array_key_exists('daily_km_allowance', $data)
                ? (int) $data['daily_km_allowance']
                : (int) ($locked->frozen_daily_km_allowance ?? self::DEFAULT_DAILY_KM_ALLOWANCE);
            $excessRate = array_key_exists('excess_km_rate', $data)
                ? (int) $data['excess_km_rate']
                : (int) ($locked->frozen_excess_km_rate ?? self::DEFAULT_EXCESS_KM_RATE);
            $discount = array_key_exists('discount', $data) ? (int) $data['discount'] : (int) $locked->discount;
            $otherFees = array_key_exists('other_fees', $data) ? (int) $data['other_fees'] : (int) $locked->other_fees;

            $days = $this->pricingDays($locked);
            $basis = $this->pricing->normalizeRentBasis($locked->rent_basis ?: ContractPricingService::BASIS_DAILY);
            $calculatedRent = $this->pricing->periodRent(
                $days,
                $basis,
                $daily,
                $half > 0 ? $half : null,
                $monthly > 0 ? $monthly : null,
            );
            $previousRent = (int) ($locked->period_rent ?? 0);
            if ($previousRent <= 0) {
                $previousRent = $this->ledgerMath->displayPeriodRent($locked);
            }
            $dailyChanged = $daily !== $before['frozen_daily_rate'];
            $ratesChanged = $dailyChanged
                || ($half > 0 && $half !== $before['frozen_half_monthly_rate'])
                || ($monthly > 0 && $monthly !== $before['frozen_monthly_rate']);
            // نفس حاسبة شاشة الإضافة: سعر اليوم × الأيام، أيّاً كانت الشريحة.
            $dailyCalcRent = max(0, $daily * $days);
            $periodRent = $dailyChanged ? $dailyCalcRent : $calculatedRent;
            if (array_key_exists('period_rent_amount', $data) && $data['period_rent_amount'] !== null && $data['period_rent_amount'] !== '') {
                $writtenRent = max(0, (int) $data['period_rent_amount']);
                // لو سعر اليوم اتغيّر وإيجار المدة لسه الرقم القديم، تُعتمد حاسبة الأيام × سعر اليوم.
                if ($dailyChanged && $writtenRent === $previousRent) {
                    $periodRent = $dailyCalcRent;
                } elseif (! $ratesChanged || $writtenRent !== $previousRent) {
                    $periodRent = $writtenRent;
                }
            }
            if ($periodRent !== $calculatedRent) {
                $unit = $this->pricing->unitRateFromPeriodRent($days, $basis, $periodRent);
                if ($unit > 0) {
                    if ($basis === ContractPricingService::BASIS_HALF_MONTHLY) {
                        $half = $unit;
                    } elseif ($basis === ContractPricingService::BASIS_MONTHLY) {
                        $monthly = $unit;
                    } else {
                        $daily = $unit;
                    }
                }
            }

            $allowedKm = $this->pricing->allowedKilometers($kmAllowance, $days);
            $prepaidKm = array_key_exists('prepaid_excess_km', $data) && $data['prepaid_excess_km'] !== null
                ? max(0, (int) $data['prepaid_excess_km'])
                : (int) ($locked->prepaid_excess_km ?? 0);
            $prepaidAmount = (int) ($locked->prepaid_excess_km_amount ?? 0);
            $oldExcessRate = (int) ($before['frozen_excess_km_rate']);
            $oldPrepaidKm = (int) ($locked->prepaid_excess_km ?? 0);
            if ($prepaidKm !== $oldPrepaidKm || ($prepaidKm > 0 && $prepaidAmount === $oldPrepaidKm * max(0, $oldExcessRate) && $excessRate !== $oldExcessRate)) {
                $prepaidAmount = $this->pricing->prepaidExcessAmount($prepaidKm, $excessRate);
            }

            $excessKm = $locked->excess_km !== null ? (int) $locked->excess_km : null;
            $excessAmount = (int) $locked->excess_km_amount;
            $allowanceChanged = $kmAllowance !== $before['frozen_daily_km_allowance'];
            $rateChanged = $excessRate !== $oldExcessRate;
            if (
                $locked->status === 'completed'
                && $locked->odometer_in !== null
                && ($excessKm !== null || $excessAmount > 0)
                && ($allowanceChanged || $rateChanged)
            ) {
                $driven = $this->accumulatedDrivenKm($locked, (int) $locked->odometer_in);
                $previousExcessKm = $excessKm ?? max(0, $driven - $this->pricing->allowedKilometers($before['frozen_daily_km_allowance'], $days));
                $previousBillable = $this->pricing->billableExcessKilometers($previousExcessKm, $prepaidKm);
                $wasFormula = $excessAmount === $previousBillable * max(0, $oldExcessRate);
                $excessKm = max(0, $driven - $allowedKm);
                if ($wasFormula) {
                    $excessAmount = $this->pricing->billableExcessKilometers($excessKm, $prepaidKm) * max(0, $excessRate);
                }
            }

            $deposit = array_key_exists('deposit', $data) ? (int) $data['deposit'] : (int) $locked->frozen_agreed_deposit;
            $previousDeposit = (int) $locked->frozen_agreed_deposit;

            $locked->fill([
                'frozen_daily_rate' => $daily,
                'frozen_half_monthly_rate' => $half > 0 ? $half : $locked->frozen_half_monthly_rate,
                'frozen_monthly_rate' => $monthly > 0 ? $monthly : $locked->frozen_monthly_rate,
                'frozen_daily_km_allowance' => $kmAllowance,
                'frozen_excess_km_rate' => $excessRate,
                'frozen_agreed_deposit' => $deposit,
                'frozen_deposit_currency' => array_key_exists('deposit_currency', $data)
                    ? DepositCurrency::normalize($data['deposit_currency'] ?? null)
                    : $locked->frozen_deposit_currency,
                'prepaid_excess_km' => $prepaidKm,
                'prepaid_excess_km_amount' => $prepaidAmount,
                'notes' => array_key_exists('notes', $data) ? $data['notes'] : $locked->notes,
                'allowed_km' => $allowedKm,
                'discount' => $discount,
                'other_fees' => $otherFees,
                'other_fees_description' => array_key_exists('other_fees_description', $data)
                    ? $data['other_fees_description']
                    : $locked->other_fees_description,
                'period_rent' => $periodRent,
                'excess_km' => $excessKm,
                'excess_km_amount' => $excessAmount,
            ]);

            if ($deposit !== $previousDeposit) {
                $received = Deposit::query()->where('contract_id', $locked->id)->lockForUpdate()->first();
                if (
                    $received
                    && $received->status === 'received'
                    && (int) $received->original_amount === $previousDeposit
                    && (int) $received->deductions_total === 0
                ) {
                    $received->original_amount = $deposit;
                    $received->save();
                }
            }

            if (
                array_key_exists('has_delivery_service', $data)
                || array_key_exists('delivery_service_fee', $data)
                || array_key_exists('delivery_service_notes', $data)
            ) {
                $locked->fill($this->pricing->normalizeDeliveryService(
                    $data,
                    (bool) $locked->has_delivery_service,
                    (int) ($locked->delivery_service_fee ?? 0),
                    $locked->delivery_service_notes,
                ));
            }

            $prepaidForFinal = $locked->status === 'completed'
                ? ($prepaidWasIncluded ? $prepaidAmount : 0)
                : $prepaidAmount;
            $final = (int) round($this->pricing->finalTotal([
                'period_rent' => $periodRent,
                'discount' => $discount,
                'prepaid_excess_km_fee' => $prepaidForFinal,
                'excess_km_fee' => $locked->status === 'completed' ? $excessAmount : 0,
                'damage_fee' => $locked->status === 'completed' ? (int) $locked->damage_fee : 0,
                'operating_insurance_fee' => (int) ($locked->frozen_operating_insurance_fee ?? 0),
                'other_fees' => $otherFees,
                'delivery_service_fee' => (int) ($locked->delivery_service_fee ?? 0),
            ]));
            if ($final < 0) {
                throw new DomainException('الخصم أكبر من إجمالي العقد.');
            }
            // الدفتر يعتمد final_total المخزّن إن كان موجباً حتى قبل ختم الإقفال.
            $locked->final_total = $final;

            $locked->save();

            if (in_array($locked->status, ['active', 'completed'], true)) {
                $this->accounting->realignContractRentRecognition($locked->fresh(), $userId, true);
            }

            if ($locked->status === 'completed') {
                $fresh = $locked->fresh();
                if ($discount !== $before['discount']) {
                    $this->accounting->trueUpContractCloseIncome(
                        $fresh,
                        '4000',
                        -$discount,
                        'تعديل خصم عقد '.$locked->number,
                        $userId,
                    );
                }
                $excessRevenue = $prepaidForFinal + $excessAmount;
                $previousExcessRevenue = ($prepaidWasIncluded ? $before['prepaid_excess_km_amount'] : 0) + $before['excess_km_amount'];
                if ($excessRevenue !== $previousExcessRevenue) {
                    $this->accounting->trueUpContractCloseIncome(
                        $fresh,
                        '4100',
                        $excessRevenue,
                        'تعديل كم زيادة عقد '.$locked->number,
                        $userId,
                    );
                }
                if ($otherFees !== $before['other_fees']) {
                    $this->accounting->trueUpContractCloseIncome(
                        $fresh,
                        '4300',
                        (int) ($locked->frozen_operating_insurance_fee ?? 0) + $otherFees,
                        'تعديل رسوم عقد '.$locked->number,
                        $userId,
                    );
                }
                $deliveryFee = (int) ($locked->delivery_service_fee ?? 0);
                if ($deliveryFee !== $before['delivery_service_fee']) {
                    $this->accounting->trueUpContractCloseIncome(
                        $fresh,
                        '4400',
                        $deliveryFee,
                        'تعديل خدمة تسليم عقد '.$locked->number,
                        $userId,
                    );
                }
            }

            AuditLog::query()->create([
                'user_id' => $userId,
                'action' => 'contract_pricing_updated',
                'record_type' => Contract::class,
                'record_id' => $locked->id,
                'before' => $before,
                'after' => [
                    'frozen_daily_rate' => (int) $locked->frozen_daily_rate,
                    'period_rent' => (int) $locked->period_rent,
                    'final_total' => (int) ($locked->final_total ?? 0),
                    'discount' => (int) $locked->discount,
                    'other_fees' => (int) $locked->other_fees,
                ],
            ]);

            return $locked->fresh(['customer', 'vehicle', 'deposit']);
        });
    }

    private function pricingDays(Contract $contract): int
    {
        $days = (int) ($contract->approved_days ?: $contract->booked_days ?: 0);
        if ($days <= 0 && $contract->starts_at) {
            $end = $contract->status === 'completed' && $contract->actual_ends_at
                ? $contract->actual_ends_at
                : $contract->planned_ends_at;
            if ($end) {
                $days = $this->pricing->countRentalDays(
                    $contract->starts_at,
                    $end,
                    $this->fractionDayThreshold(),
                    $this->dayBasisFor($contract),
                );
            }
        }

        return max(1, $days);
    }

    /** إقفال بمبلغ كم يدوي قد يستبعد الباقة المدفوعة مقدماً من الإجمالي حتى لا تُحسب مرتين. */
    private function completedFinalIncludesPrepaid(Contract $contract): bool
    {
        $prepaid = (int) ($contract->prepaid_excess_km_amount ?? 0);
        if ($contract->status !== 'completed' || $prepaid <= 0 || $contract->final_total === null) {
            return true;
        }

        $parts = [
            'period_rent' => (int) ($contract->period_rent ?? 0),
            'discount' => (int) $contract->discount,
            'excess_km_fee' => (int) $contract->excess_km_amount,
            'damage_fee' => (int) $contract->damage_fee,
            'operating_insurance_fee' => (int) ($contract->frozen_operating_insurance_fee ?? 0),
            'other_fees' => (int) $contract->other_fees,
            'delivery_service_fee' => (int) ($contract->delivery_service_fee ?? 0),
        ];
        $withPrepaid = (int) round($this->pricing->finalTotal($parts + ['prepaid_excess_km_fee' => $prepaid]));
        $withoutPrepaid = (int) round($this->pricing->finalTotal($parts + ['prepaid_excess_km_fee' => 0]));
        $final = (int) $contract->final_total;

        return ! ($final === $withoutPrepaid && $final !== $withPrepaid);
    }

    /**
     * تحديث التزام ثمن العربية على عقد قيد المراجعة أو معتمد فقط (نص حر متجمّد على العقد).
     *
     * @param  array{include_vehicle_value_obligation?: bool, vehicle_value_text?: string|null}  $data
     */
    public function updateVehicleValueObligation(Contract $contract, array $data, ?int $userId = null): Contract
    {
        if (! in_array($contract->status, ['pending', 'approved'], true)) {
            throw new DomainException('يمكن تعديل التزام ثمن العربية فقط قبل التسليم.');
        }

        return DB::transaction(function () use ($contract, $data, $userId) {
            /** @var Contract $locked */
            $locked = Contract::query()->whereKey($contract->id)->lockForUpdate()->firstOrFail();
            if (! in_array($locked->status, ['pending', 'approved'], true)) {
                throw new DomainException('يمكن تعديل التزام ثمن العربية فقط قبل التسليم.');
            }

            [$include, $text] = $this->normalizeVehicleValueObligation([
                'include_vehicle_value_obligation' => array_key_exists('include_vehicle_value_obligation', $data)
                    ? $data['include_vehicle_value_obligation']
                    : $locked->include_vehicle_value_obligation,
                'vehicle_value_text' => array_key_exists('vehicle_value_text', $data)
                    ? $data['vehicle_value_text']
                    : $locked->frozen_vehicle_value_text,
            ]);

            $before = [
                'include_vehicle_value_obligation' => (bool) $locked->include_vehicle_value_obligation,
                'frozen_vehicle_value_text' => $locked->frozen_vehicle_value_text,
            ];
            $locked->fill([
                'include_vehicle_value_obligation' => $include,
                'frozen_vehicle_value_text' => $text,
            ])->save();

            AuditLog::query()->create([
                'user_id' => $userId,
                'action' => 'vehicle_value_obligation_updated',
                'record_type' => Contract::class,
                'record_id' => $locked->id,
                'before' => $before,
                'after' => [
                    'include_vehicle_value_obligation' => $include,
                    'frozen_vehicle_value_text' => $text,
                ],
            ]);

            return $locked->fresh(['customer', 'vehicle', 'deposit']);
        });
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{0: bool, 1: string|null}
     */
    private function normalizeVehicleValueObligation(array $data): array
    {
        $include = filter_var($data['include_vehicle_value_obligation'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $text = trim((string) ($data['vehicle_value_text'] ?? ''));
        if (! $include) {
            return [false, null];
        }
        if ($text === '') {
            throw new DomainException('اكتب نص ثمن العربية عند تفعيل الالتزام.');
        }
        if (mb_strlen($text) > 500) {
            throw new DomainException('نص ثمن العربية أطول من الحد المسموح (500 حرف).');
        }

        return [true, $text];
    }

    /**
     * @param  array<string, mixed>  $inspection
     */
    public function activateOnHandover(Contract $contract, int $odometerOut, ?int $userId = null, array $inspection = []): Contract
    {
        if (! in_array($contract->status, ['approved', 'pending'], true)) {
            throw new DomainException('التسليم يتطلب عقداً بموافقة الإدارة أو قيد المراجعة وقابلاً للتفعيل.');
        }

        if ($contract->status === 'pending') {
            $contract = $this->approve($contract, $userId);
        }

        return DB::transaction(function () use ($contract, $odometerOut, $userId, $inspection) {
            /** @var Contract $locked */
            $locked = Contract::query()->whereKey($contract->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== 'approved') {
                throw new DomainException('التسليم يتطلب عقداً بموافقة الإدارة.');
            }

            /** @var Vehicle $vehicle */
            $vehicle = Vehicle::query()->whereKey($locked->vehicle_id)->lockForUpdate()->firstOrFail();
            $this->assertOwnerAgreementCoversRental($vehicle, $locked->planned_ends_at);

            $sourceId = $locked->extended_from_contract_id !== null
                ? (int) $locked->extended_from_contract_id
                : null;

            // تمديد متلاصق: اقفل العقد المصدر تلقائياً عند تسليم عقد التمديد (عداد الخروج = عداد عودة المصدر).
            if ($sourceId) {
                /** @var Contract|null $source */
                $source = Contract::query()->whereKey($sourceId)->lockForUpdate()->first();
                if ($source && $source->status === 'active') {
                    $returnedAt = $locked->starts_at && $locked->starts_at->lte(now())
                        ? $locked->starts_at
                        : now();
                    $this->completeOnReturn(
                        $source,
                        $odometerOut,
                        $returnedAt,
                        $userId,
                        0,
                        ['notes' => 'إقفال تلقائي عند تسليم عقد التمديد '.$locked->number],
                    );
                    $vehicle->refresh();
                }
            }

            $otherActive = Contract::query()
                ->where('vehicle_id', $locked->vehicle_id)
                ->where('status', 'active')
                ->where('id', '!=', $locked->id)
                ->when($sourceId, fn ($q) => $q->where('id', '!=', $sourceId))
                ->lockForUpdate()
                ->exists();
            if ($otherActive) {
                throw new DomainException('لا يمكن التسليم: توجد حيازة نشطة أخرى على نفس العربية.');
            }

            $handoverAt = now();
            $startsFromHandover = $sourceId === null
                && $this->dayBasisFor($locked) === ContractPricingService::DAY_BASIS_HANDOVER_24H;

            if ($startsFromHandover) {
                $handoverDays = max(1, (int) ($locked->approved_days ?: $locked->booked_days ?: 1));
                $handoverEnd = $handoverAt->copy()->addDays($handoverDays);
                $this->assertOwnerAgreementCoversRental($vehicle, $handoverEnd);
                try {
                    $this->assertNoOverlap(
                        (int) $locked->vehicle_id,
                        $handoverAt,
                        $handoverEnd,
                        $locked->id,
                    );
                } catch (DomainException $e) {
                    throw new DomainException(
                        'لا يمكن التسليم الآن: المدة تُحسب من لحظة التسليم وتنتهي '.$handoverEnd->format('d/m/Y H:i').' وتتعارض مع حجز آخر. '.$e->getMessage()
                    );
                }
                $locked->scheduled_starts_at = $locked->scheduled_starts_at ?? $locked->starts_at;
                $locked->starts_at = $handoverAt;
                $locked->planned_ends_at = $handoverEnd;
            } else {
                $this->assertNoOverlap(
                    (int) $locked->vehicle_id,
                    $locked->starts_at,
                    $locked->planned_ends_at,
                    $locked->id,
                    $sourceId,
                );
                if ($locked->starts_at && $handoverAt->lt($locked->starts_at)) {
                    $locked->starts_at = $handoverAt;
                }
            }

            if ($odometerOut < (int) $vehicle->odometer) {
                throw new DomainException('عداد الخروج أقل من عداد العربية المسجّل.');
            }

            $accessories = $inspection['accessories'] ?? [];
            if ($accessories === [] && is_array($locked->accessories_json)) {
                $accessories = collect($locked->accessories_json)->map(fn ($a) => [
                    'name' => $a['name'] ?? 'مستلزم',
                    'expected_qty' => (int) ($a['qty'] ?? 1),
                    'actual_qty' => (int) ($a['qty'] ?? 1),
                    'ok' => true,
                    'accessory_id' => $a['id'] ?? null,
                ])->all();
            }

            $this->inspections->record($locked->id, [
                'type' => 'handover',
                'odometer' => $odometerOut,
                'notes' => $inspection['notes'] ?? null,
                'signature_data' => $inspection['signature_data'] ?? null,
                'accessories' => $accessories,
                'damages' => $inspection['damages'] ?? [],
            ], $userId);

            $locked->fill([
                'status' => 'active',
                'odometer_out' => $odometerOut,
            ])->save();

            $vehicle->update(['odometer' => $odometerOut]);

            $paymentAmount = (int) ($inspection['payment_amount'] ?? 0);
            if ($paymentAmount > 0) {
                $this->accounting->recordPayment([
                    'amount' => $paymentAmount,
                    'method' => $inspection['payment_method'] ?? 'cash',
                    'direction' => 'in',
                    'reference' => $inspection['payment_reference'] ?? ('HO-'.$locked->number),
                    'link_type' => 'contract',
                    'link_id' => $locked->id,
                    'notes' => 'دفعة عند التسليم'.($paymentAmount > 0 ? ' (جزئية أو كاملة)' : ''),
                    'balance_due_on' => $inspection['balance_due_on'] ?? null,
                ], $userId);

                AuditLog::query()->create([
                    'user_id' => $userId,
                    'action' => 'payment_recorded',
                    'record_type' => Contract::class,
                    'record_id' => $locked->id,
                    'after' => [
                        'number' => $locked->number,
                        'amount' => $paymentAmount,
                        'method' => $inspection['payment_method'] ?? 'cash',
                    ],
                ]);
            }

            AuditLog::query()->create([
                'user_id' => $userId,
                'action' => 'handover',
                'record_type' => Contract::class,
                'record_id' => $locked->id,
                'after' => [
                    'number' => $locked->number,
                    'status' => 'active',
                    'odometer_out' => $odometerOut,
                    'plate' => $vehicle->plate,
                    'handover_at' => $handoverAt->toIso8601String(),
                    'planned_ends_at' => $locked->planned_ends_at?->toIso8601String(),
                ],
            ]);

            // إثبات حصة كل شهر خدمة من الإيجار فوراً (حتى الشهور اللاحقة مثل ديسمبر من عقد يبدأ في نوفمبر).
            $this->accounting->realignContractRentRecognition($locked->fresh(), $userId, false);

            $this->notifyLifecycle(
                'تم تسليم عربية',
                "العقد {$locked->number} أصبح نشطاً بعد التسليم.",
                $locked,
                $userId,
            );

            return $locked->fresh(['customer', 'vehicle', 'deposit', 'inspections.damages', 'salesUser:id,name']);
        });
    }

    /**
     * @param  array<string, mixed>  $inspection
     */
    public function completeOnReturn(
        Contract $contract,
        int $odometerIn,
        ?\DateTimeInterface $returnedAt = null,
        ?int $userId = null,
        int $damageFee = 0,
        array $inspection = [],
        ?int $excessKmAmountOverride = null,
        ?int $lateFeeOverride = null,
        ?int $periodRentAmountOverride = null,
        bool $remainingCollected = false,
        ?string $remainingMethod = null,
        ?string $balanceDueOn = null,
        string $surplusAction = 'credit',
        ?string $surplusMethod = null,
    ): Contract {
        return DB::transaction(function () use ($contract, $odometerIn, $returnedAt, $userId, $damageFee, $inspection, $excessKmAmountOverride, $lateFeeOverride, $periodRentAmountOverride, $remainingCollected, $remainingMethod, $balanceDueOn, $surplusAction, $surplusMethod) {
            /** @var Contract $locked */
            $locked = Contract::query()->whereKey($contract->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== 'active') {
                throw new DomainException('الاستلام يتطلب عقداً نشطاً.');
            }
            if ($odometerIn < (int) $locked->odometer_out) {
                throw new DomainException('عداد العودة أقل من عداد الخروج.');
            }

            $previousApprovedDays = (int) ($locked->approved_days ?: $locked->booked_days ?: 0);
            $previousPeriodRent = $this->ledgerMath->livePeriodRent($locked);
            $previousTotal = $this->ledgerMath->chargeTotal($locked);

            Vehicle::query()->whereKey($locked->vehicle_id)->lockForUpdate()->firstOrFail();

            $this->inspections->record($locked->id, [
                'type' => 'return',
                'odometer' => $odometerIn,
                'notes' => $inspection['notes'] ?? null,
                'signature_data' => $inspection['signature_data'] ?? null,
                'accessories' => $inspection['accessories'] ?? [],
                'damages' => $inspection['damages'] ?? [],
                'damage_fee' => $damageFee,
            ], $userId);

            $threshold = $this->fractionDayThreshold();
            $dayBasis = $this->dayBasisFor($locked);
            $end = $returnedAt ?? now();
            if ($locked->starts_at && $end < $locked->starts_at) {
                throw new DomainException('تاريخ ووقت الاستلام لا يمكن أن يسبق بداية العقد.');
            }
            $plannedEnd = $locked->planned_ends_at;
            $minDays = (int) ($locked->frozen_min_days ?? $locked->min_days ?? 0);
            $lateFeeAmount = 0;
            $lateFeeApplied = false;

            if ($dayBasis === ContractPricingService::DAY_BASIS_HANDOVER_24H) {
                // مدة من لحظة التسليم: كل ٢٤ ساعة يوم. التأخير لا يزيد أيام الإيجار تلقائياً.
                $bookedDays = max(1, (int) ($locked->approved_days ?: $locked->booked_days ?: 1));
                $lateDays = 0;
                if ($end > $plannedEnd) {
                    $days = $bookedDays;
                    $lateDays = $this->pricing->countStartedDays($plannedEnd, $end);
                    // رسوم التأخير اختيارية: لا تُفرض تلقائياً (ساعات قليلة ≠ يوم كامل يُحاسب وحده).
                    $lateFeeAmount = $lateFeeOverride !== null ? max(0, $lateFeeOverride) : 0;
                    $lateFeeApplied = true;
                } else {
                    $days = min($bookedDays, max(1, $this->pricing->countStartedDays($locked->starts_at, $end)));
                }
            } else {
                $lateDays = 0;
                if ($end > $plannedEnd) {
                    // بلا تمديد تلقائي لأيام الإيجار عند التأخير — نحسب حتى النهاية المخططة فقط.
                    $days = $this->pricing->countRentalDays($locked->starts_at, $plannedEnd, $threshold, $dayBasis);
                    $lateDays = $this->pricing->countLateDays($plannedEnd, $end, $threshold, $dayBasis);
                    $lateFeeAmount = $lateFeeOverride !== null ? max(0, $lateFeeOverride) : 0;
                    $lateFeeApplied = true;
                } else {
                    $days = $this->pricing->countRentalDays($locked->starts_at, $end, $threshold, $dayBasis);
                }
            }
            $billableDays = max($days, $minDays);

            $rentBasis = $this->pricing->resolveRentBasisFromDays($billableDays);
            $periodRent = $this->pricing->periodRent(
                $billableDays,
                $rentBasis,
                (int) $locked->frozen_daily_rate,
                $locked->frozen_half_monthly_rate !== null ? (int) $locked->frozen_half_monthly_rate : null,
                $locked->frozen_monthly_rate !== null ? (int) $locked->frozen_monthly_rate : null,
            );
            $calculatedPeriodRent = $periodRent;
            // «إيجار المدة النهائي» يدوي عند الإرسال لأي أساس عدّ — وإلا يبقى المحسوب من أيام الحجز/الاستخدام بلا أيام تأخير.
            if ($periodRentAmountOverride !== null) {
                $periodRent = max(0, $periodRentAmountOverride);
            }
            $locked->rent_basis = $rentBasis;
            $allowed = $this->pricing->allowedKilometers((int) $locked->frozen_daily_km_allowance, $billableDays);
            $driven = $this->accumulatedDrivenKm($locked, $odometerIn);
            $excess = max(0, $driven - $allowed);
            $prepaidKm = (int) ($locked->prepaid_excess_km ?? 0);
            $prepaidAmount = (int) ($locked->prepaid_excess_km_amount ?? 0);
            $rate = (int) $locked->frozen_excess_km_rate;
            // Additional billable km beyond the prepaid package; unused prepaid is not refunded.
            $billableExtraKm = $this->pricing->billableExcessKilometers($excess, $prepaidKm);
            $calculatedExcessAmount = $billableExtraKm * $rate;
            // إن أُرسل مبلغ يدوي فهو إجمالي رسوم زيادة الكيلومترات ولا تُضاف إليه الباقة مرة ثانية.
            $hasManualExcessTotal = $excessKmAmountOverride !== null;
            $excessAmount = $hasManualExcessTotal
                ? max(0, $excessKmAmountOverride ?? 0)
                : $calculatedExcessAmount;
            $prepaidAmountForFinal = $hasManualExcessTotal ? 0 : $prepaidAmount;

            $final = $this->pricing->finalTotal([
                'period_rent' => $periodRent,
                'discount' => (int) $locked->discount,
                'prepaid_excess_km_fee' => $prepaidAmountForFinal,
                'excess_km_fee' => $excessAmount,
                'damage_fee' => $damageFee,
                'operating_insurance_fee' => (int) ($locked->frozen_operating_insurance_fee ?? 0),
                'other_fees' => (int) $locked->other_fees + $lateFeeAmount,
                'delivery_service_fee' => (int) ($locked->delivery_service_fee ?? 0),
            ]);
            $finalInt = (int) round($final);
            if ($finalInt < 0) {
                throw new DomainException('الخصم أكبر من إجمالي العقد.');
            }

            if ($lateFeeApplied) {
                // رسوم التأخير اختيارية؛ تُثبَّت ضمن رسوم أخرى (حساب 4300) فقط عند مبلغ > 0.
                $locked->late_fee_amount = $lateFeeAmount;
                if ($lateFeeAmount > 0) {
                    $note = 'رسوم تأخير '.$lateDays.' يوم';
                    $existingNote = trim((string) ($locked->other_fees_description ?? ''));
                    $locked->other_fees = (int) $locked->other_fees + $lateFeeAmount;
                    $locked->other_fees_description = $existingNote === '' ? $note : $existingNote.' · '.$note;
                }
            }

            $locked->fill([
                'status' => 'completed',
                'actual_ends_at' => $end,
                'approved_days' => $billableDays,
                'tagged_late_days' => $lateDays,
                'odometer_in' => $odometerIn,
                'allowed_km' => $allowed,
                'excess_km' => $excess,
                'excess_km_amount' => $excessAmount,
                'period_rent' => $periodRent,
                'damage_fee' => $damageFee,
                'final_total' => $finalInt,
                'total_locked_at' => now(),
            ])->save();

            Vehicle::query()->whereKey($locked->vehicle_id)->update(['odometer' => $odometerIn]);

            // لا تُلغى عقود التمديد المرتبطة — الاستلام المبكر/العادي يحرّر العربية ويُبقي التمديد للموافقة/التسليم.

            $closeContract = $locked->fresh();
            if ($hasManualExcessTotal) {
                $closeContract->setAttribute('prepaid_excess_km_amount', 0);
            }
            $this->accounting->postContractClose($closeContract, $userId);

            $paidIn = (int) Payment::query()
                ->where('link_type', 'contract')
                ->where('link_id', $locked->id)
                ->where('direction', 'in')
                ->sum('amount');
            $paidOut = (int) Payment::query()
                ->where('link_type', 'contract')
                ->where('link_id', $locked->id)
                ->where('direction', 'out')
                ->sum('amount');
            $netPaid = max(0, $paidIn - $paidOut);

            // فائض الدفع عند تخفيض الإجمالي (مبكر/متأخر بعد تعديل الإيجار أو الرسوم): رد فوري أو رصيد دائن.
            $isEarlyReturn = $end < $plannedEnd;
            $surplus = max(0, $netPaid - $finalInt);
            $appliedSurplusAction = null;
            if ($surplus > 0) {
                if ($surplusAction === 'refund') {
                    $appliedSurplusAction = 'refund';
                    $this->accounting->recordPayment([
                        'amount' => $surplus,
                        'method' => $surplusMethod ?: 'cash',
                        'direction' => 'out',
                        'link_type' => 'contract',
                        'link_id' => $locked->id,
                        'reference' => 'REF-'.$locked->number,
                        'notes' => 'رد فائض إنهاء مبكر للعقد '.$locked->number,
                    ], $userId);
                } else {
                    $appliedSurplusAction = 'credit';
                    $customer = Customer::query()->findOrFail($locked->customer_id);
                    $this->credits->credit($customer, $surplus, [
                        'reason' => 'early_termination',
                        'contract_id' => $locked->id,
                        'notes' => 'فائض إنهاء مبكر للعقد '.$locked->number,
                    ], $userId);
                }
            }

            // المتبقي على العميل عند الإقفال: المشغّل يقرّر صراحةً إن استلمه فعلاً أو يظل مؤجلاً بتاريخ تحصيل.
            $owedAtClose = max(0, $finalInt - $netPaid);
            if ($owedAtClose > 0) {
                if ($remainingCollected) {
                    $this->accounting->recordPayment([
                        'amount' => $owedAtClose,
                        'method' => $remainingMethod ?: 'cash',
                        'direction' => 'in',
                        'link_type' => 'contract',
                        'link_id' => $locked->id,
                        'reference' => 'RCT-'.$locked->number,
                        'notes' => 'تحصيل المتبقي عند استلام العربية',
                    ], $userId);
                } elseif (! empty($balanceDueOn)) {
                    Contract::query()->whereKey($locked->id)->update([
                        'balance_due_on' => Carbon::parse((string) $balanceDueOn)->toDateString(),
                    ]);
                }
            }

            AuditLog::query()->create([
                'user_id' => $userId,
                'action' => 'completed',
                'record_type' => Contract::class,
                'record_id' => $locked->id,
                'before' => [
                    'approved_days' => $previousApprovedDays,
                    'period_rent' => $previousPeriodRent,
                    'total' => $previousTotal,
                ],
                'after' => [
                    'approved_days' => $billableDays,
                    'tagged_late_days' => $lateDays,
                    'period_rent' => $periodRent,
                    'final_total' => $locked->final_total,
                    'is_early_return' => $isEarlyReturn,
                    'paid_at_close' => $netPaid,
                    'remaining_at_close' => $owedAtClose,
                    'remaining_collected' => $remainingCollected,
                    'surplus' => $surplus,
                    'surplus_action' => $appliedSurplusAction,
                    'manual_overrides' => array_filter([
                        'period_rent' => $periodRentAmountOverride !== null && $periodRent !== $calculatedPeriodRent
                            ? ['calculated' => $calculatedPeriodRent, 'applied' => $periodRent] : null,
                        'excess_km_total' => $hasManualExcessTotal && $excessAmount !== $calculatedExcessAmount + $prepaidAmount
                            ? ['calculated' => $calculatedExcessAmount + $prepaidAmount, 'applied' => $excessAmount] : null,
                        'late_fee' => $lateFeeAmount > 0 ? ['calculated' => 0, 'applied' => $lateFeeAmount] : null,
                    ]),
                ],
            ]);

            $this->notifyLifecycle(
                'تم استلام عربية',
                "العقد {$locked->number} أُقفل. الإجمالي: {$locked->final_total} ج.م.",
                $locked,
                $userId,
            );

            return $locked->fresh(['customer', 'vehicle', 'deposit', 'inspections.damages', 'vehicleSwaps']);
        });
    }

    /**
     * تصحيح عداد العودة و/أو رسوم كم الزيادة بعد إقفال العقد (غلط إدخال شائع).
     * يحدّث الصف التشغيلي ويقيد فرقاً محاسبياً على 4100 بلا إعادة كتابة قيد الإقفال.
     *
     * @param  array{odometer_in?: int, excess_km_amount?: int, notes?: string, surplus_action?: string, surplus_payment_method?: string}  $data
     */
    public function correctCompletedReturn(Contract $contract, array $data, ?int $userId = null): Contract
    {
        return DB::transaction(function () use ($contract, $data, $userId) {
            /** @var Contract $locked */
            $locked = Contract::query()->whereKey($contract->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== 'completed') {
                throw new DomainException('تصحيح الاستلام متاح للعقود المكتملة فقط.');
            }

            $oldOdo = (int) ($locked->odometer_in ?? 0);
            $oldExcessAmount = (int) ($locked->excess_km_amount ?? 0);
            $oldExcessKm = (int) ($locked->excess_km ?? 0);
            $oldFinal = (int) ($locked->final_total ?? 0);

            $odometerIn = array_key_exists('odometer_in', $data)
                ? (int) $data['odometer_in']
                : $oldOdo;
            if ($odometerIn < (int) $locked->odometer_out) {
                throw new DomainException('عداد العودة أقل من عداد الخروج.');
            }

            $billableDays = max(1, (int) ($locked->approved_days ?? 1));
            $allowed = $this->pricing->allowedKilometers((int) $locked->frozen_daily_km_allowance, $billableDays);
            $driven = $this->accumulatedDrivenKm($locked, $odometerIn);
            $excess = max(0, $driven - $allowed);
            $prepaidKm = (int) ($locked->prepaid_excess_km ?? 0);
            $prepaidAmount = (int) ($locked->prepaid_excess_km_amount ?? 0);
            $rate = (int) $locked->frozen_excess_km_rate;
            $billableExtraKm = $this->pricing->billableExcessKilometers($excess, $prepaidKm);
            $calculatedExcessAmount = $billableExtraKm * $rate;

            $hasManualExcessTotal = array_key_exists('excess_km_amount', $data);
            $excessAmount = $hasManualExcessTotal
                ? max(0, (int) $data['excess_km_amount'])
                : $calculatedExcessAmount;

            $priorManualTotalFinal = $this->pricing->finalTotal([
                'period_rent' => (int) ($locked->period_rent ?? 0),
                'discount' => (int) $locked->discount,
                'prepaid_excess_km_fee' => 0,
                'excess_km_fee' => $oldExcessAmount,
                'damage_fee' => (int) ($locked->damage_fee ?? 0),
                'operating_insurance_fee' => (int) ($locked->frozen_operating_insurance_fee ?? 0),
                'other_fees' => (int) $locked->other_fees,
                'delivery_service_fee' => (int) ($locked->delivery_service_fee ?? 0),
            ]);
            $priorWasManualTotal = (int) round($priorManualTotalFinal) === $oldFinal;
            if ($priorWasManualTotal && $prepaidAmount > 0 && ! $hasManualExcessTotal) {
                throw new DomainException(
                    'أُقفل هذا العقد بإجمالي كيلومترات زيادة يدوي — أدخل المبلغ الجديد صراحةً (excess_km_amount) حتى لا تُضاف الباقة المدفوعة مقدماً مرة ثانية.'
                );
            }
            $previousExcessRevenue = $priorWasManualTotal
                ? $oldExcessAmount
                : $prepaidAmount + $oldExcessAmount;
            $newExcessRevenue = $hasManualExcessTotal
                ? $excessAmount
                : $prepaidAmount + $excessAmount;
            $prepaidAmountForFinal = $hasManualExcessTotal ? 0 : $prepaidAmount;

            $final = $this->pricing->finalTotal([
                'period_rent' => (int) ($locked->period_rent ?? 0),
                'discount' => (int) $locked->discount,
                'prepaid_excess_km_fee' => $prepaidAmountForFinal,
                'excess_km_fee' => $excessAmount,
                'damage_fee' => (int) ($locked->damage_fee ?? 0),
                'operating_insurance_fee' => (int) ($locked->frozen_operating_insurance_fee ?? 0),
                'other_fees' => (int) $locked->other_fees,
                'delivery_service_fee' => (int) ($locked->delivery_service_fee ?? 0),
            ]);
            $finalInt = (int) round($final);
            if ($finalInt < 0) {
                throw new DomainException('الخصم أكبر من إجمالي العقد.');
            }

            $locked->fill([
                'odometer_in' => $odometerIn,
                'allowed_km' => $allowed,
                'excess_km' => $excess,
                'excess_km_amount' => $excessAmount,
                'final_total' => $finalInt,
            ])->save();

            Inspection::query()
                ->where('contract_id', $locked->id)
                ->where('type', 'return')
                ->orderByDesc('id')
                ->limit(1)
                ->update(['odometer' => $odometerIn]);

            $vehicle = Vehicle::query()->whereKey($locked->vehicle_id)->lockForUpdate()->first();
            if ($vehicle && (int) $vehicle->odometer === $oldOdo) {
                $vehicle->update(['odometer' => $odometerIn]);
            }

            $this->accounting->postContractCloseExcessAdjustment(
                $locked->fresh(),
                $previousExcessRevenue,
                $newExcessRevenue,
                $userId,
            );

            // فائض ناتج عن تخفيض الإجمالي: يُسوّى صراحةً (رصيد دائن أو رد) إن طُلب، وإلا يُسجَّل غير مُسوّى في الـaudit.
            $settlement = $this->settleCorrectionSurplus($locked->fresh(), $data, $userId);

            AuditLog::query()->create([
                'user_id' => $userId,
                'action' => 'return_corrected',
                'record_type' => Contract::class,
                'record_id' => $locked->id,
                'before' => [
                    'number' => $locked->number,
                    'odometer_in' => $oldOdo,
                    'excess_km' => $oldExcessKm,
                    'excess_km_amount' => $oldExcessAmount,
                    'final_total' => $oldFinal,
                ],
                'after' => [
                    'number' => $locked->number,
                    'odometer_in' => $odometerIn,
                    'excess_km' => $excess,
                    'excess_km_amount' => $excessAmount,
                    'final_total' => $finalInt,
                    'calculated_excess_km_amount' => $calculatedExcessAmount,
                    'notes' => $data['notes'] ?? null,
                    'ledger_after' => $this->ledgerMath->forContract($locked->fresh()),
                    'surplus_settlement' => $settlement,
                ],
            ]);

            return $locked->fresh(['customer', 'vehicle', 'deposit', 'inspections.damages', 'vehicleSwaps']);
        });
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{unsettled_surplus:int,action:?string,settled:int}
     */
    private function settleCorrectionSurplus(Contract $contract, array $data, ?int $userId): array
    {
        $ledger = $this->ledgerMath->forContract($contract);
        $credited = (int) CustomerCreditMovement::query()
            ->where('contract_id', $contract->id)->where('direction', 'credit')->sum('amount');
        $refundedFromCredit = (int) CustomerCreditMovement::query()
            ->where('contract_id', $contract->id)->where('direction', 'debit')->where('reason', 'refund')->sum('amount');
        $unsettled = max(0, (int) $ledger['surplus'] - max(0, $credited - $refundedFromCredit));
        $action = $data['surplus_action'] ?? null;
        if ($unsettled < 1 || $action === null) {
            return ['unsettled_surplus' => $unsettled, 'action' => null, 'settled' => 0];
        }

        if ($action === 'refund') {
            $this->accounting->recordPayment([
                'amount' => $unsettled,
                'method' => $data['surplus_payment_method'] ?? 'cash',
                'direction' => 'out',
                'link_type' => 'contract',
                'link_id' => $contract->id,
                'reference' => 'REF-COR-'.$contract->number,
                'notes' => 'رد فائض بعد تصحيح استلام العقد '.$contract->number,
            ], $userId);
        } else {
            $this->credits->credit(Customer::query()->findOrFail($contract->customer_id), $unsettled, [
                'reason' => 'return_correction',
                'contract_id' => $contract->id,
                'notes' => 'فائض بعد تصحيح استلام العقد '.$contract->number,
            ], $userId);
        }

        return ['unsettled_surplus' => 0, 'action' => (string) $action, 'settled' => $unsettled];
    }

    public function cancel(Contract $contract, string $reason, ?int $userId = null): Contract
    {
        if ($contract->status === 'cancelled') {
            throw new DomainException('العقد ملغي مسبقاً.');
        }
        if (trim($reason) === '') {
            throw new DomainException('سبب الإلغاء إلزامي.');
        }

        return DB::transaction(function () use ($contract, $reason, $userId) {
            /** @var Contract $locked */
            $locked = Contract::query()->whereKey($contract->id)->lockForUpdate()->firstOrFail();
            if ($locked->status === 'cancelled') {
                throw new DomainException('العقد ملغي مسبقاً.');
            }
            if (! in_array($locked->status, ['pending', 'approved'], true)) {
                throw new DomainException('بعد التسليم يُستخدم إنهاء مبكر أو استلام — لا إلغاء.');
            }

            $locked->fill([
                'status' => 'cancelled',
                'cancel_reason' => $reason,
            ])->save();
            $contract = $locked;

            $deposit = $contract->deposit;
            if ($deposit && in_array($deposit->status, ['received', 'partial'], true)) {
                $this->returnDeposit($deposit, 'cash', 'CXL-'.$contract->number, $userId);
            }

            Payment::query()
                ->where('link_type', 'contract')
                ->where('link_id', $contract->id)
                ->where('direction', 'in')
                ->get()
                ->each(function (Payment $payment) use ($userId, $contract) {
                    $refundRef = 'REFUND-'.$payment->id;
                    $already = Payment::query()
                        ->where('reference', $refundRef)
                        ->where('direction', 'out')
                        ->exists();
                    if ($already) {
                        return;
                    }
                    $this->accounting->recordPayment([
                        'amount' => $payment->amount,
                        'method' => $payment->method,
                        'direction' => 'out',
                        'reference' => 'REFUND-'.$payment->id,
                        'link_type' => $payment->link_type,
                        'link_id' => $payment->link_id,
                        'notes' => 'رد عند إلغاء العقد قبل التسليم',
                    ], $userId);

                    // رصيد دائن طُبِّق على العقد (مذكرة بلا نقد) يعود لرصيد العميل عند الإلغاء.
                    if (app(PaymentMethodNormalizer::class)->canonical((string) $payment->method) === 'credit') {
                        $this->credits->credit(
                            Customer::query()->findOrFail($contract->customer_id),
                            (int) $payment->amount,
                            [
                                'reason' => 'cancel_credit_restore',
                                'contract_id' => $contract->id,
                                'payment_id' => $payment->id,
                                'notes' => 'استرجاع رصيد دائن مُطبَّق على عقد ملغي '.$contract->number,
                            ],
                            $userId,
                        );
                    }
                });

            $this->notifyLifecycle(
                'تم إلغاء عقد',
                "العقد {$contract->number} أُلغي. السبب: {$reason}",
                $contract,
                $userId,
            );

            AuditLog::query()->create([
                'user_id' => $userId,
                'action' => 'cancelled',
                'record_type' => Contract::class,
                'record_id' => $contract->id,
                'after' => ['status' => 'cancelled', 'reason' => $reason],
            ]);

            return $contract->fresh(['customer', 'vehicle', 'deposit']);
        });
    }

    /**
     * ن٫١٨: تمديد داخل نفس العقد (معتمد أو نشط) — يطيل planned_ends_at فقط.
     * period_rent = إيجار **مدة التمديد فقط**؛ إيجار المدة السابقة يبقى ويُجمع عليه ثم يُعكس الإجمالي على frozen_*.
     *
     * @param  array{planned_ends_at?: string, extension_days?: int, period_rent: int|string, payment_amount?: int|string|null, payment_method?: string|null, balance_due_on?: string|null, starts_at?: string}  $data
     */
    public function extend(Contract $source, array $data, ?int $userId = null): Contract
    {
        if (! in_array($source->status, ['approved', 'active'], true)) {
            throw new DomainException('التمديد متاح للعقد المعتمد أو النشط فقط.');
        }

        return DB::transaction(function () use ($source, $data, $userId) {
            /** @var Contract $locked */
            $locked = Contract::query()->whereKey($source->id)->lockForUpdate()->firstOrFail();
            if (! in_array($locked->status, ['approved', 'active'], true)) {
                throw new DomainException('التمديد متاح للعقد المعتمد أو النشط فقط.');
            }

            $currentEnd = Carbon::parse($locked->planned_ends_at);
            $extensionDays = isset($data['extension_days']) ? (int) $data['extension_days'] : 0;
            if (! empty($data['planned_ends_at'])) {
                $newEnd = Carbon::parse($data['planned_ends_at']);
            } elseif ($extensionDays > 0) {
                $newEnd = $currentEnd->copy()->addDays($extensionDays);
            } else {
                throw new DomainException('أدخل مدة التمديد بالأيام أو تاريخ النهاية الجديدة.');
            }
            if ($newEnd <= $currentEnd) {
                throw new DomainException('نهاية التمديد يجب أن تكون بعد النهاية الحالية للعقد.');
            }

            $extensionRent = (int) ($data['period_rent'] ?? 0);
            if ($extensionRent < 1) {
                throw new DomainException('إيجار مدة التمديد مطلوب ويجب أن يكون أكبر من صفر.');
            }

            $extensionPayment = (int) ($data['payment_amount'] ?? 0);
            if ($extensionPayment > $extensionRent) {
                throw new DomainException('المحصّل عند التمديد لا يزيد عن إيجار مدة التمديد.');
            }
            $extensionDueOn = $data['balance_due_on'] ?? null;
            if ($extensionPayment > 0 && $extensionPayment < $extensionRent && empty($extensionDueOn)) {
                throw new DomainException('حدد تاريخ تحصيل باقي مبلغ التمديد.');
            }
            $extensionRemaining = $extensionRent - $extensionPayment;
            $extensionMethod = $extensionPayment > 0
                ? (string) ($data['payment_method'] ?? 'cash')
                : null;

            /** @var Vehicle $vehicle */
            $vehicle = Vehicle::query()->whereKey($locked->vehicle_id)->lockForUpdate()->firstOrFail();
            $this->assertOwnerAgreementCoversRental($vehicle, $newEnd);
            $this->assertNoOverlap(
                (int) $locked->vehicle_id,
                $locked->starts_at,
                $newEnd,
                $locked->id,
            );

            $threshold = $this->fractionDayThreshold();
            $dayBasis = $this->dayBasisFor($locked);
            $previousDays = (int) ($locked->approved_days ?? 0);
            if ($previousDays < 1) {
                $previousDays = $this->pricing->countRentalDays(
                    $locked->starts_at,
                    $currentEnd,
                    $threshold,
                    $dayBasis,
                );
            }
            $newDays = $this->pricing->countRentalDays(
                $locked->starts_at,
                $newEnd,
                $threshold,
                $dayBasis,
            );
            $previousBasis = $locked->rent_basis !== null ? (string) $locked->rent_basis : null;
            $normalizedPreviousBasis = $previousBasis !== null && $previousBasis !== ''
                ? $this->pricing->normalizeRentBasis($previousBasis)
                : $this->pricing->resolveRentBasisFromDays(max(1, $previousDays));
            // ن٫١٨: تثبيت الشريحة إلا إذا المدة المضافة وحدها فترة كاملة أعلى.
            $rentBasis = $this->pricing->resolveRentBasisAfterExtension(
                $previousBasis,
                $previousDays,
                $newDays,
            );

            // إيجار المدة السابقة يبقى كما هو؛ المُدخل = إيجار التمديد فقط.
            $previousRent = $this->pricing->periodRent(
                $previousDays,
                $normalizedPreviousBasis,
                (int) $locked->frozen_daily_rate,
                $locked->frozen_half_monthly_rate !== null ? (int) $locked->frozen_half_monthly_rate : null,
                $locked->frozen_monthly_rate !== null ? (int) $locked->frozen_monthly_rate : null,
            );
            $totalRent = $previousRent + $extensionRent;
            $unitRate = $this->pricing->unitRateFromPeriodRent($newDays, $rentBasis, $totalRent);
            if ($unitRate < 1) {
                throw new DomainException('تعذّر استنتاج سعر الشريحة من إيجار التمديد.');
            }

            $ratePatch = match ($rentBasis) {
                ContractPricingService::BASIS_HALF_MONTHLY => ['frozen_half_monthly_rate' => $unitRate],
                ContractPricingService::BASIS_MONTHLY => ['frozen_monthly_rate' => $unitRate],
                default => ['frozen_daily_rate' => $unitRate],
            };

            $allowedKm = $this->pricing->allowedKilometers(
                (int) $locked->frozen_daily_km_allowance,
                $newDays,
            );

            $addedDays = max(0, $newDays - $previousDays);
            $history = is_array($locked->extension_history) ? $locked->extension_history : [];
            $history[] = [
                'extended_at' => now()->toIso8601String(),
                'previous_planned_ends_at' => $currentEnd->toIso8601String(),
                'planned_ends_at' => $newEnd->toIso8601String(),
                'extension_days' => $addedDays,
                'previous_approved_days' => $previousDays,
                'approved_days' => $newDays,
                'previous_rent_basis' => $previousBasis,
                'rent_basis' => $rentBasis,
                'previous_period_rent' => $previousRent,
                'extension_rent' => $extensionRent,
                'period_rent' => $totalRent,
                'unit_rate' => $unitRate,
                'payment_amount' => $extensionPayment,
                'payment_method' => $extensionMethod,
                'balance_due_on' => $extensionRemaining > 0 ? ($extensionDueOn ?: null) : null,
                'remaining' => $extensionRemaining,
                'by_user_id' => $userId,
            ];

            $locked->fill([
                'planned_ends_at' => $newEnd,
                'approved_days' => $newDays,
                'rent_basis' => $rentBasis,
                'allowed_km' => $allowedKm,
                'extension_history' => $history,
                // قبل الإقفال الإيجار يُحسب حيّاً من الأسعار المجمّدة بعد عكس (قديم + تمديد).
                'period_rent' => null,
                ...$ratePatch,
            ])->save();

            if ($extensionPayment > 0) {
                $this->accounting->recordPayment([
                    'amount' => $extensionPayment,
                    'method' => $extensionMethod ?? 'cash',
                    'direction' => 'in',
                    'reference' => 'EXT-'.$locked->number,
                    'link_type' => 'contract',
                    'link_id' => $locked->id,
                    'notes' => 'دفعة عند تمديد العقد',
                    'balance_due_on' => $extensionRemaining > 0 ? $extensionDueOn : null,
                ], $userId);
            } elseif ($extensionRemaining > 0 && ! empty($extensionDueOn)) {
                $this->syncBalanceDueOn($locked, $extensionDueOn);
            }

            // العقد النشط أثبت إيجاره مسبقاً عند التسليم: يُوازَن فوراً مع التمديد بدل انتظار الكرون اليومي.
            $afterExtension = $locked->fresh();
            if ((string) $afterExtension->status === 'active') {
                $this->accounting->realignContractRentRecognition($afterExtension, $userId);
            }
            // اشتقاق سعر الشريحة بالتقريب قد يفرق جنيهات عن إيجار (سابق + تمديد) — يُسجَّل للتدقيق ولا يُخفى.
            $roundingDrift = $this->ledgerMath->livePeriodRent($afterExtension) - $totalRent;

            AuditLog::query()->create([
                'user_id' => $userId,
                'action' => 'extended',
                'record_type' => Contract::class,
                'record_id' => $locked->id,
                'before' => [
                    'planned_ends_at' => $currentEnd->toIso8601String(),
                    'approved_days' => $previousDays,
                    'rent_basis' => $previousBasis,
                    'period_rent' => $previousRent,
                ],
                'after' => [
                    'planned_ends_at' => $newEnd->toIso8601String(),
                    'approved_days' => $newDays,
                    'rent_basis' => $rentBasis,
                    'extension_rent' => $extensionRent,
                    'period_rent' => $totalRent,
                    'payment_amount' => $extensionPayment,
                    'remaining' => $extensionRemaining,
                    'balance_due_on' => $extensionRemaining > 0 ? ($extensionDueOn ?: null) : null,
                    'allowed_km' => $allowedKm,
                    'rounding_drift' => $roundingDrift,
                    ...$ratePatch,
                ],
            ]);

            $extensionMoney = $extensionPayment > 0
                ? " · محصّل {$extensionPayment}".($extensionRemaining > 0 ? " ومتبقٍ {$extensionRemaining}" : '')
                : ($extensionRemaining > 0 ? " · لم يُحصَّل من مبلغ التمديد {$extensionRent}" : '');
            $this->notifyLifecycle(
                'تم تمديد العقد',
                "العقد {$locked->number}: النهاية أصبحت {$newEnd->format('Y-m-d H:i')} ({$newDays} يوماً) · تمديد {$extensionRent} + سابق {$previousRent}{$extensionMoney}.",
                $locked,
                $userId,
            );

            return $locked->fresh(['customer', 'vehicle', 'deposit']);
        });
    }

    /**
     * Fault swap on the SAME contract (client-approved 3.17): swap vehicle, log segment,
     * put old car in maintenance, keep payments/billing ledger on the original contract id.
     *
     * @param  array{
     *   replacement_vehicle_id: int,
     *   odometer_in: int,
     *   odometer_out: int,
     *   fault_description?: string,
     *   notes?: string,
     *   signature_data?: string
     * }  $data
     */
    public function swapDueToFault(Contract $source, array $data, ?int $userId = null): Contract
    {
        if ($source->status !== 'active') {
            throw new DomainException('التبديل بسبب عطل يتطلب عقداً نشطاً.');
        }

        $replacementId = (int) $data['replacement_vehicle_id'];
        if ($replacementId === (int) $source->vehicle_id) {
            throw new DomainException('العربية البديلة يجب أن تختلف عن العربية الحالية.');
        }

        $odometerIn = (int) $data['odometer_in'];
        $odometerOut = (int) $data['odometer_out'];
        $segmentStart = $this->currentSegmentStartOdometer($source);
        if ($odometerIn < $segmentStart) {
            throw new DomainException('عداد إرجاع العربية القديمة أقل من عداد بداية الحيازة.');
        }

        return DB::transaction(function () use ($source, $data, $userId, $replacementId, $odometerIn, $odometerOut, $segmentStart) {
            $locked = Contract::query()->whereKey($source->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== 'active') {
                throw new DomainException('التبديل بسبب عطل يتطلب عقداً نشطاً.');
            }

            $replacement = Vehicle::query()->whereKey($replacementId)->lockForUpdate()->firstOrFail();

            $this->assertNoOverlap(
                $replacementId,
                now(),
                $locked->planned_ends_at,
                $locked->id,
            );

            $this->assertOwnerAgreementCoversRental($replacement, $locked->planned_ends_at);
            if (! $replacement->is_active) {
                throw new DomainException('العربية البديلة غير نشطة.');
            }
            if (in_array($replacement->manual_status, [
                VehicleAvailabilityService::STATUS_MAINTENANCE,
                VehicleAvailabilityService::STATUS_OUT_OF_SERVICE,
                VehicleAvailabilityService::STATUS_SOLD,
            ], true)) {
                throw new DomainException('العربية البديلة غير متاحة.');
            }
            if ($odometerOut < (int) $replacement->odometer) {
                throw new DomainException('عداد خروج البديلة أقل من عدادها المسجّل.');
            }

            $oldVehicleId = (int) $locked->vehicle_id;

            Vehicle::query()->whereKey($oldVehicleId)->update([
                'odometer' => $odometerIn,
                'manual_status' => VehicleAvailabilityService::STATUS_MAINTENANCE,
            ]);

            $wo = $this->workOrders->open([
                'vehicle_id' => $oldVehicleId,
                'odometer' => $odometerIn,
                'puts_in_maintenance' => true,
                'force_after_resolution' => true,
                'workshop' => 'تبديل بسبب عطل — '.$locked->number,
                'notes' => $data['fault_description'] ?? 'عطل أثناء الإيجار',
                'labor_cost' => 0,
            ], [[
                'description' => 'فحص عطل بعد التبديل من العقد '.$locked->number,
                'part_source' => 'purchase',
                'quantity' => 1,
                'unit_price' => 0,
            ]], $userId);

            ContractVehicleSwap::query()->create([
                'contract_id' => $locked->id,
                'from_vehicle_id' => $oldVehicleId,
                'to_vehicle_id' => $replacementId,
                'segment_start_odometer' => $segmentStart,
                'odometer_in' => $odometerIn,
                'odometer_out' => $odometerOut,
                'reason' => 'عطل',
                'fault_description' => $data['fault_description'] ?? null,
                'work_order_id' => $wo->id,
                'performed_by' => $userId,
                'swapped_at' => now(),
                'notes' => $data['notes'] ?? null,
            ]);

            $locked->fill([
                'vehicle_id' => $replacementId,
                'swap_reason' => 'عطل',
                // Current segment start for the replacement vehicle.
                'odometer_out' => $odometerOut,
                'notes' => trim(($locked->notes ? $locked->notes."\n" : '').'تم تبديل عربية بسبب عطل'),
            ])->save();

            Vehicle::query()->whereKey($replacementId)->update(['odometer' => $odometerOut]);

            // Same-contract swap: unique (contract_id, type) allows one handover — update it
            // for the replacement vehicle instead of inserting a second handover row.
            $handover = Inspection::query()
                ->where('contract_id', $locked->id)
                ->where('type', 'handover')
                ->first();
            if ($handover) {
                $handover->fill([
                    'odometer' => $odometerOut,
                    'notes' => trim(($handover->notes ? $handover->notes."\n" : '').'تسليم البديلة عند التبديل بسبب عطل'),
                    'signature_data' => $data['signature_data'] ?? $handover->signature_data,
                    'accessories_json' => $data['accessories'] ?? $handover->accessories_json ?? [],
                    'inspected_at' => now(),
                    'inspector_id' => $userId ?? $handover->inspector_id,
                ])->save();
            } else {
                $this->inspections->record($locked->id, [
                    'type' => 'handover',
                    'odometer' => $odometerOut,
                    'notes' => 'تسليم البديلة عند التبديل بسبب عطل',
                    'signature_data' => $data['signature_data'] ?? null,
                    'accessories' => $data['accessories'] ?? [],
                    'damages' => $data['damages'] ?? [],
                ], $userId);
            }

            AuditLog::query()->create([
                'user_id' => $userId,
                'action' => 'swapped',
                'record_type' => Contract::class,
                'record_id' => $locked->id,
                'after' => [
                    'from_vehicle_id' => $oldVehicleId,
                    'to_vehicle_id' => $replacementId,
                    'odometer_in' => $odometerIn,
                    'odometer_out' => $odometerOut,
                    'same_contract' => true,
                ],
            ]);

            return $locked->fresh(['customer', 'vehicle', 'deposit', 'vehicleSwaps', 'inspections.damages']);
        });
    }

    private function currentSegmentStartOdometer(Contract $contract): int
    {
        $lastSwap = ContractVehicleSwap::query()
            ->where('contract_id', $contract->id)
            ->orderByDesc('id')
            ->first();

        return (int) ($lastSwap?->odometer_out ?? $contract->odometer_out ?? 0);
    }

    private function accumulatedDrivenKm(Contract $contract, int $finalOdometerIn): int
    {
        $swaps = ContractVehicleSwap::query()
            ->where('contract_id', $contract->id)
            ->orderBy('id')
            ->get();

        $driven = 0;
        foreach ($swaps as $swap) {
            $driven += $swap->drivenKm();
        }

        $segmentStart = $this->currentSegmentStartOdometer($contract);
        $driven += max(0, $finalOdometerIn - $segmentStart);

        return $driven;
    }

    /**
     * @param  array{amount?: int, method: string, receipt_number: string, collection_ref?: string}  $data
     */
    public function receiveDeposit(Contract $contract, array $data, ?int $userId = null): Deposit
    {
        return DB::transaction(function () use ($contract, $data) {
            Contract::query()->whereKey($contract->id)->lockForUpdate()->firstOrFail();
            if (Deposit::query()->where('contract_id', $contract->id)->lockForUpdate()->exists()) {
                throw new DomainException('يوجد تأمين نقدي مسجّل لهذا العقد.');
            }

            $agreed = (int) $contract->frozen_agreed_deposit;
            $amount = (int) ($data['amount'] ?? $agreed);
            if ($amount <= 0) {
                throw new DomainException('مبلغ التأمين النقدي غير صالح.');
            }
            if ($agreed > 0 && $amount !== $agreed) {
                throw new DomainException('مبلغ التأمين يجب أن يساوي التأمين المتفق ('.$agreed.').');
            }

            // التأمين النقدي متابعة تشغيلية فقط — بلا دفعة محاسبية وبلا قيد يومية (يُرد لاحقاً فيلغبط الدفتر).
            return Deposit::query()->create([
                'contract_id' => $contract->id,
                'original_amount' => $amount,
                'status' => 'received',
                'received_at' => now(),
                'receipt_number' => $data['receipt_number'],
                'collection_method' => $data['method'],
                'collection_ref' => $data['collection_ref'] ?? null,
                'deductions_total' => 0,
            ]);
        });
    }

    /**
     * @param  array{reason: string, amount: int}  $data
     */
    public function deductDeposit(Deposit $deposit, array $data, int $userId): Deposit
    {
        return DB::transaction(function () use ($deposit, $data, $userId) {
            /** @var Deposit $deposit */
            $deposit = Deposit::query()->whereKey($deposit->id)->lockForUpdate()->firstOrFail();
            if (! in_array($deposit->status, ['received', 'partial'], true)) {
                throw new DomainException('لا يمكن الخصم من هذا التأمين.');
            }
            $amount = (int) $data['amount'];
            $held = $deposit->remaining();
            if ($amount <= 0 || $amount > $held) {
                throw new DomainException('الخصم أكبر من التأمين المحتجز ('.$held.' ج.م).');
            }

            return $this->writeDepositDeduction($deposit, $data, $amount, $userId);
        });
    }

    /**
     * @param  array{reason: string, amount: int}  $data
     */
    private function writeDepositDeduction(Deposit $deposit, array $data, int $amount, int $userId): Deposit
    {
        $contract = Contract::query()->whereKey($deposit->contract_id)->lockForUpdate()->first();
        if ($contract) {
            if (! DepositCurrency::isEgyptianPound($contract->frozen_deposit_currency)) {
                throw new DomainException(
                    'التأمين مكتوب بعملة غير الجنيه ('.$contract->frozen_deposit_currency.') ولا يُخصم من متبقي العقد بالجنيه — حصّل المتبقي نقداً ثم رُدّ التأمين.'
                );
            }
            $remaining = $this->ledgerMath->remainingCollectible($contract);
            if ($amount > $remaining) {
                throw new DomainException(
                    sprintf('خصم التأمين يتجاوز المتبقي على العقد (%d ج.م).', $remaining)
                );
            }
        }

        $deduction = DepositDeduction::query()->create([
            'deposit_id' => $deposit->id,
            'reason' => $data['reason'],
            'amount' => $amount,
            'user_id' => $userId,
            'deducted_at' => now(),
        ]);

        $deposit->deductions_total = (int) $deposit->deductions_total + $amount;
        $deposit->status = $deposit->remaining() === 0 ? 'settled' : 'partial';
        $deposit->save();

        if ($contract) {
            // مذكرة تسوية على العقد فقط (method=deposit بلا قيد payment:*) — التأمين نفسه خارج الحسابات.
            Payment::query()->create([
                'amount' => $amount,
                'paid_at' => now(),
                'method' => 'deposit',
                'direction' => 'in',
                'reference' => 'DEP-DED-'.$deduction->id,
                'link_type' => 'contract',
                'link_id' => $contract->id,
                'user_id' => $userId,
                'notes' => 'تسوية تأمين على العقد '.$contract->number,
            ]);
        }

        return $deposit->fresh('deductions');
    }

    public function returnDeposit(Deposit $deposit, string $method, string $receiptNumber, ?int $userId = null): Deposit
    {
        return DB::transaction(function () use ($deposit, $method, $receiptNumber, $userId) {
            /** @var Deposit $deposit */
            $deposit = Deposit::query()->whereKey($deposit->id)->lockForUpdate()->firstOrFail();

            return $this->writeDepositReturn($deposit, $method, $receiptNumber, $userId);
        });
    }

    private function writeDepositReturn(Deposit $deposit, string $method, string $receiptNumber, ?int $userId): Deposit
    {
        if (! in_array($deposit->status, ['received', 'partial'], true)) {
            throw new DomainException('لا يمكن رد هذا التأمين.');
        }

        $contract = Contract::query()->find($deposit->contract_id);
        if ($contract && in_array($contract->status, ['active', 'completed'], true)) {
            $balance = $this->ledgerMath->forContract($contract)['balance'];
            $violationsDue = (int) Violation::query()
                ->where('contract_id', $contract->id)
                ->whereNotIn('status', ['paid', 'confirmed'])
                ->sum('amount');
            if ($balance > 0 || $violationsDue > 0) {
                throw new DomainException('لا يمكن رد التأمين قبل تسوية متبقي العقد أو المخالفات.');
            }
        }

        $deposit->fill([
            'status' => 'returned',
            'returned_at' => now(),
            'return_method' => $method,
            'return_receipt_number' => $receiptNumber,
        ])->save();

        // رد التأمين خارج الحسابات — بلا دفعة وبلا قيد (المبلغ كان محتجزاً تشغيلياً فقط).

        return $deposit->fresh('deductions');
    }

    private function assertNoOverlap(
        int $vehicleId,
        mixed $startsAt,
        mixed $endsAt,
        ?int $ignoreId = null,
        ?int $ignoreExtendedFromId = null,
    ): void {
        $q = Contract::query()->where('vehicle_id', $vehicleId);
        if ($ignoreId) {
            $q->where('id', '!=', $ignoreId);
        }
        // تراث ن٫١٨ القديم: عقود تمديد قديمة مربوطة بـ extended_from تتجاهل المصدر عند التداخل.
        if ($ignoreExtendedFromId) {
            $q->where('id', '!=', $ignoreExtendedFromId);
        }

        // نافذة الحجر = [starts_at, planned_ends_at) لكل معلّق/معتمد/نشط.
        // العقد النشط المتأخر بلا استلام يحجز العربية حتى نهاية اليوم الحالي.
        // حجز مستقبلي يبدأ بعد النهاية المخططة يبقى مقبولاً إن لم تتداخل النافذتان.
        $start = Carbon::parse($startsAt);
        $end = Carbon::parse($endsAt);
        $q->whereIn('status', ['pending', 'approved', 'active'])
            ->where('starts_at', '<', $end->toDateTimeString())
            ->where(function ($w) use ($start) {
                $w->where('planned_ends_at', '>', $start->toDateTimeString())
                    ->orWhere(function ($overdue) use ($start) {
                        $overdue->where('status', 'active')
                            ->whereNull('actual_ends_at')
                            ->where(function ($endAt) {
                                $endAt->whereNull('planned_ends_at')
                                    ->orWhere('planned_ends_at', '<=', now());
                            })
                            ->whereRaw('? <= ?', [$start->toDateTimeString(), now()->endOfDay()->toDateTimeString()]);
                    });
            });

        $conflict = $q->first(['id', 'number']);
        if ($conflict) {
            throw new DomainException('العربية محجوزة بعقد متعارض: '.$conflict->number);
        }
    }

    private function assertOwnerAgreementCoversRental(Vehicle $vehicle, mixed $plannedEndsAt): void
    {
        $ends = $vehicle->owner_agreement_ends_on?->toDateString();
        if ($ends === null || $ends === '') {
            return;
        }

        $planned = Carbon::parse($plannedEndsAt)
            ->timezone(config('app.timezone', 'Africa/Cairo'))
            ->toDateString();
        $today = now()->timezone(config('app.timezone', 'Africa/Cairo'))->toDateString();
        if ($planned > $ends || $today > $ends) {
            throw new DomainException("عقد المالك لهذه العربية ينتهي في {$ends} — لا يمكن تأجيرها بعد هذا التاريخ");
        }
    }

    private function nextNumber(): string
    {
        if (! Schema::hasTable('contract_number_sequences')) {
            $last = Contract::query()->withTrashed()->orderByDesc('id')->lockForUpdate()->value('number');
            $seq = 1;
            if (is_string($last) && preg_match('/(\d+)$/', $last, $m)) {
                $seq = ((int) $m[1]) + 1;
            }

            return $this->formatContractNumber($this->firstFreeContractSequence($seq));
        }

        $row = DB::table('contract_number_sequences')->where('id', 1)->lockForUpdate()->first();
        $seq = $row ? (int) $row->next_value : 1;
        if ($seq < 1) {
            $seq = 1;
        }

        $highest = (int) (Contract::query()->withTrashed()
            ->pluck('number')
            ->map(function ($number) {
                return is_string($number) && preg_match('/^CNT-(\d+)$/', $number, $m) ? (int) $m[1] : 0;
            })
            ->max() ?? 0);
        if ($highest >= $seq) {
            $seq = $highest + 1;
        }
        $seq = $this->firstFreeContractSequence($seq);

        $next = $seq + 1;
        if ($row) {
            DB::table('contract_number_sequences')->where('id', 1)->update([
                'next_value' => $next,
                'updated_at' => now(),
            ]);
        } else {
            DB::table('contract_number_sequences')->insert([
                'id' => 1,
                'next_value' => $next,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        return $this->formatContractNumber($seq);
    }

    private function firstFreeContractSequence(int $seq): int
    {
        while (Contract::query()->withTrashed()->where('number', $this->formatContractNumber($seq))->exists()) {
            $seq++;
        }

        return $seq;
    }

    private function formatContractNumber(int $seq): string
    {
        return 'CNT-'.str_pad((string) $seq, 5, '0', STR_PAD_LEFT);
    }

    private function notifyLifecycle(string $title, string $body, Contract $contract, ?int $actorId = null): void
    {
        try {
            // نفس قاعدة الماسح الآلي: المدير الأعلى + من لديه صلاحية الوحدة فقط.
            $recipients = User::query()
                ->where('is_active', true)
                ->where(function ($query) {
                    $query->whereHas('role', fn ($role) => $role->where('name', 'super_admin'))
                        ->orWhereHas('role.permissions', fn ($q) => $q->where('key', 'contracts.view'));
                })
                ->when($actorId, fn ($q) => $q->where('id', '!=', $actorId))
                ->limit(40)
                ->get();

            if ($contract->sales_user_id) {
                $sales = User::query()->find($contract->sales_user_id);
                if ($sales && $sales->is_active && (! $actorId || $sales->id !== $actorId)) {
                    $recipients = $recipients->push($sales)->unique('id');
                }
            }

            foreach ($recipients as $user) {
                $this->notifications->notify($user, $title, $body, 'contract', (int) $contract->id);
            }
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
