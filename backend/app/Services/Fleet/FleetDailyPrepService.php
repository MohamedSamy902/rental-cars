<?php

namespace App\Services\Fleet;

use App\Models\Contract;
use App\Models\WorkOrder;
use App\Support\MaintenanceContractLabel;
use Carbon\Carbon;
use Carbon\CarbonPeriod;
use Illuminate\Support\Collection;

/**
 * تجهيز العربيات اليومي — ملخص تسليم / استلام / صيانة
 * لليوم وغداً والأيام الثلاثة التالية (أفق ٥ أيام افتراضياً).
 *
 * صيانة «اليوم»: كل أوامر الشغل المفتوحة / قيد التنفيذ (عربيات عليها صيانة الآن).
 * صيانة الأيام التالية: أوامر مجدولة بـ next_service_on في ذلك اليوم.
 */
class FleetDailyPrepService
{
    /**
     * @return array{
     *   generated_at: string,
     *   horizon_days: int,
     *   days: list<array{
     *     date: string,
     *     label: string,
     *     is_today: bool,
     *     is_tomorrow: bool,
     *     groups: array{
     *       pickups: list<array<string,mixed>>,
     *       returns: list<array<string,mixed>>,
     *       maintenance: list<array<string,mixed>>
     *     },
     *     counts: array{pickups:int,returns:int,maintenance:int,total:int}
     *   }>,
     *   totals: array{pickups:int,returns:int,maintenance:int,total:int}
     * }
     */
    /**
     * @param  Collection<int, WorkOrder>|null  $openWorkOrders
     */
    public function summarize(
        ?Carbon $from = null,
        int $horizonDays = 5,
        bool $includeContracts = true,
        bool $includeCustomers = true,
        ?Collection $openWorkOrders = null,
    ): array {
        $from = ($from ? $from->copy() : now())->timezone(config('app.timezone', 'Africa/Cairo'))->startOfDay();
        $horizonDays = max(1, min(14, $horizonDays));
        $to = $from->copy()->addDays($horizonDays - 1)->endOfDay();
        $todayKey = $from->toDateString();

        $with = ['vehicle:id,brand,model,plate,code'];
        if ($includeCustomers) {
            $with[] = 'customer:id,full_name,phone';
        }

        $contracts = $includeContracts
            ? Contract::query()
                ->with($with)
                ->whereHas('vehicle', fn ($v) => $v->where('is_active', true))
                ->whereIn('status', ['pending', 'approved', 'active'])
                ->where(function ($q) use ($from, $to) {
                    $q->whereBetween('starts_at', [$from, $to])
                        ->orWhereBetween('planned_ends_at', [$from, $to]);
                })
                ->get()
            : collect();

        $workOrders = $openWorkOrders
            ? $openWorkOrders->sortBy('opened_on')->take(200)->values()
            : WorkOrder::query()
                ->with(['vehicle:id,brand,model,plate,code'])
                ->whereHas('vehicle', fn ($v) => $v->where('is_active', true))
                ->whereIn('status', ['open', 'in_progress'])
                ->orderBy('opened_on')
                ->limit(200)
                ->get();

        $days = [];
        $totals = ['pickups' => 0, 'returns' => 0, 'maintenance' => 0, 'total' => 0];
        $period = CarbonPeriod::create($from, $from->copy()->addDays($horizonDays - 1));

        foreach ($period as $day) {
            /** @var Carbon $day */
            $dateKey = $day->toDateString();
            $isToday = $dateKey === $todayKey;
            $pickups = [];
            $returns = [];

            foreach ($contracts as $c) {
                if ($c->starts_at && $c->starts_at->toDateString() === $dateKey && in_array($c->status, ['pending', 'approved'], true)) {
                    $pickups[] = $this->presentContract($c, 'pickup', $includeCustomers);
                }
                if (
                    $c->status === 'active'
                    && $c->planned_ends_at
                    && $c->planned_ends_at->toDateString() === $dateKey
                ) {
                    $returns[] = $this->presentContract($c, 'return', $includeCustomers);
                }
            }

            $maintenance = [];
            foreach ($workOrders as $wo) {
                $serviceOn = $wo->next_service_on?->toDateString();
                $include = $isToday || ($serviceOn !== null && $serviceOn === $dateKey);
                if (! $include) {
                    continue;
                }
                $maintenance[] = $this->presentWorkOrder(
                    $wo,
                    $isToday ? ($wo->opened_on?->toDateString() ?: $dateKey) : $serviceOn,
                    $includeContracts,
                );
            }

            $counts = [
                'pickups' => count($pickups),
                'returns' => count($returns),
                'maintenance' => count($maintenance),
                'total' => count($pickups) + count($returns) + count($maintenance),
            ];
            $totals['pickups'] += $counts['pickups'];
            $totals['returns'] += $counts['returns'];
            $totals['maintenance'] += $counts['maintenance'];
            $totals['total'] += $counts['total'];

            $days[] = [
                'date' => $dateKey,
                'label' => $this->dayLabel($day, $from),
                'is_today' => $isToday,
                'is_tomorrow' => $day->isSameDay($from->copy()->addDay()),
                'groups' => [
                    'pickups' => $pickups,
                    'returns' => $returns,
                    'maintenance' => $maintenance,
                ],
                'counts' => $counts,
            ];
        }

        return [
            'generated_at' => now()->toIso8601String(),
            'horizon_days' => $horizonDays,
            'days' => $days,
            'totals' => $totals,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function presentContract(Contract $c, string $kind, bool $includeCustomers): array
    {
        return [
            'id' => $c->id,
            'kind' => $kind,
            'contract_id' => $c->id,
            'number' => $c->number,
            'status' => $c->status,
            'customer' => $includeCustomers ? $c->customer?->full_name : null,
            'customer_phone' => $includeCustomers ? $c->customer?->phone : null,
            'vehicle' => $c->vehicle ? [
                'id' => $c->vehicle->id,
                'label' => trim(($c->vehicle->brand ?? '').' '.($c->vehicle->model ?? '')),
                'plate' => $c->vehicle->plate,
            ] : null,
            'at' => ($kind === 'pickup' ? $c->starts_at : $c->planned_ends_at)?->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function presentWorkOrder(WorkOrder $wo, ?string $atDate, bool $includeContracts): array
    {
        $title = MaintenanceContractLabel::present($wo->workshop ?: 'أمر شغل', $includeContracts);

        return [
            'id' => $wo->id,
            'kind' => 'maintenance',
            'title' => $title,
            'status' => $wo->status,
            'puts_in_maintenance' => (bool) $wo->puts_in_maintenance,
            'vehicle' => $wo->vehicle ? [
                'id' => $wo->vehicle->id,
                'label' => trim(($wo->vehicle->brand ?? '').' '.($wo->vehicle->model ?? '')),
                'plate' => $wo->vehicle->plate,
            ] : null,
            'at' => $atDate,
            'next_service_on' => $wo->next_service_on?->toDateString(),
            'due_on' => $wo->next_service_on?->toDateString() ?: $atDate,
            'href' => $wo->vehicle_id ? '/maintenance/vehicles/'.$wo->vehicle_id : '/maintenance',
        ];
    }

    private function dayLabel(Carbon $day, Carbon $today): string
    {
        if ($day->isSameDay($today)) {
            return 'اليوم';
        }
        if ($day->isSameDay($today->copy()->addDay())) {
            return 'غداً';
        }

        return $day->locale('ar')->translatedFormat('D j M');
    }
}
