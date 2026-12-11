<?php

namespace App\Services\Accounting;

use Carbon\CarbonImmutable;

/**
 * Civil-month settlement helpers (Africa/Cairo).
 *
 * Prior-month dues are closed at the start of the next month and booked
 * inside the settled month (not the real cash day). Excess above open dues
 * lands in the current civil month.
 */
final class MonthSettlement
{
    /**
     * Last civil day of YYYY-MM (used as paid_on / entry_date for attribution).
     */
    public static function monthEndDate(string $yearMonth, string $tz = 'Africa/Cairo'): string
    {
        if (! preg_match('/^(\d{4})-(\d{2})$/', $yearMonth, $m)) {
            throw new \InvalidArgumentException('صيغة الشهر غير صحيحة.');
        }

        return CarbonImmutable::create((int) $m[1], (int) $m[2], 1, 0, 0, 0, $tz)
            ->endOfMonth()
            ->toDateString();
    }

    public static function currentYearMonth(string $tz = 'Africa/Cairo'): string
    {
        return now()->timezone($tz)->format('Y-m');
    }

    /**
     * FIFO split of a cash amount across open prior-month dues, then current month.
     *
     * @param  array<string, int>  $openByMonth  year-month => remaining due (>0 only)
     * @return list<array{for_month: string, amount: int, kind: 'settlement'|'draw'}>
     */
    public static function allocate(int $amount, array $openByMonth, string $currentYm): array
    {
        if ($amount < 1) {
            return [];
        }

        $left = $amount;
        $chunks = [];
        $months = array_keys($openByMonth);
        sort($months);

        foreach ($months as $ym) {
            if ($ym >= $currentYm) {
                continue;
            }
            $open = (int) ($openByMonth[$ym] ?? 0);
            if ($open < 1 || $left < 1) {
                continue;
            }
            $take = min($left, $open);
            $chunks[] = [
                'for_month' => $ym,
                'amount' => $take,
                'kind' => 'settlement',
            ];
            $left -= $take;
        }

        if ($left > 0) {
            $chunks[] = [
                'for_month' => $currentYm,
                'amount' => $left,
                'kind' => 'draw',
            ];
        }

        return $chunks;
    }

    public static function settlementLabel(string $yearMonth): string
    {
        return 'تصفية شهر '.$yearMonth;
    }

    public static function drawLabel(string $yearMonth): string
    {
        return 'صرف على شهر '.$yearMonth;
    }
}
