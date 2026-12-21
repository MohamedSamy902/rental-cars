<?php

namespace App\Services\Maintenance;

use App\Models\InventoryBatch;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\WorkOrder;
use App\Models\WorkOrderLine;
use App\Services\Accounting\AccountingService;
use App\Services\Fleet\VehicleAvailabilityService;
use App\Services\Inventory\FifoConsumptionService;
use App\Services\Notifications\SuperAdminActivityNotifier;
use App\Services\Operations\ExpenseService;
use App\Services\Operations\PettyCashService;
use App\Support\PettyCashSpendGuard;
use Carbon\Carbon;
use DomainException;
use Illuminate\Support\Facades\DB;

class WorkOrderService
{
    public function __construct(
        private readonly FifoConsumptionService $fifo,
        private readonly VehicleAvailabilityService $availability,
        private readonly AccountingService $accounting,
        private readonly PettyCashService $pettyCash,
        private readonly ExpenseService $expenses,
        private readonly SuperAdminActivityNotifier $superAdminAlerts,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     * @param  list<array<string, mixed>>  $lines
     */
    public function open(array $data, array $lines = [], ?int $userId = null): WorkOrder
    {
        return DB::transaction(function () use ($data, $lines, $userId) {
            $vehicle = Vehicle::query()->whereKey($data['vehicle_id'])->lockForUpdate()->firstOrFail();
            if (! $vehicle->is_active) {
                throw new DomainException('العربية غير نشطة ولا تُفتح لها صيانة جديدة.');
            }

            if (! empty($data['puts_in_maintenance'])) {
                $conflicts = $vehicle->contracts()
                    ->where(function ($q) {
                        $q->where('status', 'active')
                            ->orWhere(function ($qq) {
                                $qq->whereIn('status', ['pending', 'approved'])
                                    ->where('planned_ends_at', '>=', now());
                            });
                    })
                    ->get(['id', 'number', 'status'])
                    ->map(fn ($c) => ['id' => $c->id, 'number' => $c->number, 'status' => $c->status])
                    ->all();
                $this->availability->assertCanEnterMaintenance($conflicts, (bool) ($data['force_after_resolution'] ?? false));
                $vehicle->update(['manual_status' => VehicleAvailabilityService::STATUS_MAINTENANCE]);
            }

            $openedAt = isset($data['opened_at'])
                ? Carbon::parse((string) $data['opened_at'])
                : now();

            $order = WorkOrder::query()->create([
                'vehicle_id' => $vehicle->id,
                'workshop' => $data['workshop'] ?? null,
                'opened_on' => $data['opened_on'] ?? $openedAt->toDateString(),
                'opened_at' => $openedAt,
                'odometer' => $data['odometer'],
                'status' => 'open',
                'puts_in_maintenance' => (bool) ($data['puts_in_maintenance'] ?? true),
                'labor_cost' => (int) ($data['labor_cost'] ?? 0),
                'notes' => $data['notes'] ?? null,
                'next_service_on' => $data['next_service_on'] ?? null,
                'next_service_odometer' => isset($data['next_service_odometer'])
                    ? (int) $data['next_service_odometer']
                    : null,
            ]);

            $parts = 0;
            foreach ($lines as $line) {
                $created = $this->addLine($order, $line, $userId);
                $parts += $this->lineMoneyAmount($created);
            }
            $order->update(['parts_cost' => $parts]);
            $order->load(['vehicle', 'lines.inventoryItem']);
            $this->notifyMaintenanceSpend($order, $userId);

            return $order;
        });
    }

    /**
     * @param  array<string, mixed>  $line
     */
    public function addLine(WorkOrder $order, array $line, ?int $userId = null): WorkOrderLine
    {
        $source = $line['part_source'] ?? 'purchase';
        $unitPrice = (int) ($line['unit_price'] ?? 0);
        $qty = (int) ($line['quantity'] ?? 1);
        $fromPetty = (bool) ($line['from_petty_cash'] ?? false);
        $pettyEmployeeId = isset($line['petty_cash_employee_id']) ? (int) $line['petty_cash_employee_id'] : null;
        $pettyAmount = (int) ($line['petty_cash_amount'] ?? 0);

        $itemId = isset($line['inventory_item_id']) ? (int) $line['inventory_item_id'] : null;
        if ($itemId !== null && $itemId < 1) {
            $itemId = null;
        }

        if ($fromPetty && $source !== 'stock') {
            $actor = $userId ? User::query()->find($userId) : null;
            if (! $actor) {
                throw new DomainException('تعذّر التحقق من صلاحية الصرف من العهدة.');
            }
            $pettyEmployeeId = PettyCashSpendGuard::resolveEmployeeId($actor, $pettyEmployeeId);
        }

        if ($source === 'stock') {
            if (! $itemId) {
                throw new DomainException('صنف المخزون مطلوب عند الصرف من المخزون.');
            }
            $batches = InventoryBatch::query()
                ->where('inventory_item_id', $itemId)
                ->where('remaining', '>', 0)
                ->orderBy('received_on')
                ->orderBy('id')
                ->lockForUpdate()
                ->get(['id', 'remaining', 'unit_cost'])
                ->map(fn ($b) => [
                    'id' => $b->id,
                    'remaining' => (float) $b->remaining,
                    'unit_cost' => (float) $b->unit_cost,
                ])
                ->all();

            $alloc = $this->fifo->consume($batches, (float) $qty, true);
            $cost = $this->fifo->totalCost($alloc);
            foreach ($alloc as $a) {
                InventoryBatch::query()->whereKey($a['batch_id'])->decrement('remaining', (int) $a['qty']);
            }
            // Exact FIFO total is authoritative; unit_price is display-only average.
            $total = (int) round($cost);
            $unitPrice = (int) round($cost / max(1, $qty));
        } elseif ($fromPetty) {
            $lineTotal = $unitPrice * $qty;
            $spend = $pettyAmount > 0 ? $pettyAmount : $lineTotal;
            $pettyAmount = $spend;
        }

        $created = WorkOrderLine::query()->create([
            'work_order_id' => $order->id,
            'description' => $line['description'],
            'part_source' => $source,
            'inventory_item_id' => $itemId,
            'quantity' => $qty,
            'unit_price' => $unitPrice,
            'from_petty_cash' => $fromPetty,
            'petty_cash_employee_id' => $pettyEmployeeId,
            'petty_cash_amount' => $pettyAmount,
        ]);

        // Post journals after the line exists so source keys stay unique + idempotent.
        if ($source === 'stock') {
            // Keep exact FIFO cost — do not recompute from rounded unit_price.
            if ($total > 0) {
                $this->accounting->postInventoryUsage(
                    $total,
                    (int) $order->vehicle_id,
                    'صرف مخزون لأمر شغل #'.$order->id,
                    $userId,
                    $order->opened_on?->toDateString() ?? now()->toDateString(),
                    'wol:'.$created->id,
                );
            }
            $created->setAttribute('line_total_override', $total);
        } elseif ($fromPetty && (int) $created->petty_cash_amount > 0) {
            $this->spendFromCustody(
                $pettyEmployeeId,
                (int) $created->petty_cash_amount,
                (int) $order->vehicle_id,
                'شراء قطعة لأمر شغل #'.$order->id,
                $userId,
                $order->opened_on?->toDateString() ?? now()->toDateString(),
                $order->id,
                $created->id,
            );
        }

        return $created;
    }

    public function close(WorkOrder $order): WorkOrder
    {
        if ($order->status === 'closed') {
            return $order->fresh(['vehicle', 'lines']);
        }

        return DB::transaction(function () use ($order) {
            $locked = WorkOrder::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();
            if ($locked->status === 'closed') {
                return $locked->fresh(['vehicle', 'lines']);
            }
            $order = $locked;
            $order->loadMissing('lines');
            $order->update([
                'status' => 'closed',
                'closed_on' => now()->toDateString(),
                'parts_cost' => $order->lines->sum(fn ($l) => $this->lineMoneyAmount($l)),
            ]);

            if ($order->puts_in_maintenance) {
                $stillOpen = WorkOrder::query()
                    ->where('vehicle_id', $order->vehicle_id)
                    ->where('id', '!=', $order->id)
                    ->where('puts_in_maintenance', true)
                    ->whereIn('status', ['open', 'in_progress'])
                    ->exists();
                if (! $stillOpen) {
                    Vehicle::query()->whereKey($order->vehicle_id)->update(['manual_status' => null]);
                }
            }

            return $order->fresh(['vehicle', 'lines']);
        });
    }

    /**
     * Monetary amount for a work-order line. Stock lines use the posted FIFO
     * journal total so rounded unit_price cannot destroy value.
     */
    private function lineMoneyAmount(WorkOrderLine $line): int
    {
        if ($line->part_source === 'stock') {
            if ($line->getAttribute('line_total_override') !== null) {
                return (int) $line->getAttribute('line_total_override');
            }
            $entry = JournalEntry::query()
                ->where('source', 'inventory_usage:wol:'.$line->id)
                ->first();
            if ($entry) {
                return (int) JournalLine::query()
                    ->where('journal_entry_id', $entry->id)
                    ->sum('credit');
            }
        }

        return (int) $line->quantity * (int) $line->unit_price;
    }

    private function notifyMaintenanceSpend(WorkOrder $order, ?int $userId): void
    {
        $parts = (int) $order->parts_cost;
        $labor = (int) $order->labor_cost;
        $total = $parts + $labor;
        if ($total < 1) {
            return;
        }

        $lines = $order->lines->map(function (WorkOrderLine $line) {
            $source = $line->part_source === 'stock' ? 'مخزون' : 'شراء';
            if ($line->part_source !== 'stock' && (bool) ($line->from_petty_cash ?? false)) {
                $source = 'شراء من العهدة';
            }

            return trim((string) $line->description).' · '.$source.' · '.$this->superAdminAlerts->money($this->lineMoneyAmount($line));
        })->filter()->implode(' | ');

        $vehicle = $order->vehicle;
        $body = implode("\n", array_filter([
            'المنفّذ: '.$this->superAdminAlerts->actorLabel($userId),
            'العربية: '.trim(($vehicle?->plate ?? '').' '.($vehicle?->brand ?? '').' '.($vehicle?->model ?? '')),
            'أمر الشغل: #'.$order->id,
            'تكلفة القطع: '.$this->superAdminAlerts->money($parts),
            'المصنعية: '.$this->superAdminAlerts->money($labor),
            'الإجمالي: '.$this->superAdminAlerts->money($total),
            $order->workshop ? 'الورشة: '.$order->workshop : null,
            $order->opened_at ? 'الوقت: '.$order->opened_at->format('Y-m-d H:i') : null,
            $lines !== '' ? 'البنود: '.$lines : null,
            $order->notes ? 'ملاحظات: '.$order->notes : null,
        ]));

        $this->superAdminAlerts->notify(
            $userId,
            'صرف صيانة',
            $body,
            'maintenance',
            (int) $order->vehicle_id,
        );
    }

    private function spendFromCustody(
        ?int $employeeId,
        int $amount,
        int $vehicleId,
        string $notes,
        ?int $userId,
        string $date,
        ?int $workOrderId = null,
        ?int $workOrderLineId = null,
    ): void {
        if (! $employeeId || $employeeId < 1) {
            throw new DomainException('موظف العهدة مطلوب عند الصرف من العهدة.');
        }
        if ($amount <= 0) {
            throw new DomainException('مبلغ العهدة غير صالح.');
        }

        $expense = $this->expenses->mirrorPettySpend([
            'title' => $notes,
            'amount' => $amount,
            'spent_on' => $date,
            'employee_id' => (int) $employeeId,
            'category' => 'صيانة',
            'vehicle_id' => $vehicleId,
            'work_order_id' => $workOrderId,
            'notes' => $workOrderLineId ? ('بند أمر شغل #'.$workOrderLineId) : null,
            'recorded_by' => $userId,
        ], $userId);

        $movement = $this->pettyCash->debit(
            (int) $employeeId,
            $amount,
            $date,
            $notes,
            $userId,
            'work_order',
            $expense->id,
            $workOrderId,
            null,
            true,
        );

        $this->accounting->postCustodySpend(
            $amount,
            '5300',
            $vehicleId,
            $notes,
            $userId,
            $date,
            $workOrderLineId
                ? 'wol:'.$workOrderLineId
                : 'pcm:'.$movement->id,
        );
    }
}
