<?php

namespace App\Services\Dashboard;

use App\Models\Contract;
use App\Models\InventoryItem;
use App\Models\Payment;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\VehicleDocument;
use App\Models\Violation;
use App\Models\WorkOrder;
use App\Services\Contracts\ContractLedgerMath;
use App\Support\MaintenanceContractLabel;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * مهام تشغيلية للوحة اليوم — مفلترة بصلاحيات المستخدم الحالي.
 */
class HomeImportantTasksService
{
    public const LICENSE_LEAD_DAYS = 30;

    public const SIM_LEAD_DAYS = 14;

    public const OWNER_AGREEMENT_LEAD_DAYS = 30;

    public const MAINTENANCE_LEAD_DAYS = 7;

    /** متوافق مع DueNotificationService::LEAD_DAYS */
    public const BALANCE_LEAD_DAYS = 2;

    public const LIMIT = 20;

    public function __construct(
        private readonly ContractLedgerMath $ledgerMath,
    ) {}

    /**
     * @return list<array{
     *   id: string,
     *   rule: string,
     *   severity: 'critical'|'warning'|'info',
     *   title: string,
     *   subtitle: string,
     *   href: string,
     *   due_on: string|null
     * }>
     */
    /**
     * @param  array{
     *   open_work_orders?: Collection<int, WorkOrder>,
     *   low_stock_items?: Collection<int, InventoryItem>,
     *   open_violations?: Collection<int, Violation>,
     *   fleet_vehicles?: Collection<int, Vehicle>
     * }  $preloaded
     */
    public function forUser(User $user, array $preloaded = []): array
    {
        $items = [];
        $fleet = $preloaded['fleet_vehicles'] ?? null;
        $showCustomer = $this->can($user, 'customers.view');

        // تحصيل المتبقي أولاً — أهم بند تشغيلي يومي.
        if ($this->can($user, 'contracts.view') || $this->can($user, 'payments.view')) {
            $items = array_merge($items, $this->contractBalanceTasks($showCustomer));
        }
        if ($this->can($user, 'contracts.view')) {
            $items = array_merge($items, $this->contractTasks($showCustomer));
        }
        if ($this->can($user, 'maintenance.view') || $this->can($user, 'vehicles.view')) {
            $items = array_merge($items, $this->maintenanceTasks(
                $this->can($user, 'contracts.view'),
                $preloaded['open_work_orders'] ?? null,
            ));
        }
        if ($this->can($user, 'vehicles.view')) {
            $items = array_merge($items, $this->licenseTasks());
            $items = array_merge($items, $this->simRechargeTasks($fleet));
        }
        if ($this->can($user, 'vehicles.view') || $this->can($user, 'owners.view')) {
            $items = array_merge($items, $this->ownerAgreementTasks(
                $this->can($user, 'owners.view'),
                $fleet,
            ));
        }
        if ($this->can($user, 'violations.view')) {
            $items = array_merge($items, $this->violationTasks($preloaded['open_violations'] ?? null));
        }
        if ($this->can($user, 'inventory.view')) {
            $items = array_merge($items, $this->lowStockTasks($preloaded['low_stock_items'] ?? null));
        }

        usort($items, function (array $a, array $b) {
            // متبقي العقد دائماً فوق باقي المهام.
            $moneyA = ($a['rule'] ?? '') === 'contract_balance' ? 0 : 1;
            $moneyB = ($b['rule'] ?? '') === 'contract_balance' ? 0 : 1;
            if ($moneyA !== $moneyB) {
                return $moneyA <=> $moneyB;
            }
            $rank = ['critical' => 0, 'warning' => 1, 'info' => 2];
            $sa = $rank[$a['severity']] ?? 9;
            $sb = $rank[$b['severity']] ?? 9;
            if ($sa !== $sb) {
                return $sa <=> $sb;
            }
            $da = $a['due_on'] ?? '9999-12-31';
            $db = $b['due_on'] ?? '9999-12-31';

            return $da <=> $db;
        });

        return array_slice($items, 0, self::LIMIT);
    }

    private function can(User $user, string $permission): bool
    {
        return $user->hasPermission($permission);
    }

    /**
     * متبقي إيجار مستحق التحصيل — يظهر يومياً من قبل الموعد بيومين حتى السداد.
     *
     * @return list<array<string, mixed>>
     */
    private function contractBalanceTasks(bool $showCustomer): array
    {
        $items = [];
        $with = $showCustomer
            ? ['customer:id,full_name', 'vehicle:id,brand,model,plate']
            : ['vehicle:id,brand,model,plate'];

        $horizon = now()->copy()->startOfDay()->addDays(self::BALANCE_LEAD_DAYS)->toDateString();
        $endHorizon = now()->copy()->addDays(self::BALANCE_LEAD_DAYS);

        $pool = Contract::query()
            ->with($with)
            ->whereIn('status', ['pending', 'approved', 'active', 'completed'])
            ->where(function ($q) use ($horizon, $endHorizon) {
                $q->where(function ($due) use ($horizon) {
                    $due->whereNotNull('balance_due_on')
                        ->whereDate('balance_due_on', '<=', $horizon);
                })->orWhere(function ($near) use ($endHorizon) {
                    $near->whereNull('balance_due_on')
                        ->where(function ($inner) use ($endHorizon) {
                            $inner->whereNotNull('final_total')
                                ->orWhere('status', 'completed')
                                ->orWhere(function ($activeNear) use ($endHorizon) {
                                    $activeNear->where('status', 'active')
                                        ->where('planned_ends_at', '<=', $endHorizon);
                                });
                        });
                });
            })
            ->orderByRaw('CASE WHEN balance_due_on IS NULL THEN 1 ELSE 0 END')
            ->orderBy('balance_due_on')
            ->limit(40)
            ->get();

        if ($pool->isEmpty()) {
            return [];
        }

        $nets = Payment::query()
            ->where('link_type', 'contract')
            ->whereIn('link_id', $pool->pluck('id'))
            ->groupBy('link_id')
            ->selectRaw("link_id, SUM(CASE WHEN direction = 'in' THEN amount ELSE -amount END) as net")
            ->pluck('net', 'link_id')
            ->mapWithKeys(fn ($net, $id) => [(int) $id => (int) $net]);

        $today = now()->copy()->startOfDay();
        foreach ($pool as $c) {
            $obligation = max(0, $this->ledgerMath->chargeTotal($c));
            $balance = $obligation - (int) ($nets[$c->id] ?? 0);
            if ($obligation < 1 || $balance < 1) {
                continue;
            }

            $dueOn = $c->balance_due_on?->toDateString();
            $overdue = $dueOn !== null && Carbon::parse($dueOn)->startOfDay()->lt($today);
            $severity = ($overdue || ($dueOn !== null && Carbon::parse($dueOn)->startOfDay()->lte($today)))
                ? 'critical'
                : 'warning';

            $who = $showCustomer ? ($c->customer?->full_name ?? 'عميل') : 'عميل';
            $money = number_format($balance, 0, '.', ',').' ج.م';
            $items[] = $this->item(
                'contract_balance:'.$c->id,
                'contract_balance',
                $severity,
                ($overdue ? 'تحصيل متبقي متأخر · ' : 'تحصيل متبقي · ').$c->number,
                $who.' · متبقي '.$money
                    .($dueOn ? ' · استحقاق '.$dueOn : '')
                    .' · '.trim(($c->vehicle?->brand ?? '').' '.($c->vehicle?->model ?? ''))
                    .' · '.($c->vehicle?->plate ?? ''),
                '/contracts/'.$c->id,
                $dueOn ?? $c->planned_ends_at?->toDateString(),
            );
            if (count($items) >= 10) {
                break;
            }
        }

        return $items;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function contractTasks(bool $showCustomer): array
    {
        $items = [];
        $with = $showCustomer
            ? ['customer:id,full_name', 'vehicle:id,brand,model,plate']
            : ['vehicle:id,brand,model,plate'];

        $now = now();
        $today = today()->toDateString();
        // استعلام واحد يغطي الأربع سلال · نفس الحدود والترتيب في الذاكرة.
        $pool = Contract::query()
            ->with($with)
            ->where(function ($q) use ($now, $today) {
                $q->where(function ($qq) use ($now) {
                    $qq->where('status', 'active')->where('planned_ends_at', '<', $now);
                })->orWhere('status', 'pending')
                    ->orWhere(function ($qq) use ($today) {
                        $qq->where('status', 'approved')->whereDate('starts_at', $today);
                    })->orWhere(function ($qq) use ($now, $today) {
                        $qq->where('status', 'active')
                            ->whereDate('planned_ends_at', $today)
                            ->where('planned_ends_at', '>=', $now);
                    });
            })
            ->get();

        $overdue = $pool->filter(fn (Contract $c) => $c->status === 'active' && $c->planned_ends_at < $now)
            ->sortBy('planned_ends_at')->take(8);
        foreach ($overdue as $c) {
            $items[] = $this->item(
                'contract_overdue:'.$c->id,
                'contract_overdue',
                'critical',
                'استلام متأخر · '.$c->number,
                $this->contractSubtitle($c, $showCustomer),
                '/contracts/'.$c->id,
                $c->planned_ends_at?->toDateString(),
            );
        }

        $pending = $pool->filter(fn (Contract $c) => $c->status === 'pending')
            ->sortBy('starts_at')->take(6);
        foreach ($pending as $c) {
            $items[] = $this->item(
                'contract_pending:'.$c->id,
                'contract_pending',
                'critical',
                'اعتماد حجز معلّق · '.$c->number,
                $this->contractSubtitle($c, $showCustomer),
                '/contracts/'.$c->id,
                $c->starts_at?->toDateString(),
            );
        }

        $pickups = $pool->filter(fn (Contract $c) => $c->status === 'approved'
            && $c->starts_at?->toDateString() === $today)
            ->sortBy('starts_at')->take(6);
        foreach ($pickups as $c) {
            $items[] = $this->item(
                'contract_pickup:'.$c->id,
                'contract_pickup',
                'warning',
                'تسليم اليوم · '.$c->number,
                $this->contractSubtitle($c, $showCustomer),
                '/contracts/'.$c->id,
                $c->starts_at?->toDateString(),
            );
        }

        $returns = $pool->filter(fn (Contract $c) => $c->status === 'active'
            && $c->planned_ends_at?->toDateString() === $today
            && $c->planned_ends_at >= $now)
            ->sortBy('planned_ends_at')->take(6);
        foreach ($returns as $c) {
            $items[] = $this->item(
                'contract_return:'.$c->id,
                'contract_return',
                'warning',
                'استلام اليوم · '.$c->number,
                $this->contractSubtitle($c, $showCustomer),
                '/contracts/'.$c->id,
                $c->planned_ends_at?->toDateString(),
            );
        }

        return $items;
    }

    /**
     * @return list<array<string, mixed>>
     */
    /**
     * @param  Collection<int, WorkOrder>|null  $openWorkOrders
     */
    private function maintenanceTasks(bool $showContracts, ?Collection $openWorkOrders = null): array
    {
        $items = [];

        $open = $openWorkOrders
            ? $openWorkOrders
                ->sortBy([
                    ['puts_in_maintenance', 'desc'],
                    ['opened_on', 'asc'],
                ])
                ->take(8)
                ->values()
            : WorkOrder::query()
                ->with('vehicle:id,plate,brand,model')
                ->whereIn('status', ['open', 'in_progress'])
                ->orderByDesc('puts_in_maintenance')
                ->orderBy('opened_on')
                ->limit(8)
                ->get();
        foreach ($open as $wo) {
            $label = $wo->vehicle?->plate ?: ('#'.$wo->id);
            $blocking = (bool) $wo->puts_in_maintenance;
            $items[] = $this->item(
                'work_order:'.$wo->id,
                'work_order_open',
                $blocking ? 'critical' : 'warning',
                ($blocking ? 'صيانة موقّفة للعربية · ' : 'أمر شغل مفتوح · ').$label,
                trim(($wo->vehicle?->brand ?? '').' '.($wo->vehicle?->model ?? '').' · '.(MaintenanceContractLabel::present($wo->workshop, $showContracts) ?: 'ورشة')),
                '/maintenance',
                $wo->opened_on?->toDateString(),
            );
        }

        $deadline = now()->addDays(self::MAINTENANCE_LEAD_DAYS)->toDateString();
        $due = WorkOrder::query()
            ->with('vehicle:id,plate,brand,model')
            ->where('status', 'closed')
            ->whereNotNull('next_service_on')
            ->whereDate('next_service_on', '<=', $deadline)
            ->orderBy('next_service_on')
            ->limit(8)
            ->get();
        foreach ($due as $wo) {
            $label = $wo->vehicle?->plate ?: ('#'.$wo->id);
            $on = $wo->next_service_on?->toDateString();
            $severity = $on && $on < now()->toDateString() ? 'critical' : 'warning';
            $items[] = $this->item(
                'maintenance_due:'.$wo->id,
                'maintenance_due',
                $severity,
                'صيانة مستحقة · '.$label,
                'الموعد '.($on ?: '—').($wo->next_service_odometer ? ' · عداد '.$wo->next_service_odometer : ''),
                $wo->vehicle_id ? '/vehicles/'.$wo->vehicle_id : '/maintenance',
                $on,
            );
        }

        return $items;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function licenseTasks(): array
    {
        $deadline = now()->addDays(self::LICENSE_LEAD_DAYS)->toDateString();
        $docs = VehicleDocument::query()
            ->with('vehicle:id,plate,brand,model')
            ->where(function ($q) {
                $q->where('type', 'رخصة تسيير')
                    ->orWhere('type', 'like', '%رخص%')
                    ->orWhere('type', 'like', '%license%');
            })
            ->whereNotNull('expires_on')
            ->whereDate('expires_on', '<=', $deadline)
            ->orderBy('expires_on')
            ->limit(10)
            ->get();

        $items = [];
        foreach ($docs as $doc) {
            $plate = $doc->vehicle?->plate ?: 'عربية';
            $on = $doc->expires_on?->toDateString();
            $severity = $on && $on < now()->toDateString() ? 'critical' : 'warning';
            $items[] = $this->item(
                'license:'.$doc->id,
                'license_expiring',
                $severity,
                'رخصة تسيير قاربت الانتهاء · '.$plate,
                'تنتهي '.($on ?: '—').' · '.trim(($doc->vehicle?->brand ?? '').' '.($doc->vehicle?->model ?? '')),
                $doc->vehicle_id ? '/vehicles/'.$doc->vehicle_id : '/vehicles?tab=license_expiring',
                $on,
            );
        }

        return $items;
    }

    /**
     * @param  Collection<int, Vehicle>|null  $fleet
     * @return list<array<string, mixed>>
     */
    private function simRechargeTasks(?Collection $fleet = null): array
    {
        $deadline = now()->addDays(self::SIM_LEAD_DAYS)->toDateString();
        $vehicles = $fleet
            ? $fleet
                ->filter(function (Vehicle $v) use ($deadline) {
                    $on = $v->tracker_sim_next_recharge_on?->toDateString();

                    return $on !== null && $on <= $deadline;
                })
                ->sortBy(fn (Vehicle $v) => $v->tracker_sim_next_recharge_on?->toDateString() ?? '9999-12-31')
                ->take(8)
                ->values()
            : Vehicle::query()
                ->where('is_active', true)
                ->whereNotNull('tracker_sim_next_recharge_on')
                ->whereDate('tracker_sim_next_recharge_on', '<=', $deadline)
                ->orderBy('tracker_sim_next_recharge_on')
                ->limit(8)
                ->get(['id', 'plate', 'brand', 'model', 'tracker_sim_number', 'tracker_sim_next_recharge_on', 'tracker_sim_last_recharged_on']);

        $items = [];
        foreach ($vehicles as $v) {
            $on = $v->tracker_sim_next_recharge_on?->toDateString();
            $severity = $on && $on < now()->toDateString() ? 'critical' : 'warning';
            $sim = $v->tracker_sim_number ? 'شريحة '.$v->tracker_sim_number : 'بلا رقم شريحة';
            $items[] = $this->item(
                'sim:'.$v->id,
                'sim_recharge',
                $severity,
                'شحن شريحة تتبع · '.$v->plate,
                $sim.' · القادم '.($on ?: '—'),
                '/vehicles?tab=sim_recharge',
                $on,
            );
        }

        return $items;
    }

    /**
     * @param  Collection<int, Vehicle>|null  $fleet
     * @return list<array<string, mixed>>
     */
    private function ownerAgreementTasks(bool $showOwner, ?Collection $fleet = null): array
    {
        $deadline = now()->addDays(self::OWNER_AGREEMENT_LEAD_DAYS)->toDateString();
        if ($fleet) {
            $vehicles = $fleet
                ->filter(function (Vehicle $v) use ($deadline) {
                    $on = $v->owner_agreement_ends_on?->toDateString();

                    return $on !== null && $on <= $deadline;
                })
                ->sortBy(fn (Vehicle $v) => $v->owner_agreement_ends_on?->toDateString() ?? '9999-12-31')
                ->take(8)
                ->values();
            if ($showOwner && $vehicles->isNotEmpty()) {
                $vehicles->loadMissing('owner:id,full_name');
            }
        } else {
            $vehicles = Vehicle::query()
                ->when($showOwner, fn ($q) => $q->with('owner:id,full_name'))
                ->where('is_active', true)
                ->whereNotNull('owner_agreement_ends_on')
                ->whereDate('owner_agreement_ends_on', '<=', $deadline)
                ->orderBy('owner_agreement_ends_on')
                ->limit(8)
                ->get([
                    'id', 'plate', 'brand', 'model', 'owner_id',
                    'owner_agreement_starts_on', 'owner_agreement_ends_on',
                ]);
        }

        $items = [];
        foreach ($vehicles as $v) {
            $on = $v->owner_agreement_ends_on?->toDateString();
            $severity = $on && $on < now()->toDateString() ? 'critical' : 'warning';
            $owner = $showOwner ? ($v->owner?->full_name ?: 'مالك') : 'مالك';
            $items[] = $this->item(
                'owner_agreement:'.$v->id,
                'owner_agreement_end',
                $severity,
                'عقد مالك ينتهي · '.$v->plate,
                $owner.' · نهاية '.($on ?: '—'),
                '/vehicles?tab=owner_agreement_expiring',
                $on,
            );
        }

        return $items;
    }

    /**
     * @return list<array<string, mixed>>
     */
    /**
     * @param  Collection<int, Violation>|null  $preloaded
     */
    private function violationTasks(?Collection $preloaded = null): array
    {
        $rows = $preloaded
            ? $preloaded->sortByDesc('occurred_at')->take(6)->values()
            : Violation::query()
                ->with('vehicle:id,plate')
                ->whereNotIn('status', ['paid', 'confirmed'])
                ->orderByDesc('occurred_at')
                ->limit(6)
                ->get();

        $items = [];
        foreach ($rows as $v) {
            $plate = $v->vehicle?->plate ?: 'عربية';
            $items[] = $this->item(
                'violation:'.$v->id,
                'violation_open',
                'warning',
                'مخالفة مفتوحة · '.$plate,
                'مبلغ '.(int) $v->amount.' · '.($v->occurred_at?->toDateString() ?: '—'),
                '/violations',
                $v->occurred_at?->toDateString(),
            );
        }

        return $items;
    }

    /**
     * @return list<array<string, mixed>>
     */
    /**
     * @param  Collection<int, InventoryItem>|null  $preloadedLow
     */
    private function lowStockTasks(?Collection $preloadedLow = null): array
    {
        $items = [];
        $rows = $preloadedLow
            ? $preloadedLow->sortBy('name')->take(6)->values()
            : InventoryItem::query()
                ->where('is_active', true)
                ->withSum('batches as remaining_sum', 'remaining')
                ->orderBy('name')
                ->limit(40)
                ->get()
                ->filter(fn (InventoryItem $item) => (int) ($item->remaining_sum ?? 0) <= (int) $item->reorder_level)
                ->take(6);

        foreach ($rows as $item) {
            $remaining = (int) ($item->remaining_sum ?? 0);
            $items[] = $this->item(
                'stock:'.$item->id,
                'low_stock',
                'warning',
                'نقص مخزون · '.$item->name,
                'المتبقي '.$remaining.' · حد التنبيه '.(int) $item->reorder_level,
                '/inventory',
                null,
            );
        }

        return $items;
    }

    private function contractSubtitle(Contract $c, bool $showCustomer): string
    {
        $who = $showCustomer ? ($c->customer?->full_name ?? 'عميل') : 'عميل';

        return trim(
            $who
            .' · '
            .trim(($c->vehicle?->brand ?? '').' '.($c->vehicle?->model ?? ''))
            .' · '
            .($c->vehicle?->plate ?? '')
        );
    }

    /**
     * @return array{
     *   id: string,
     *   rule: string,
     *   severity: string,
     *   title: string,
     *   subtitle: string,
     *   href: string,
     *   due_on: string|null
     * }
     */
    private function item(
        string $id,
        string $rule,
        string $severity,
        string $title,
        string $subtitle,
        string $href,
        ?string $dueOn,
    ): array {
        return [
            'id' => $id,
            'rule' => $rule,
            'severity' => $severity,
            'title' => $title,
            'subtitle' => $subtitle,
            'href' => $href,
            'due_on' => $dueOn,
        ];
    }
}
