<?php

namespace App\Services\Accounting;

use App\Models\Expense;
use App\Models\Payment;
use App\Models\VehicleProfitMonthSummary;
use App\Models\WorkOrder;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * BE-8: بناء/قراءة ملخص ربحية شهري مشتق بنفس معادلات ProfitabilityService.
 * القراءة التشغيلية لا تُحوَّل هنا إلا عبر config('rpm.use_profit_month_summaries').
 */
class ProfitabilitySnapshotService
{
    public function __construct(private readonly ProfitabilityService $live) {}

    /**
     * يعيد بناء صفوف شهر واحد من التجميع المباشر (لا يمسّ جداول الأعمال).
     *
     * @return array{rows:int,fleet_operating_profit:int}
     */
    public function rebuildMonth(Carbon $monthStart): array
    {
        $monthStart = $monthStart->copy()->startOfMonth();
        $year = (int) $monthStart->format('Y');
        $month = (int) $monthStart->format('n');
        $snap = $this->live->computeMonthSnapshotLive($monthStart);
        $builtAt = now();

        DB::transaction(function () use ($year, $month, $snap, $builtAt) {
            VehicleProfitMonthSummary::query()
                ->where('year', $year)
                ->where('month', $month)
                ->delete();

            $rows = [];
            foreach ($snap['vehicles'] as $vid => $row) {
                $rows[] = [
                    'year' => $year,
                    'month' => $month,
                    'vehicle_id' => (int) $vid,
                    'label' => (string) ($row['label'] ?? ''),
                    'revenue' => (int) $row['revenue'],
                    'maintenance' => (int) $row['maintenance'],
                    'expenses' => (int) $row['expenses'],
                    'operating_profit' => (int) $row['operating_profit'],
                    'built_at' => $builtAt,
                    'created_at' => $builtAt,
                    'updated_at' => $builtAt,
                ];
            }

            // صف غير موزّع (vehicle_id=0) يحفظ ما لا ينسب لعربية حتى يطابق إجمالي اللقطة الحساب المباشر.
            $un = $snap['unattributed'];
            $rows[] = [
                'year' => $year,
                'month' => $month,
                'vehicle_id' => 0,
                'label' => 'غير موزّع على عربية',
                'revenue' => (int) $un['revenue'],
                'maintenance' => (int) $un['maintenance'],
                'expenses' => (int) $un['expenses'],
                'operating_profit' => (int) $un['operating_profit'],
                'built_at' => $builtAt,
                'created_at' => $builtAt,
                'updated_at' => $builtAt,
            ];

            if ($rows !== []) {
                foreach (array_chunk($rows, 200) as $chunk) {
                    VehicleProfitMonthSummary::query()->insert($chunk);
                }
            }
        });

        return [
            'rows' => count($snap['vehicles']),
            'fleet_operating_profit' => (int) $snap['operating_profit'],
        ];
    }

    /**
     * إبطال ملخص الشهر الحالي والسابق + شهر السجل المتأثر (قيمته الحالية والأصلية) بعد كتابة مؤثرة على الربحية،
     * فتعديل بأثر رجعي على شهر قديم لا يترك لقطة قديمة.
     */
    public function invalidateRecentMonths(?Model $model = null): void
    {
        $now = now();
        $months = [
            [(int) $now->format('Y'), (int) $now->format('n')],
            [(int) $now->copy()->subMonth()->format('Y'), (int) $now->copy()->subMonth()->format('n')],
        ];
        foreach ($this->affectedDates($model) as $date) {
            $d = Carbon::parse($date);
            $months[] = [(int) $d->format('Y'), (int) $d->format('n')];
        }
        foreach (array_unique($months, SORT_REGULAR) as [$y, $m]) {
            VehicleProfitMonthSummary::query()->where('year', $y)->where('month', $m)->delete();
        }
    }

    /**
     * @return list<string>
     */
    private function affectedDates(?Model $model): array
    {
        if ($model === null) {
            return [];
        }
        $columns = match (true) {
            $model instanceof Payment => ['paid_at'],
            $model instanceof Expense => ['spent_on'],
            $model instanceof WorkOrder => ['closed_on', 'opened_on'],
            default => [],
        };
        $dates = [];
        foreach ($columns as $column) {
            foreach ([$model->getAttribute($column), $model->getOriginal($column)] as $value) {
                if ($value) {
                    $dates[] = $value instanceof \DateTimeInterface ? $value->format('Y-m-d') : (string) $value;
                }
            }
        }

        return array_values(array_unique($dates));
    }

    /**
     * مقارنة حرفية لكل عربية: ملخص مشتق ≡ تجميع مباشر.
     *
     * @return list<string> قائمة اختلافات (فارغة = تطابق 100٪)
     */
    public function diffAgainstLive(Carbon $monthStart): array
    {
        $monthStart = $monthStart->copy()->startOfMonth();
        $year = (int) $monthStart->format('Y');
        $month = (int) $monthStart->format('n');
        $live = $this->live->computeMonthSnapshotLive($monthStart);
        $storedAll = VehicleProfitMonthSummary::query()
            ->where('year', $year)
            ->where('month', $month)
            ->get()
            ->keyBy('vehicle_id');
        $stored = $storedAll->reject(fn ($row, $vid) => (int) $vid === 0);

        $diffs = [];
        $liveIds = collect($live['vehicles'])->keys()->map(fn ($id) => (int) $id)->sort()->values();
        $storedIds = $stored->keys()->map(fn ($id) => (int) $id)->sort()->values();

        if ($liveIds->all() !== $storedIds->all()) {
            $diffs[] = 'vehicle_id set mismatch';
        }

        foreach ($live['vehicles'] as $vid => $row) {
            $s = $stored->get((int) $vid);
            if ($s === null) {
                $diffs[] = "missing vehicle {$vid}";

                continue;
            }
            foreach (['revenue', 'maintenance', 'expenses', 'operating_profit'] as $field) {
                if ((int) $s->{$field} !== (int) $row[$field]) {
                    $diffs[] = "vehicle {$vid}.{$field}: live={$row[$field]} snap={$s->{$field}}";
                }
            }
        }

        $liveFleetProfit = (int) $live['operating_profit'];
        $fleetFromSnap = (int) $storedAll->sum('operating_profit');
        if ($fleetFromSnap !== $liveFleetProfit) {
            $diffs[] = "fleet operating_profit: live={$liveFleetProfit} snap={$fleetFromSnap}";
        }

        return $diffs;
    }

    /**
     * قراءة اختيارية من الملخص — تُستخدم فقط إن فُعّل العلم بعد البرهان.
     *
     * @return array{label:string,revenue:int,maintenance:int,expenses:int,operating_profit:int,vehicles:array<int,array<string,mixed>>}|null
     */
    public function tryMonthSnapshot(Carbon $monthStart): ?array
    {
        $monthStart = $monthStart->copy()->startOfMonth();
        $year = (int) $monthStart->format('Y');
        $month = (int) $monthStart->format('n');
        $rows = VehicleProfitMonthSummary::query()
            ->where('year', $year)
            ->where('month', $month)
            ->get();

        // لقطة بصيغة قديمة (بلا صف «غير موزّع») لا تُقرأ — يُحسب الشهر حياً حتى يعاد بناؤها.
        if ($rows->isEmpty() || ! $rows->contains(fn ($r) => (int) $r->vehicle_id === 0)) {
            return null;
        }

        $vehicles = [];
        foreach ($rows->reject(fn ($r) => (int) $r->vehicle_id === 0) as $r) {
            $vehicles[(int) $r->vehicle_id] = [
                'vehicle_id' => (int) $r->vehicle_id,
                'label' => (string) $r->label,
                'revenue' => (int) $r->revenue,
                'maintenance' => (int) $r->maintenance,
                'expenses' => (int) $r->expenses,
                'operating_profit' => (int) $r->operating_profit,
            ];
        }

        return [
            'label' => $monthStart->translatedFormat('F Y'),
            'revenue' => (int) $rows->sum('revenue'),
            'maintenance' => (int) $rows->sum('maintenance'),
            'expenses' => (int) $rows->sum('expenses'),
            'operating_profit' => (int) $rows->sum('operating_profit'),
            'vehicles' => $vehicles,
        ];
    }
}
