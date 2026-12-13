<?php

namespace App\Services\Dashboard;

use App\Models\Payment;
use Carbon\Carbon;

/**
 * سلسلة «اتجاه الإيراد» في لوحة اليوم = **المستلم فعلاً** (قبض − مردود من `cashMovement`)
 * — نفس تعريف «استلمته فعلاً» في بطاقة الشهر. غير المستلم لا يظهر كإيراد.
 *
 * استعلام مجمّع واحد لآخر ١٢ شهراً؛ تجميع أسبوع/شهر/سنة في PHP.
 */
class DashboardRevenueTrendService
{
    /**
     * @return array{
     *   week: list<array{label:string,value:int}>,
     *   month: list<array{label:string,value:int}>,
     *   year: list<array{label:string,value:int}>
     * }
     */
    public function series(?Carbon $anchor = null): array
    {
        $tz = config('app.timezone', 'Africa/Cairo');
        $today = ($anchor ? $anchor->copy() : now())->timezone($tz)->startOfDay();
        $rangeStart = $today->copy()->startOfMonth()->subMonths(11)->startOfMonth();
        $byDay = $this->netIncomeByDay($rangeStart, $today->copy()->endOfDay());

        return [
            'week' => $this->lastDays($today, 7, $byDay),
            'month' => $this->lastWeeks($today, 4, $byDay),
            'year' => $this->lastMonths($today, 12, $byDay),
        ];
    }

    /**
     * @param  array<string, int>  $byDay
     * @return list<array{label:string,value:int}>
     */
    private function lastDays(Carbon $today, int $days, array $byDay): array
    {
        $start = $today->copy()->subDays($days - 1)->startOfDay();
        $out = [];
        for ($i = 0; $i < $days; $i++) {
            $day = $start->copy()->addDays($i);
            $out[] = [
                'label' => $day->locale('ar')->translatedFormat('D'),
                'value' => (int) ($byDay[$day->toDateString()] ?? 0),
            ];
        }

        return $out;
    }

    /**
     * @param  array<string, int>  $byDay
     * @return list<array{label:string,value:int}>
     */
    private function lastWeeks(Carbon $today, int $weeks, array $byDay): array
    {
        $out = [];
        for ($i = $weeks - 1; $i >= 0; $i--) {
            $weekEnd = $today->copy()->subWeeks($i)->startOfDay();
            $weekStart = $weekEnd->copy()->subDays(6)->startOfDay();
            $sum = 0;
            for ($d = $weekStart->copy(); $d->lte($weekEnd); $d->addDay()) {
                $sum += (int) ($byDay[$d->toDateString()] ?? 0);
            }
            $out[] = [
                'label' => 'أسبوع '.($weeks - $i),
                'value' => $sum,
            ];
        }

        return $out;
    }

    /**
     * @param  array<string, int>  $byDay
     * @return list<array{label:string,value:int}>
     */
    private function lastMonths(Carbon $today, int $months, array $byDay): array
    {
        $start = $today->copy()->startOfMonth()->subMonths($months - 1)->startOfMonth();
        $out = [];
        for ($i = 0; $i < $months; $i++) {
            $month = $start->copy()->addMonths($i);
            $prefix = $month->format('Y-m');
            $sum = 0;
            foreach ($byDay as $day => $net) {
                if (str_starts_with($day, $prefix)) {
                    $sum += $net;
                }
            }
            $out[] = [
                'label' => $month->locale('ar')->translatedFormat('M'),
                'value' => $sum,
            ];
        }

        return $out;
    }

    /**
     * @return array<string, int> Y-m-d => المستلم صافياً (قبض − مردود)
     */
    private function netIncomeByDay(Carbon $from, Carbon $to): array
    {
        $rows = Payment::query()
            ->cashMovement()
            ->whereIn('direction', ['in', 'out'])
            ->whereDate('paid_at', '>=', $from->toDateString())
            ->whereDate('paid_at', '<=', $to->toDateString())
            ->selectRaw("DATE(paid_at) as bucket, SUM(CASE WHEN direction = 'in' THEN amount ELSE 0 END) - SUM(CASE WHEN direction = 'out' THEN amount ELSE 0 END) as net")
            ->groupBy('bucket')
            ->pluck('net', 'bucket');

        $out = [];
        foreach ($rows as $bucket => $net) {
            $out[(string) $bucket] = (int) $net;
        }

        return $out;
    }
}
