<?php

namespace App\Services\Accounting;

use App\Services\Contracts\ContractPricingService;
use DateTimeImmutable;
use DateTimeInterface;

/**
 * Split period rent across calendar months by day share (RSD 3.6 / ن٫٧).
 */
class MonthAllocationService
{
    public function __construct(private readonly ContractPricingService $pricing) {}

    /**
     * @return list<array{year: int, month: int, days: int, amount: int}>
     */
    public function allocateRentByMonth(
        DateTimeInterface $start,
        DateTimeInterface $end,
        int $periodRent,
    ): array {
        $totalDays = $this->pricing->countRentalDays($start, $end);
        if ($totalDays <= 0 || $periodRent <= 0) {
            return [];
        }

        $cursor = DateTimeImmutable::createFromInterface($start);
        $endImm = DateTimeImmutable::createFromInterface($end);
        $buckets = [];

        while ($cursor < $endImm) {
            $year = (int) $cursor->format('Y');
            $month = (int) $cursor->format('n');
            $monthEnd = $cursor->modify('last day of this month')->setTime(23, 59, 59);
            $sliceEnd = $monthEnd < $endImm ? $monthEnd->modify('+1 second') : $endImm;
            $days = $this->pricing->countRentalDays($cursor, $sliceEnd);
            $key = sprintf('%04d-%02d', $year, $month);
            if (! isset($buckets[$key])) {
                $buckets[$key] = ['year' => $year, 'month' => $month, 'days' => 0, 'amount' => 0];
            }
            $buckets[$key]['days'] += $days;
            $cursor = $sliceEnd;
        }

        $keys = array_keys($buckets);
        $lastKey = $keys[array_key_last($keys)] ?? null;
        // Flooring inside each slice can drop residual hours across month boundaries;
        // pin the last bucket so day shares still sum to the rental day count.
        $sumDays = array_sum(array_map(static fn (array $row): int => (int) $row['days'], $buckets));
        if ($lastKey !== null && $sumDays !== $totalDays) {
            $buckets[$lastKey]['days'] += $totalDays - $sumDays;
            if ($buckets[$lastKey]['days'] < 0) {
                $buckets[$lastKey]['days'] = 0;
            }
        }

        $allocated = 0;
        foreach ($buckets as $key => &$row) {
            if ($key === $lastKey) {
                $row['amount'] = $periodRent - $allocated;
            } else {
                $row['amount'] = (int) round($periodRent * ($row['days'] / $totalDays));
                $allocated += $row['amount'];
            }
        }
        unset($row);

        // تقريب شرائح < ٢٤ ساعة قد يعطي دلواً أخيراً سالباً (فيُصفَّر لاحقاً ويزيد الإيراد المعترف به عن إيجار العقد).
        // نعيد التوزيع بأكبر باقٍ على أيام الدلاء غير السالبة فيبقى المجموع = إيجار العقد وكل دلو ≥ 0.
        if (array_filter($buckets, static fn (array $row): bool => $row['amount'] < 0) !== []) {
            $this->redistributeNonNegative($buckets, $periodRent);
        }

        return array_values($buckets);
    }

    /**
     * @param  array<string, array{year:int,month:int,days:int,amount:int}>  $buckets
     */
    private function redistributeNonNegative(array &$buckets, int $periodRent): void
    {
        $weights = array_map(static fn (array $row): int => max(0, (int) $row['days']), $buckets);
        $weightSum = array_sum($weights);
        if ($weightSum <= 0) {
            $weights = array_map(static fn (array $row): int => 1, $buckets);
            $weightSum = count($buckets);
        }

        $floors = [];
        $remainders = [];
        foreach ($weights as $key => $weight) {
            $exact = $periodRent * $weight / $weightSum;
            $floors[$key] = (int) floor($exact);
            $remainders[$key] = $exact - $floors[$key];
        }
        $left = $periodRent - array_sum($floors);
        arsort($remainders);
        foreach (array_keys($remainders) as $key) {
            if ($left <= 0) {
                break;
            }
            $floors[$key]++;
            $left--;
        }
        foreach ($buckets as $key => &$row) {
            $row['amount'] = $floors[$key];
        }
        unset($row);
    }
}
