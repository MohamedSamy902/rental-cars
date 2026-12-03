<?php

namespace App\Services\Contracts;

/**
 * Day-count and final totals — client-approved rules (Oct 2026):
 * full days only; no unconditional ceil after the start clock.
 */
class ContractPricingService
{
    public const BASIS_DAILY = 'daily';

    public const BASIS_HALF_MONTHLY = 'half_monthly';

    public const BASIS_MONTHLY = 'monthly';

    /** نص الشهر = سعر وحدة ١٥ يوماً. */
    public const HALF_MONTH_UNIT_DAYS = 15;

    /** الشهر = سعر وحدة ٣٠ يوماً. */
    public const MONTH_UNIT_DAYS = 30;

    /** شريحة يومي: ١–١٠ أيام. */
    public const DAILY_TIER_MAX_DAYS = 10;

    /** شريحة نص شهري: ١١–٢٠ يوماً. */
    public const HALF_MONTHLY_TIER_MAX_DAYS = 20;

    /** افتراضي نص شهري = يومي × ١٥ (سعر ١٥ يوماً). */
    public const DEFAULT_HALF_MONTHLY_FACTOR = 15.0;

    /** افتراضي شهري = يومي × ٢٢ (متوافق مع المعرض). */
    public const DEFAULT_MONTHLY_FACTOR = 22.0;

    /**
     * شريحة التسعير من مدة العقد:
     * ١–١٠ → يومي · ١١–٢٠ → نص شهري · ٢١+ → شهري.
     *
     * @return self::BASIS_*
     */
    public function resolveRentBasisFromDays(int $days): string
    {
        $days = max(0, $days);
        if ($days <= self::DAILY_TIER_MAX_DAYS) {
            return self::BASIS_DAILY;
        }
        if ($days <= self::HALF_MONTHLY_TIER_MAX_DAYS) {
            return self::BASIS_HALF_MONTHLY;
        }

        return self::BASIS_MONTHLY;
    }

    /**
     * ترتيب الشرائح للترقية عند التمديد (لا تخفيض).
     */
    public function basisRank(string $basis): int
    {
        return match ($this->normalizeRentBasis($basis)) {
            self::BASIS_MONTHLY => 2,
            self::BASIS_HALF_MONTHLY => 1,
            default => 0,
        };
    }

    /**
     * @return self::BASIS_*
     */
    public function higherRentBasis(string $a, string $b): string
    {
        return $this->basisRank($a) >= $this->basisRank($b)
            ? $this->normalizeRentBasis($a)
            : $this->normalizeRentBasis($b);
    }

    /**
     * ن٫١٨: شريحة العقد تثبت؛ تُرقّى فقط إن كانت **المدة المضافة وحدها** فترة كاملة أعلى
     * (١١+ → نص شهري · ٢١+ → شهري). أيام قليلة لا تغيّر الشريحة حتى لو المجموع دخل عتبة أعلى.
     *
     * @return self::BASIS_*
     */
    public function resolveRentBasisAfterExtension(?string $previousBasis, int $previousDays, int $newDays): string
    {
        $previousDays = max(0, $previousDays);
        $newDays = max(0, $newDays);
        $current = ($previousBasis !== null && $previousBasis !== '')
            ? $this->normalizeRentBasis($previousBasis)
            : $this->resolveRentBasisFromDays(max(1, $previousDays));
        $addedDays = max(0, $newDays - $previousDays);
        if ($addedDays < 1) {
            return $current;
        }

        return $this->higherRentBasis($current, $this->resolveRentBasisFromDays($addedDays));
    }

    /**
     * إيجار المدة حسب شريحة الأيام والأسعار المجمّدة:
     * - daily: أيام × اليومي
     * - half_monthly: وحدات ١٥ يوماً × نص الشهري + أيام زيادة × (نص الشهري ÷ ١٥)
     * - monthly: وحدات ٣٠ يوماً × الشهري + أيام زيادة × (الشهري ÷ ٣٠)
     *
     * إن وُجد $basis يُحترم (ن٫١٨ تثبيت شريحة التمديد). وإلا تُستنتج من الأيام.
     */
    public function periodRent(
        int $days,
        ?string $basis,
        int $dailyRate,
        ?int $halfMonthlyRate = null,
        ?int $monthlyRate = null,
        float $halfMonthlyFactor = self::DEFAULT_HALF_MONTHLY_FACTOR,
        float $monthlyFactor = self::DEFAULT_MONTHLY_FACTOR,
    ): int {
        $days = max(0, $days);
        $dailyRate = max(0, $dailyRate);
        $basis = $basis !== null && $basis !== ''
            ? $this->normalizeRentBasis($basis)
            : $this->resolveRentBasisFromDays($days);

        return match ($basis) {
            self::BASIS_HALF_MONTHLY => $this->unitPackRent(
                $days,
                self::HALF_MONTH_UNIT_DAYS,
                max(0, $halfMonthlyRate ?? (int) round($dailyRate * $halfMonthlyFactor)),
            ),
            self::BASIS_MONTHLY => $this->unitPackRent(
                $days,
                self::MONTH_UNIT_DAYS,
                max(0, $monthlyRate ?? (int) round($dailyRate * $monthlyFactor)),
            ),
            default => $days * $dailyRate,
        };
    }

    /**
     * @return self::BASIS_*
     */
    public function normalizeRentBasis(mixed $basis): string
    {
        $value = is_string($basis) ? strtolower(trim($basis)) : self::BASIS_DAILY;
        // توافق أسماء قديمة إن وُجدت في بيانات مرحلية.
        if (in_array($value, ['weekly', 'half', 'half-month', 'half_month'], true)) {
            $value = self::BASIS_HALF_MONTHLY;
        }

        return in_array($value, [self::BASIS_DAILY, self::BASIS_HALF_MONTHLY, self::BASIS_MONTHLY], true)
            ? $value
            : self::BASIS_DAILY;
    }

    /**
     * وحدات كاملة بسعر الباقة + أيام زيادة بنفس تكلفة يوم الوحدة.
     */
    public function unitPackRent(int $days, int $unitDays, int $unitRate): int
    {
        if ($days < 1 || $unitDays < 1 || $unitRate < 1) {
            return 0;
        }

        $fullUnits = intdiv($days, $unitDays);
        $extraDays = $days % $unitDays;
        $extraCharge = (int) round(($extraDays * $unitRate) / $unitDays);

        return ($fullUnits * $unitRate) + $extraCharge;
    }

    /**
     * عكس periodRent تقريباً: من إيجار المدة الكامل → سعر وحدة الشريحة المجمّد.
     */
    public function unitRateFromPeriodRent(int $days, string $basis, int $periodRent): int
    {
        $days = max(0, $days);
        $periodRent = max(0, $periodRent);
        if ($days < 1 || $periodRent < 1) {
            return 0;
        }

        $basis = $this->normalizeRentBasis($basis);
        if ($basis === self::BASIS_HALF_MONTHLY) {
            return max(1, (int) round(($periodRent * self::HALF_MONTH_UNIT_DAYS) / $days));
        }
        if ($basis === self::BASIS_MONTHLY) {
            return max(1, (int) round(($periodRent * self::MONTH_UNIT_DAYS) / $days));
        }

        return max(1, (int) round($periodRent / $days));
    }

    /** عدّ ٢٤ ساعة (عقود قديمة — ك٫١). */
    public const DAY_BASIS_ELAPSED_24H = 'elapsed_24h';

    /** عدّ تقويمي شامل الطرفين: ٢٩/١١→٥/١٢ = ٧ أيام (عقود جديدة). */
    public const DAY_BASIS_CALENDAR = 'calendar_inclusive';

    /**
     * مدة بالأيام تبدأ من لحظة التسليم، كل يوم = ٢٤ ساعة (عقود جديدة بحقل «عدد الأيام»).
     */
    public const DAY_BASIS_HANDOVER_24H = 'handover_24h';

    /** سماح تقني ساعة واحدة لفرق التوقيت الصيفي عند عدّ مدة مخططة (N×٢٤ ساعة بالساعة الجدارية). */
    private const HANDOVER_PLANNED_SPAN_TOLERANCE_SECONDS = 3600;

    public function normalizeDayBasis(?string $basis): string
    {
        return match ($basis) {
            self::DAY_BASIS_CALENDAR => self::DAY_BASIS_CALENDAR,
            self::DAY_BASIS_HANDOVER_24H => self::DAY_BASIS_HANDOVER_24H,
            default => self::DAY_BASIS_ELAPSED_24H,
        };
    }

    /**
     * أيام بدأت فعلاً من لحظة التسليم: كل ٢٤ ساعة (أو جزء منها) = يوم. تُستعمل للاستلام المبكر والتأخير.
     */
    public function countStartedDays(\DateTimeInterface $start, \DateTimeInterface $end): int
    {
        $seconds = $end->getTimestamp() - $start->getTimestamp();
        if ($seconds <= 0) {
            return 0;
        }

        return (int) ceil($seconds / 86400);
    }

    /**
     * Full rental days.
     *
     * - elapsed_24h (قديم): floor(مدة/٢٤س)؛ عتبة كسر اختيارية.
     * - calendar_inclusive (جديد): فرق التواريخ بالأيام + ١ (شامل البداية والنهاية).
     *
     * Examples elapsed_24h (threshold null/0):
     * - 1 Oct 10:00 → 2 Oct 10:00 = 1 day
     * - same calendar day with any positive duration = 1 day
     *
     * Examples calendar_inclusive:
     * - 29 Nov → 5 Dec = 7 days
     * - same calendar day = 1 day
     */
    public function countRentalDays(
        \DateTimeInterface $start,
        \DateTimeInterface $end,
        ?int $fractionExtraDayAfterHours = null,
        ?string $dayBasis = null,
    ): int {
        $basis = $this->normalizeDayBasis($dayBasis);

        if ($basis === self::DAY_BASIS_HANDOVER_24H) {
            $seconds = $end->getTimestamp() - $start->getTimestamp();
            if ($seconds <= 0) {
                return 0;
            }

            return (int) max(1, ceil(($seconds - self::HANDOVER_PLANNED_SPAN_TOLERANCE_SECONDS) / 86400));
        }

        if ($basis === self::DAY_BASIS_CALENDAR) {
            $startDay = \Carbon\Carbon::parse($start)->startOfDay();
            $endDay = \Carbon\Carbon::parse($end)->startOfDay();
            if ($endDay->lt($startDay)) {
                return 0;
            }

            return (int) max(1, $startDay->diffInDays($endDay) + 1);
        }

        if ($end <= $start) {
            return 0;
        }

        $seconds = $end->getTimestamp() - $start->getTimestamp();
        $daySeconds = 24 * 60 * 60;
        $fullDays = intdiv($seconds, $daySeconds);
        $remainder = $seconds % $daySeconds;

        $days = $fullDays;
        if ($fractionExtraDayAfterHours !== null && $fractionExtraDayAfterHours > 0 && $remainder > ($fractionExtraDayAfterHours * 3600)) {
            $days++;
        }

        return (int) max(1, $days);
    }

    /**
     * Tagged late days past the planned end only.
     * calendar_inclusive: فرق تواريخ التقويم بعد يوم النهاية المخططة (بلا +١).
     */
    public function countLateDays(
        \DateTimeInterface $plannedEnd,
        \DateTimeInterface $actualEnd,
        ?int $fractionExtraDayAfterHours = null,
        ?string $dayBasis = null,
    ): int {
        $basis = $this->normalizeDayBasis($dayBasis);

        if ($basis === self::DAY_BASIS_HANDOVER_24H) {
            return $this->countStartedDays($plannedEnd, $actualEnd);
        }

        if ($basis === self::DAY_BASIS_CALENDAR) {
            $plannedDay = \Carbon\Carbon::parse($plannedEnd)->startOfDay();
            $actualDay = \Carbon\Carbon::parse($actualEnd)->startOfDay();
            if ($actualDay->lte($plannedDay)) {
                return 0;
            }

            return (int) $plannedDay->diffInDays($actualDay);
        }

        if ($actualEnd <= $plannedEnd) {
            return 0;
        }

        $seconds = $actualEnd->getTimestamp() - $plannedEnd->getTimestamp();
        $daySeconds = 24 * 60 * 60;
        $fullDays = intdiv($seconds, $daySeconds);
        $remainder = $seconds % $daySeconds;
        $days = $fullDays;
        if ($fractionExtraDayAfterHours !== null && $fractionExtraDayAfterHours > 0 && $remainder > ($fractionExtraDayAfterHours * 3600)) {
            $days++;
        }

        return $days;
    }

    /**
     * Allowed kilometers at close = daily allowance × approved rental days.
     */
    public function allowedKilometers(int $dailyAllowance, int $approvedDays): int
    {
        return max(0, $dailyAllowance) * max(0, $approvedDays);
    }

    /**
     * Money for prepaid extra kilometers agreed at booking (km × rate). No refund if unused.
     */
    public function prepaidExcessAmount(int $prepaidKm, int $excessKmRate): int
    {
        return max(0, $prepaidKm) * max(0, $excessKmRate);
    }

    /**
     * Kilometers beyond the prepaid package that are billable at return.
     */
    public function billableExcessKilometers(int $actualExcessKm, int $prepaidKm): int
    {
        return max(0, $actualExcessKm - max(0, $prepaidKm));
    }

    /**
     * Final total = period rent − discount + prepaid excess km + additional excess km
     * + damages + operating insurance + other fees + delivery/pick-up service fee.
     * Cash deposit is outside this total. No separate late fee / fuel differential.
     *
     * @param  array{
     *     period_rent: int|float,
     *     discount?: int|float,
     *     prepaid_excess_km_fee?: int|float,
     *     excess_km_fee?: int|float,
     *     damage_fee?: int|float,
     *     operating_insurance_fee?: int|float,
     *     other_fees?: int|float,
     *     delivery_service_fee?: int|float
     * }  $parts
     */
    public function finalTotal(array $parts): float
    {
        $period = (float) ($parts['period_rent'] ?? 0);
        $discount = (float) ($parts['discount'] ?? 0);
        $prepaidExcess = (float) ($parts['prepaid_excess_km_fee'] ?? 0);
        $excess = (float) ($parts['excess_km_fee'] ?? 0);
        $damage = (float) ($parts['damage_fee'] ?? 0);
        $operating = (float) ($parts['operating_insurance_fee'] ?? 0);
        $other = (float) ($parts['other_fees'] ?? 0);
        $delivery = (float) ($parts['delivery_service_fee'] ?? 0);

        return $period - $discount + $prepaidExcess + $excess + $damage + $operating + $other + $delivery;
    }

    /**
     * Normalize delivery toggle + fee + notes from request/create payloads.
     *
     * @param  array<string, mixed>  $data
     * @return array{has_delivery_service: bool, delivery_service_fee: int, delivery_service_notes: ?string}
     */
    public function normalizeDeliveryService(array $data, bool $defaultEnabled = false, int $defaultFee = 0, ?string $defaultNotes = null): array
    {
        $enabled = array_key_exists('has_delivery_service', $data)
            ? filter_var($data['has_delivery_service'], FILTER_VALIDATE_BOOLEAN)
            : $defaultEnabled;

        if (! $enabled) {
            return [
                'has_delivery_service' => false,
                'delivery_service_fee' => 0,
                'delivery_service_notes' => null,
            ];
        }

        $fee = array_key_exists('delivery_service_fee', $data)
            ? max(0, (int) $data['delivery_service_fee'])
            : max(0, $defaultFee);
        $notes = array_key_exists('delivery_service_notes', $data)
            ? $data['delivery_service_notes']
            : $defaultNotes;
        if (is_string($notes)) {
            $notes = trim($notes);
            $notes = $notes === '' ? null : mb_substr($notes, 0, 255);
        } else {
            $notes = null;
        }

        return [
            'has_delivery_service' => true,
            'delivery_service_fee' => $fee,
            'delivery_service_notes' => $notes,
        ];
    }
}
