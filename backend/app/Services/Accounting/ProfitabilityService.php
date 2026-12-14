<?php

namespace App\Services\Accounting;

use App\Models\Expense;
use App\Models\Vehicle;
use App\Models\WorkOrder;
use Carbon\Carbon;
use Illuminate\Support\Collection;

class ProfitabilityService
{
    public function __construct(private readonly VehicleReceiptsService $receipts) {}

    /**
     * ربحية التشغيل = **المستلم فعلاً** من العملاء − صيانة − مصروفات السيارة (غير المستلم لا يدخل الربح)
     *
     * @return array<string, mixed>
     */
    /**
     * @param  Collection<int, Vehicle>|null  $activeVehicles
     */
    public function monthOverMonth(?Carbon $anchor = null, $activeVehicles = null): array
    {
        $anchor = ($anchor ?? now())->copy()->startOfMonth();
        $activeVehicles = $activeVehicles ?? Vehicle::query()->where('is_active', true)->get(['id', 'brand', 'model', 'plate']);
        $current = $this->monthSnapshot($anchor, $activeVehicles);
        $previous = $this->monthSnapshot($anchor->copy()->subMonth(), $activeVehicles);

        $delta = $current['operating_profit'] - $previous['operating_profit'];
        $deltaPct = $previous['operating_profit'] == 0
            ? ($current['operating_profit'] > 0 ? 100.0 : 0.0)
            : round(($delta / abs($previous['operating_profit'])) * 100, 2);

        $byVehicle = [];
        $vehicleIds = collect($current['vehicles'])->keys()
            ->merge(collect($previous['vehicles'])->keys())
            ->unique()
            ->values();
        foreach ($vehicleIds as $vid) {
            $cur = $current['vehicles'][$vid] ?? $this->emptyVehicleRow((int) $vid);
            $prev = $previous['vehicles'][$vid] ?? $this->emptyVehicleRow((int) $vid);
            $d = $cur['operating_profit'] - $prev['operating_profit'];
            $dp = $prev['operating_profit'] == 0
                ? ($cur['operating_profit'] > 0 ? 100.0 : 0.0)
                : round(($d / abs($prev['operating_profit'])) * 100, 2);
            $byVehicle[] = [
                'vehicle_id' => (int) $vid,
                'label' => $cur['label'] ?? $prev['label'],
                'current' => $cur,
                'previous' => $prev,
                'delta' => $d,
                'delta_pct' => $dp,
            ];
        }
        usort($byVehicle, fn ($a, $b) => $b['current']['operating_profit'] <=> $a['current']['operating_profit']);

        return [
            'current_month' => $current['label'],
            'previous_month' => $previous['label'],
            'fleet' => [
                'current' => [
                    'revenue' => $current['revenue'],
                    'maintenance' => $current['maintenance'],
                    'expenses' => $current['expenses'],
                    'operating_profit' => $current['operating_profit'],
                ],
                'previous' => [
                    'revenue' => $previous['revenue'],
                    'maintenance' => $previous['maintenance'],
                    'expenses' => $previous['expenses'],
                    'operating_profit' => $previous['operating_profit'],
                ],
                'delta' => $delta,
                'delta_pct' => $deltaPct,
            ],
            'vehicles' => $byVehicle,
        ];
    }

    /**
     * @param  Collection<int, Vehicle>|null  $activeVehicles
     * @return array{label:string,revenue:int,maintenance:int,expenses:int,operating_profit:int,vehicles:array<int,array<string,mixed>>}
     */
    public function monthSnapshot(Carbon $monthStart, $activeVehicles = null): array
    {
        // BE-8: استخدم الملخص المشتق إن وُجد (يُبطل عند الكتابة · يُعاد بناؤه عبر Cron/أمر).
        if ((bool) config('rpm.use_profit_month_summaries', true)) {
            $fromSnap = app(ProfitabilitySnapshotService::class)->tryMonthSnapshot($monthStart);
            if ($fromSnap !== null) {
                return $fromSnap;
            }
        }

        return $this->computeMonthSnapshotLive($monthStart, $activeVehicles);
    }

    /**
     * التجميع المباشر — مصدر الحقيقة لإعادة بناء الملخص المشتق واختبارات التكافؤ.
     *
     * @param  Collection<int, Vehicle>|null  $activeVehicles
     * @return array{label:string,revenue:int,maintenance:int,expenses:int,operating_profit:int,vehicles:array<int,array<string,mixed>>}
     */
    public function computeMonthSnapshotLive(Carbon $monthStart, $activeVehicles = null): array
    {
        $year = (int) $monthStart->format('Y');
        $month = (int) $monthStart->format('n');
        $ym = $monthStart->format('Y-m');
        $from = $monthStart->copy()->startOfMonth();
        $to = $monthStart->copy()->endOfMonth();

        // الإيراد = المستلم فعلاً (قبض − مردود) من حركات النقد الحقيقية — غير المستلم لا يدخل الربح.
        $receivedByVehicle = [];
        foreach ($this->receipts->netByVehicleAndMonth($from->toDateString(), $to->toDateString()) as $vid => $byMonth) {
            $receivedByVehicle[(int) $vid] = (int) ($byMonth[$ym] ?? 0);
        }
        $revenue = (int) array_sum($receivedByVehicle);

        // Attribute each work order once: closed_on month if closed, else opened_on month.
        $workOrders = WorkOrder::query()
            ->where(function ($q) use ($from, $to) {
                $fromDate = $from->toDateString();
                $toDate = $to->toDateString();
                $q->where(function ($closed) use ($fromDate, $toDate) {
                    $closed->whereNotNull('closed_on')
                        ->whereBetween('closed_on', [$fromDate, $toDate]);
                })->orWhere(function ($open) use ($fromDate, $toDate) {
                    $open->whereNull('closed_on')
                        ->whereBetween('opened_on', [$fromDate, $toDate]);
                });
            })
            ->get(['vehicle_id', 'parts_cost', 'labor_cost']);

        $maintenance = (int) $workOrders->sum(fn ($w) => (int) $w->parts_cost + (int) $w->labor_cost);
        $maintenanceByVehicle = [];
        foreach ($workOrders as $w) {
            $vid = (int) $w->vehicle_id;
            $maintenanceByVehicle[$vid] = ($maintenanceByVehicle[$vid] ?? 0)
                + (int) $w->parts_cost
                + (int) $w->labor_cost;
        }

        // مرايا الصيانة محسوبة في parts_cost ومرايا المخزون تُصرف عند الاستهلاك — لا تُعدّ مرة ثانية.
        $expenseRows = Expense::query()
            ->withoutPettyMirrors()
            ->whereBetween('spent_on', [$from->toDateString(), $to->toDateString()])
            ->get(['vehicle_id', 'amount']);
        $expenses = (int) $expenseRows->sum(fn ($e) => (int) $e->amount);
        $expensesByVehicle = [];
        foreach ($expenseRows as $e) {
            if ($e->vehicle_id === null) {
                continue;
            }
            $vid = (int) $e->vehicle_id;
            $expensesByVehicle[$vid] = ($expensesByVehicle[$vid] ?? 0) + (int) $e->amount;
        }

        $fleetVehicles = $activeVehicles ?? Vehicle::query()->where('is_active', true)->get(['id', 'brand', 'model', 'plate']);
        $vehicles = [];
        foreach ($fleetVehicles as $v) {
            $vRev = (int) ($receivedByVehicle[$v->id] ?? 0);
            $vMaint = (int) ($maintenanceByVehicle[$v->id] ?? 0);
            $vExp = (int) ($expensesByVehicle[$v->id] ?? 0);
            $vehicles[$v->id] = [
                'vehicle_id' => $v->id,
                'label' => trim("{$v->brand} {$v->model} · {$v->plate}"),
                'revenue' => $vRev,
                'maintenance' => $vMaint,
                'expenses' => $vExp,
                'operating_profit' => $vRev - $vMaint - $vExp,
            ];
        }

        // مستلم من عربية غير نشطة/مؤرشفة يبقى في إجمالي الأسطول وفي صف مستقل.
        foreach ($receivedByVehicle as $vid => $amount) {
            if ($amount === 0 || isset($vehicles[$vid])) {
                continue;
            }
            $other = Vehicle::withTrashed()->find($vid, ['id', 'brand', 'model', 'plate']);
            $vehicles[$vid] = [
                'vehicle_id' => $vid,
                'label' => $other ? trim("{$other->brand} {$other->model} · {$other->plate}") : "#{$vid}",
                'revenue' => $amount,
                'maintenance' => (int) ($maintenanceByVehicle[$vid] ?? 0),
                'expenses' => (int) ($expensesByVehicle[$vid] ?? 0),
                'operating_profit' => $amount - (int) ($maintenanceByVehicle[$vid] ?? 0) - (int) ($expensesByVehicle[$vid] ?? 0),
            ];
        }

        $attributed = [
            'revenue' => (int) collect($vehicles)->sum('revenue'),
            'maintenance' => (int) collect($vehicles)->sum('maintenance'),
            'expenses' => (int) collect($vehicles)->sum('expenses'),
        ];
        // مصروف بلا عربية وصيانة/مصروف عربيات خارج القائمة — يبقى في إجمالي الأسطول ويُخزَّن في اللقطة كصف مستقل.
        $unattributed = [
            'revenue' => $revenue - $attributed['revenue'],
            'maintenance' => $maintenance - $attributed['maintenance'],
            'expenses' => $expenses - $attributed['expenses'],
        ];
        $unattributed['operating_profit'] = $unattributed['revenue'] - $unattributed['maintenance'] - $unattributed['expenses'];

        return [
            'label' => $monthStart->translatedFormat('F Y'),
            'year' => $year,
            'month' => $month,
            'revenue' => $revenue,
            'maintenance' => $maintenance,
            'expenses' => $expenses,
            'operating_profit' => $revenue - $maintenance - $expenses,
            'vehicles' => $vehicles,
            'unattributed' => $unattributed,
        ];
    }

    /**
     * @return array{vehicle_id:int,label:string,revenue:int,maintenance:int,expenses:int,operating_profit:int}
     */
    private function emptyVehicleRow(int $id): array
    {
        $v = Vehicle::query()->find($id);

        return [
            'vehicle_id' => $id,
            'label' => $v ? trim("{$v->brand} {$v->model} · {$v->plate}") : "#{$id}",
            'revenue' => 0,
            'maintenance' => 0,
            'expenses' => 0,
            'operating_profit' => 0,
        ];
    }
}
