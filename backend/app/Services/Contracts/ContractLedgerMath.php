<?php

namespace App\Services\Contracts;

use App\Models\Contract;
use App\Models\Payment;
use App\Models\TenantSetting;

/**
 * Shared contract charge / paid / remaining math for dossier + statements.
 */
class ContractLedgerMath
{
    private ?int $fractionThreshold = null;

    public function __construct(private readonly ContractPricingService $pricing) {}

    /**
     * @return array{total: int, paid: int, paid_in: int, paid_out: int, balance: int, surplus: int}
     */
    public function forContract(Contract $contract): array
    {
        $paidIn = (int) Payment::query()
            ->where('link_type', 'contract')
            ->where('link_id', $contract->id)
            ->where('direction', 'in')
            ->sum('amount');
        $paidOut = (int) Payment::query()
            ->where('link_type', 'contract')
            ->where('link_id', $contract->id)
            ->where('direction', 'out')
            ->sum('amount');
        $paid = $paidIn - $paidOut;
        // عقد ملغي لا يُستحق عليه شيء — لا يُسعَّر حياً (كان يظهر له متبقي وهمي بعد رد المدفوع).
        $total = (string) $contract->status === 'cancelled' ? 0 : $this->chargeTotal($contract);

        return [
            'total' => $total,
            'paid' => $paid,
            'paid_in' => $paidIn,
            'paid_out' => $paidOut,
            'balance' => max(0, $total - $paid),
            'surplus' => max(0, $paid - $total),
        ];
    }

    public function chargeTotal(Contract $contract): int
    {
        // إقفال مُختوم (total_locked_at): الإجمالي المخزّن نهائي حتى لو صفراً — لا يُعاد تسعيره حياً.
        if ($contract->total_locked_at !== null && $contract->final_total !== null) {
            return (int) $contract->final_total;
        }

        $total = (int) ($contract->final_total ?? 0);
        if ($total > 0) {
            return $total;
        }

        $prepaid = (int) ($contract->prepaid_excess_km_amount ?? 0);

        // period_rent is locked at close. Before that, never trust a stored value —
        // post-deploy enrich used to stamp days×daily and desync from monthly tiers.
        if ($this->trustStoredPeriodRent($contract)) {
            return (int) $contract->period_rent
                + $prepaid
                + (int) $contract->excess_km_amount
                + (int) $contract->damage_fee
                + (int) ($contract->frozen_operating_insurance_fee ?? 0)
                + (int) $contract->other_fees
                + (int) ($contract->delivery_service_fee ?? 0)
                - (int) $contract->discount;
        }

        $rent = $this->livePeriodRent($contract);

        // Keep open collectible aligned with finalTotal / completed chargeTotal
        // (operating insurance is frozen at booking and due before close).
        return $rent
            + $prepaid
            + (int) ($contract->frozen_operating_insurance_fee ?? 0)
            + (int) $contract->other_fees
            + (int) ($contract->delivery_service_fee ?? 0)
            - (int) $contract->discount;
    }

    /**
     * Stored period_rent is authoritative only after the contract is completed.
     */
    public function trustStoredPeriodRent(Contract $contract): bool
    {
        if ((string) $contract->status !== 'completed') {
            return false;
        }

        if ($contract->total_locked_at !== null) {
            return $contract->period_rent !== null;
        }

        return $contract->period_rent !== null && (int) $contract->period_rent > 0;
    }

    /**
     * Open-contract rent from frozen rates + billable days (ن٫٥ tiers).
     */
    public function livePeriodRent(Contract $contract): int
    {
        $days = max(0, (int) ($contract->approved_days ?? 0));
        if ($days <= 0 && $contract->starts_at && $contract->planned_ends_at) {
            $threshold = $this->fractionDayThreshold();
            $days = $this->pricing->countRentalDays(
                $contract->starts_at,
                $contract->planned_ends_at,
                $threshold > 0 ? $threshold : null,
                $this->pricing->normalizeDayBasis($contract->rental_day_basis ?? null),
            );
        }
        $days = max(1, $days);

        return $this->pricing->periodRent(
            $days,
            (string) ($contract->rent_basis ?? ContractPricingService::BASIS_DAILY),
            (int) $contract->frozen_daily_rate,
            $contract->frozen_half_monthly_rate !== null ? (int) $contract->frozen_half_monthly_rate : null,
            $contract->frozen_monthly_rate !== null ? (int) $contract->frozen_monthly_rate : null,
        );
    }

    /**
     * إجماليات عميل على كل عقوده غير الملغاة (بلا حد عدد): الإجمالي · المدفوع الصافي · المتبقي الفعلي
     * (مجموع متبقي كل عقد — فائض عقد لا يقاصّ عجز عقد آخر).
     *
     * @return array{contracts_total:int,payments_in:int,open_receivable:int}
     */
    public function customerTotals(int $customerId): array
    {
        $total = 0;
        $paid = 0;
        $open = 0;
        Contract::query()
            ->where('customer_id', $customerId)
            ->where('status', '!=', 'cancelled')
            ->orderBy('id')
            ->chunkById(200, function ($contracts) use (&$total, &$paid, &$open) {
                foreach ($contracts as $contract) {
                    $ledger = $this->forContract($contract);
                    $total += $ledger['total'];
                    $paid += max(0, $ledger['paid']);
                    $open += $ledger['balance'];
                }
            });

        return ['contracts_total' => $total, 'payments_in' => $paid, 'open_receivable' => $open];
    }

    /**
     * إيراد متوقع = مجموع إجمالي العقود (نفس صيغة المتبقي/التحصيل) لقائمة عقود — مصدر واحد للهوم والتقارير.
     *
     * @param  iterable<Contract>  $contracts
     */
    public function expectedRevenue(iterable $contracts): int
    {
        $sum = 0;
        foreach ($contracts as $contract) {
            $sum += $this->chargeTotal($contract);
        }

        return $sum;
    }

    /** عتبة ساعات الكسر مرة واحدة لكل طلب بدل استعلام لكل عقد في القوائم. */
    private function fractionDayThreshold(): int
    {
        $this->fractionThreshold ??= (int) ((TenantSetting::query()->first()?->operational ?? [])['rental_fraction_extra_day_hours'] ?? 0);

        return $this->fractionThreshold;
    }

    public function remainingCollectible(Contract $contract): int
    {
        return $this->forContract($contract)['balance'];
    }
}
