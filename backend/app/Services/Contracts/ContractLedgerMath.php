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
    private ?array $operational = null;

    private bool $operationalLoaded = false;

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
        $total = $this->chargeTotal($contract);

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

        return $contract->period_rent !== null && (int) $contract->period_rent > 0;
    }

    /**
     * Open-contract rent from frozen rates + billable days (ن٫٥ tiers).
     */
    public function livePeriodRent(Contract $contract): int
    {
        $days = max(0, (int) ($contract->approved_days ?? 0));
        if ($days <= 0 && $contract->starts_at && $contract->planned_ends_at) {
            $ops = $this->operationalSettings();
            $threshold = (int) ($ops['rental_fraction_extra_day_hours'] ?? 0);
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

    public function remainingCollectible(Contract $contract): int
    {
        return $this->forContract($contract)['balance'];
    }

    /**
     * إيجار المدة المعروض: المخزّن بعد الإقفال فقط، والحيّ قبل ذلك.
     */
    public function displayPeriodRent(Contract $contract): int
    {
        if ($this->trustStoredPeriodRent($contract)) {
            return (int) $contract->period_rent;
        }

        return $this->livePeriodRent($contract);
    }

    /**
     * عقود عليها متبقٍ حسب الدفتر الحي — لا يعتمد period_rent المخزّن على العقود المفتوحة.
     *
     * @param  \Illuminate\Database\Eloquent\Builder<\App\Models\Contract>|null  $query
     * @return list<int>
     */
    public function outstandingContractIds($query = null): array
    {
        $base = $query ? clone $query : Contract::query();
        $contracts = $base
            ->whereIn('status', ['pending', 'approved', 'active', 'completed'])
            ->get();

        if ($contracts->isEmpty()) {
            return [];
        }

        $nets = $this->paymentNetsFor($contracts->pluck('id')->all());
        $ids = [];
        foreach ($contracts as $contract) {
            $paid = (int) ($nets[(int) $contract->id] ?? 0);
            if ($this->chargeTotal($contract) > $paid) {
                $ids[] = (int) $contract->id;
            }
        }

        return $ids;
    }

    /** مجموع المتبقي على العملاء من دفتر العقود (نشط + مكتمل + معلّق/معتمد). */
    public function customersOutstandingTotal(): int
    {
        $contracts = Contract::query()
            ->whereIn('status', ['pending', 'approved', 'active', 'completed'])
            ->get();
        if ($contracts->isEmpty()) {
            return 0;
        }

        $nets = $this->paymentNetsFor($contracts->pluck('id')->all());
        $total = 0;
        foreach ($contracts as $contract) {
            $paid = (int) ($nets[(int) $contract->id] ?? 0);
            $total += max(0, $this->chargeTotal($contract) - $paid);
        }

        return $total;
    }

    /**
     * @return array<string, mixed>
     */
    private function operationalSettings(): array
    {
        if (! $this->operationalLoaded) {
            $this->operational = TenantSetting::query()->first()?->operational ?? [];
            $this->operationalLoaded = true;
        }

        return is_array($this->operational) ? $this->operational : [];
    }

    /**
     * @param  list<int|string>  $contractIds
     * @return array<int, int>
     */
    public function paymentNetsFor(array $contractIds): array
    {
        if ($contractIds === []) {
            return [];
        }

        return Payment::query()
            ->where('link_type', 'contract')
            ->whereIn('link_id', $contractIds)
            ->groupBy('link_id')
            ->selectRaw("link_id, SUM(CASE WHEN direction = 'in' THEN amount ELSE -amount END) as net")
            ->pluck('net', 'link_id')
            ->mapWithKeys(fn ($net, $id) => [(int) $id => (int) $net])
            ->all();
    }
}
