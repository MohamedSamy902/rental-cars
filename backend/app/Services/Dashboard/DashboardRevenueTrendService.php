<?php

namespace App\Services\Dashboard;

use App\Models\JournalLine;
use Carbon\Carbon;

/**
 * Real recognized revenue series for the home «اتجاه الإيراد» chart
 * (journal net on 4000 + 4100–4400 — same codes as accounts overview).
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

        return [
            'week' => $this->lastDays($today, 7),
            'month' => $this->lastWeeks($today, 4),
            'year' => $this->lastMonths($today, 12),
        ];
    }

    /**
     * @return list<array{label:string,value:int}>
     */
    private function lastDays(Carbon $today, int $days): array
    {
        $start = $today->copy()->subDays($days - 1)->startOfDay();
        $end = $today->copy()->endOfDay();
        $byDay = $this->netIncomeGrouped($start, $end, '%Y-%m-%d');

        $out = [];
        for ($i = 0; $i < $days; $i++) {
            $day = $start->copy()->addDays($i);
            $key = $day->toDateString();
            $out[] = [
                'label' => $day->locale('ar')->translatedFormat('D'),
                'value' => (int) ($byDay[$key] ?? 0),
            ];
        }

        return $out;
    }

    /**
     * @return list<array{label:string,value:int}>
     */
    private function lastWeeks(Carbon $today, int $weeks): array
    {
        $out = [];
        for ($i = $weeks - 1; $i >= 0; $i--) {
            $weekEnd = $today->copy()->subWeeks($i)->endOfDay();
            $weekStart = $weekEnd->copy()->subDays(6)->startOfDay();
            $sum = (int) array_sum($this->netIncomeGrouped($weekStart, $weekEnd, '%Y-%m-%d'));
            $out[] = [
                'label' => 'أسبوع '.($weeks - $i),
                'value' => $sum,
            ];
        }

        return $out;
    }

    /**
     * @return list<array{label:string,value:int}>
     */
    private function lastMonths(Carbon $today, int $months): array
    {
        $start = $today->copy()->startOfMonth()->subMonths($months - 1)->startOfMonth();
        $end = $today->copy()->endOfMonth();
        $byMonth = $this->netIncomeGrouped($start, $end, '%Y-%m');

        $out = [];
        for ($i = 0; $i < $months; $i++) {
            $month = $start->copy()->addMonths($i);
            $key = $month->format('Y-m');
            $out[] = [
                'label' => $month->locale('ar')->translatedFormat('M'),
                'value' => (int) ($byMonth[$key] ?? 0),
            ];
        }

        return $out;
    }

    /**
     * @return array<string, int>
     */
    private function netIncomeGrouped(Carbon $from, Carbon $to, string $format): array
    {
        $driver = JournalLine::query()->getConnection()->getDriverName();
        $dateExpr = $driver === 'sqlite'
            ? "strftime('{$format}', journal_entries.entry_date)"
            : "DATE_FORMAT(journal_entries.entry_date, '{$format}')";

        $rows = JournalLine::query()
            ->join('accounts', 'accounts.id', '=', 'journal_lines.account_id')
            ->join('journal_entries', 'journal_entries.id', '=', 'journal_lines.journal_entry_id')
            ->whereIn('accounts.code', ['4000', '4100', '4200', '4300', '4400'])
            ->whereDate('journal_entries.entry_date', '>=', $from->toDateString())
            ->whereDate('journal_entries.entry_date', '<=', $to->toDateString())
            ->whereNull('journal_lines.deleted_at')
            ->whereNull('journal_entries.deleted_at')
            ->selectRaw("{$dateExpr} as bucket, SUM(journal_lines.credit - journal_lines.debit) as net")
            ->groupBy('bucket')
            ->pluck('net', 'bucket');

        $out = [];
        foreach ($rows as $bucket => $net) {
            $out[(string) $bucket] = (int) $net;
        }

        return $out;
    }
}
