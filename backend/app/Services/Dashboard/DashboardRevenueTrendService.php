<?php

namespace App\Services\Dashboard;

use App\Models\JournalLine;
use Carbon\Carbon;

/**
 * Real recognized revenue series for the home «اتجاه الإيراد» chart
 * (journal net on 4000 + 4100–4400 — same codes as accounts overview).
 *
 * One grouped query over the last 12 months; week/month/year buckets in PHP.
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
     * @return array<string, int> Y-m-d => net income
     */
    private function netIncomeByDay(Carbon $from, Carbon $to): array
    {
        $driver = JournalLine::query()->getConnection()->getDriverName();
        $dateExpr = $driver === 'sqlite'
            ? "strftime('%Y-%m-%d', journal_entries.entry_date)"
            : 'DATE_FORMAT(journal_entries.entry_date, \'%Y-%m-%d\')';

        $rows = JournalLine::query()
            ->join('accounts', 'accounts.id', '=', 'journal_lines.account_id')
            ->join('journal_entries', 'journal_entries.id', '=', 'journal_lines.journal_entry_id')
            ->whereIn('accounts.code', ['4000', '4100', '4200', '4300', '4400'])
            ->whereDate('journal_entries.entry_date', '>=', $from->toDateString())
            ->whereDate('journal_entries.entry_date', '<=', $to->toDateString())
            ->whereNull('journal_lines.deleted_at')
            ->whereNull('journal_entries.deleted_at')
            ->selectRaw("{$dateExpr} as bucket, SUM(journal_lines.credit) - SUM(journal_lines.debit) as net")
            ->groupBy('bucket')
            ->pluck('net', 'bucket');

        $out = [];
        foreach ($rows as $bucket => $net) {
            $out[(string) $bucket] = (int) $net;
        }

        return $out;
    }
}
