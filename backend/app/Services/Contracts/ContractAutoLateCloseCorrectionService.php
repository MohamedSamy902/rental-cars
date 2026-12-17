<?php

namespace App\Services\Contracts;

use App\Models\AuditLog;
use App\Models\Contract;
use App\Models\Customer;
use App\Models\Payment;
use App\Models\TenantSetting;
use App\Services\Accounting\AccountingService;
use App\Services\Customers\CustomerCreditService;
use DomainException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * تصحيح عقود مكتملة تأثّرت بسياسة التأخير القديمة:
 * - رسوم تأخير تلقائية = أيام التأخير × السعر اليومي
 * - تمديد أيام الإيجار التقويمي/المنقضي بعد النهاية المخططة
 *
 * ك٫١: بلا إعادة كتابة قيد الإقفال — قيود تعويضية + تحديث صف العقد.
 */
class ContractAutoLateCloseCorrectionService
{
    public function __construct(
        private readonly ContractPricingService $pricing,
        private readonly AccountingService $accounting,
        private readonly CustomerCreditService $credits,
        private readonly ContractLedgerMath $ledgerMath,
    ) {}

    /**
     * @return Collection<int, Contract>
     */
    public function candidates(): Collection
    {
        return Contract::query()
            ->where('status', 'completed')
            ->whereNotNull('actual_ends_at')
            ->whereNotNull('planned_ends_at')
            ->whereColumn('actual_ends_at', '>', 'planned_ends_at')
            ->orderBy('id')
            ->get()
            ->filter(fn (Contract $c) => $this->needsCorrection($c))
            ->values();
    }

    public function needsCorrection(Contract $contract): bool
    {
        // إقفال بعد إلغاء التأخير التلقائي (total_locked_at): أي رسم تأخير فيه قرار تشغيل يدوي — لا يُصحَّح.
        if ($contract->total_locked_at !== null) {
            return false;
        }

        return $this->detectAutoLateFee($contract) > 0
            || $this->detectInflatedDays($contract) !== null;
    }

    /**
     * مبلغ رسوم التأخير التلقائية المكتشفة (0 إن لم يُطابق النمط).
     */
    public function detectAutoLateFee(Contract $contract): int
    {
        $fee = (int) ($contract->late_fee_amount ?? 0);
        $rate = (int) ($contract->frozen_daily_rate ?? 0);
        if ($fee < 1 || $rate < 1) {
            return 0;
        }
        if (! $contract->actual_ends_at || ! $contract->planned_ends_at
            || $contract->actual_ends_at <= $contract->planned_ends_at) {
            return 0;
        }

        $lateDays = (int) ($contract->tagged_late_days ?? 0);
        if ($lateDays >= 1 && $fee === $lateDays * $rate) {
            return $fee;
        }

        $desc = (string) ($contract->other_fees_description ?? '');
        $hasLateNote = str_contains($desc, 'رسوم تأخير');
        if ($hasLateNote && $fee % $rate === 0) {
            $impliedDays = intdiv($fee, $rate);
            if ($impliedDays >= 1 && ($lateDays === 0 || $impliedDays <= max(1, $lateDays))) {
                return $fee;
            }
        }

        // نمط شائع قديماً: تأخير قصير → يوم كامل بسعر اليومي (حتى لو tagged_late_days=0 تقويمياً)
        if ($fee === $rate && $lateDays <= 1) {
            return $fee;
        }

        return 0;
    }

    /**
     * @return array{days:int,period_rent:int}|null
     */
    public function detectInflatedDays(Contract $contract): ?array
    {
        $basis = $this->pricing->normalizeDayBasis($contract->rental_day_basis);
        if ($basis === ContractPricingService::DAY_BASIS_HANDOVER_24H) {
            return null;
        }
        if (! $contract->starts_at || ! $contract->planned_ends_at || ! $contract->actual_ends_at) {
            return null;
        }
        if ($contract->actual_ends_at <= $contract->planned_ends_at) {
            return null;
        }

        $threshold = $this->fractionDayThreshold();
        $correctDays = max(1, $this->pricing->countRentalDays(
            $contract->starts_at,
            $contract->planned_ends_at,
            $threshold,
            $basis,
        ));
        $currentDays = max(1, (int) ($contract->approved_days ?? 0));
        if ($currentDays <= $correctDays) {
            return null;
        }

        $rentBasis = $this->pricing->resolveRentBasisFromDays($correctDays);
        $periodRent = $this->pricing->periodRent(
            $correctDays,
            $rentBasis,
            (int) $contract->frozen_daily_rate,
            $contract->frozen_half_monthly_rate !== null ? (int) $contract->frozen_half_monthly_rate : null,
            $contract->frozen_monthly_rate !== null ? (int) $contract->frozen_monthly_rate : null,
        );

        return ['days' => $correctDays, 'period_rent' => $periodRent];
    }

    /**
     * معاينة التصحيح بلا كتابة.
     *
     * @return array<string, mixed>|null
     */
    public function preview(Contract $contract): ?array
    {
        if (! $this->needsCorrection($contract)) {
            return null;
        }

        return $this->buildPlan($contract);
    }

    /**
     * @param  'credit'|'refund'  $surplusAction
     * @return array<string, mixed>
     */
    public function apply(Contract $contract, string $surplusAction = 'credit', ?int $userId = null): array
    {
        if (! in_array($surplusAction, ['credit', 'refund'], true)) {
            throw new DomainException('تسوية الفائض يجب أن تكون credit أو refund.');
        }
        if ($contract->status !== 'completed') {
            throw new DomainException('التصحيح متاح للعقود المكتملة فقط.');
        }
        if (! $this->needsCorrection($contract)) {
            throw new DomainException('العقد لا يطابق نمط التأخير التلقائي.');
        }

        return DB::transaction(function () use ($contract, $surplusAction, $userId) {
            /** @var Contract $locked */
            $locked = Contract::query()->whereKey($contract->id)->lockForUpdate()->firstOrFail();
            if (! $this->needsCorrection($locked)) {
                throw new DomainException('العقد لا يطابق نمط التأخير التلقائي.');
            }

            $plan = $this->buildPlan($locked);
            $oldFinal = (int) $plan['old_final_total'];
            $oldPeriod = (int) $plan['old_period_rent'];
            $oldOther = (int) $plan['old_other_fees'];
            $oldLate = (int) $plan['old_late_fee'];
            $oldDays = (int) $plan['old_approved_days'];

            $locked->fill([
                'period_rent' => (int) $plan['new_period_rent'],
                'approved_days' => (int) $plan['new_approved_days'],
                'rent_basis' => $plan['new_rent_basis'],
                'late_fee_amount' => 0,
                'other_fees' => (int) $plan['new_other_fees'],
                'other_fees_description' => $plan['new_other_fees_description'],
                'final_total' => (int) $plan['new_final_total'],
            ])->save();

            $feeDelta = $oldOther - (int) $plan['new_other_fees']; // positive = reduce 4300 income
            if ($feeDelta !== 0) {
                $this->accounting->postContractCloseIncomeAdjustment(
                    $locked->fresh(),
                    '4300',
                    $feeDelta,
                    'تصحيح رسوم تأخير تلقائية للعقد '.$locked->number,
                    $userId,
                );
            }

            // إعادة مواءمة إثبات الإيجار بعد تغيير أيام/إيجار المدة (قيود rent_recog تعويضية).
            if ($oldPeriod !== (int) $plan['new_period_rent'] || $oldDays !== (int) $plan['new_approved_days']) {
                $this->accounting->realignContractRentRecognition($locked->fresh(), $userId, false);
            }

            $fresh = $locked->fresh();
            $netPaid = $this->netPaid((int) $fresh->id);
            $surplus = max(0, $netPaid - (int) $fresh->final_total);
            $appliedSurplus = null;
            if ($surplus > 0) {
                if ($surplusAction === 'refund') {
                    $appliedSurplus = 'refund';
                    $this->accounting->recordPayment([
                        'amount' => $surplus,
                        'method' => 'cash',
                        'direction' => 'out',
                        'link_type' => 'contract',
                        'link_id' => $fresh->id,
                        'reference' => 'REF-'.$fresh->number,
                        'notes' => 'رد فائض تصحيح تأخير تلقائي للعقد '.$fresh->number,
                    ], $userId);
                } else {
                    $appliedSurplus = 'credit';
                    $customer = Customer::query()->findOrFail($fresh->customer_id);
                    $this->credits->credit($customer, $surplus, [
                        'reason' => 'auto_late_close_correction',
                        'contract_id' => $fresh->id,
                        'notes' => 'فائض تصحيح تأخير تلقائي للعقد '.$fresh->number,
                    ], $userId);
                }
            }

            AuditLog::query()->create([
                'user_id' => $userId,
                'action' => 'auto_late_close_corrected',
                'record_type' => Contract::class,
                'record_id' => $fresh->id,
                'before' => [
                    'number' => $fresh->number,
                    'period_rent' => $oldPeriod,
                    'approved_days' => $oldDays,
                    'late_fee_amount' => $oldLate,
                    'other_fees' => $oldOther,
                    'final_total' => $oldFinal,
                ],
                'after' => [
                    'number' => $fresh->number,
                    'period_rent' => (int) $fresh->period_rent,
                    'approved_days' => (int) $fresh->approved_days,
                    'late_fee_amount' => (int) ($fresh->late_fee_amount ?? 0),
                    'other_fees' => (int) $fresh->other_fees,
                    'final_total' => (int) $fresh->final_total,
                    'surplus' => $surplus,
                    'surplus_action' => $appliedSurplus,
                    'removed_auto_late_fee' => (int) $plan['removed_auto_late_fee'],
                    'days_deflated' => (bool) $plan['days_deflated'],
                ],
            ]);

            return [
                ...$plan,
                'surplus' => $surplus,
                'surplus_action' => $appliedSurplus,
                'contract' => $fresh,
            ];
        });
    }

    /**
     * @return array<string, mixed>
     */
    private function buildPlan(Contract $contract): array
    {
        $autoLate = $this->detectAutoLateFee($contract);
        $inflated = $this->detectInflatedDays($contract);

        $oldPeriod = (int) ($contract->period_rent ?? 0);
        $oldDays = max(1, (int) ($contract->approved_days ?? 1));
        $oldOther = (int) ($contract->other_fees ?? 0);
        $oldLate = (int) ($contract->late_fee_amount ?? 0);
        $oldFinal = (int) ($contract->final_total ?? $this->ledgerMath->chargeTotal($contract));

        $newPeriod = $oldPeriod;
        $newDays = $oldDays;
        $newRentBasis = (string) ($contract->rent_basis ?? ContractPricingService::BASIS_DAILY);
        $daysDeflated = false;
        if ($inflated !== null) {
            $newDays = (int) $inflated['days'];
            $newPeriod = (int) $inflated['period_rent'];
            $newRentBasis = $this->pricing->resolveRentBasisFromDays($newDays);
            $daysDeflated = true;
        }

        $newOther = max(0, $oldOther - $autoLate);
        $newDesc = $this->stripLateFeeNote((string) ($contract->other_fees_description ?? ''));

        $newFinal = (int) round($this->pricing->finalTotal([
            'period_rent' => $newPeriod,
            'discount' => (int) $contract->discount,
            'prepaid_excess_km_fee' => (int) ($contract->prepaid_excess_km_amount ?? 0),
            // excess_km_amount المخزّن بعد الإقفال هو إجمالي رسوم الزيادة المعتمد (قد يشمل سيناريو يدوي)
            'excess_km_fee' => (int) ($contract->excess_km_amount ?? 0),
            'damage_fee' => (int) ($contract->damage_fee ?? 0),
            'operating_insurance_fee' => (int) ($contract->frozen_operating_insurance_fee ?? 0),
            'other_fees' => $newOther,
            'delivery_service_fee' => (int) ($contract->delivery_service_fee ?? 0),
        ]));

        // إن وُجدت رسوم تأخير في late_fee_amount ولم تُخصم بالكامل من other_fees نخفض الإجمالي بالمتبقي.
        if ($autoLate > $oldOther) {
            $newFinal = max(0, $newFinal - ($autoLate - $oldOther));
        }

        // حماية: لا نرفع الإجمالي أبداً في مسار التصحيح التلقائي
        if ($newFinal > $oldFinal) {
            $newFinal = $oldFinal;
        }

        return [
            'contract_id' => (int) $contract->id,
            'number' => (string) $contract->number,
            'old_final_total' => $oldFinal,
            'new_final_total' => $newFinal,
            'old_period_rent' => $oldPeriod,
            'new_period_rent' => $newPeriod,
            'old_approved_days' => $oldDays,
            'new_approved_days' => $newDays,
            'new_rent_basis' => $newRentBasis,
            'old_late_fee' => $oldLate,
            'old_other_fees' => $oldOther,
            'new_other_fees' => $newOther,
            'new_other_fees_description' => $newDesc === '' ? null : $newDesc,
            'removed_auto_late_fee' => $autoLate,
            'days_deflated' => $daysDeflated,
            'delta_final' => $oldFinal - $newFinal,
        ];
    }

    private function stripLateFeeNote(string $description): string
    {
        $parts = array_values(array_filter(array_map('trim', explode('·', $description)), static fn ($p) => $p !== ''));
        $kept = array_values(array_filter($parts, static fn ($p) => ! str_contains($p, 'رسوم تأخير')));

        return implode(' · ', $kept);
    }

    private function netPaid(int $contractId): int
    {
        $paidIn = (int) Payment::query()
            ->where('link_type', 'contract')
            ->where('link_id', $contractId)
            ->where('direction', 'in')
            ->sum('amount');
        $paidOut = (int) Payment::query()
            ->where('link_type', 'contract')
            ->where('link_id', $contractId)
            ->where('direction', 'out')
            ->sum('amount');

        return max(0, $paidIn - $paidOut);
    }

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
}
