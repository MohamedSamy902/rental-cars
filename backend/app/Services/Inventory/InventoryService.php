<?php

namespace App\Services\Inventory;

use App\Models\InventoryBatch;
use App\Models\InventoryItem;
use App\Models\User;
use App\Services\Accounting\AccountingService;
use App\Services\Operations\ExpenseService;
use App\Services\Operations\PettyCashService;
use App\Support\PettyCashSpendGuard;
use App\Support\SmartSearch;
use DomainException;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

class InventoryService
{
    public function __construct(
        private readonly AccountingService $accounting,
        private readonly PettyCashService $pettyCash,
        private readonly ExpenseService $expenses,
    ) {}

    /**
     * إنشاء صنف؛ إن وُجدت كمية افتتاحية تُنشأ دفعة إدخال في نفس المعاملة.
     *
     * @param  array<string, mixed>  $data
     * @param  array{quantity?: int, unit_cost?: int, received_on?: string, supplier?: string|null, from_petty_cash?: bool, petty_cash_employee_id?: int|null, payment_method?: string|null, reference?: string|null, notes?: string|null}|null  $opening
     */
    public function storeItem(array $data, ?array $opening = null, ?int $userId = null): InventoryItem
    {
        return DB::transaction(function () use ($data, $opening, $userId) {
            if (empty($data['code'])) {
                $data['code'] = $this->nextCode();
            }

            $item = InventoryItem::query()->create($data);

            $qty = (int) ($opening['quantity'] ?? 0);
            if ($qty > 0) {
                $unitCost = (int) ($opening['unit_cost'] ?? 0);
                if ($unitCost < 1) {
                    throw new DomainException('سعر الوحدة مطلوب ويجب أن يكون أكبر من صفر عند إدخال الكمية.');
                }
                $this->receiveBatch([
                    'inventory_item_id' => $item->id,
                    'received_on' => $opening['received_on'] ?? now()->toDateString(),
                    'quantity' => $qty,
                    'unit_cost' => $unitCost,
                    'supplier' => $opening['supplier'] ?? null,
                    'from_petty_cash' => (bool) ($opening['from_petty_cash'] ?? false),
                    'petty_cash_employee_id' => $opening['petty_cash_employee_id'] ?? null,
                    'payment_method' => $opening['payment_method'] ?? null,
                    'reference' => $opening['reference'] ?? null,
                    'notes' => $opening['notes'] ?? null,
                ], $userId);
            }

            return $item->fresh(['batches']) ?? $item;
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function updateItem(InventoryItem $item, array $data): InventoryItem
    {
        if (array_key_exists('code', $data) && ($data['code'] === null || $data['code'] === '')) {
            unset($data['code']);
        }

        $item->update($data);

        return $item->fresh() ?? $item;
    }

    public function nextCode(): string
    {
        $max = InventoryItem::query()
            ->where('code', 'like', 'INV-%')
            ->pluck('code')
            ->map(function (string $code) {
                if (preg_match('/^INV-(\d+)$/', $code, $m)) {
                    return (int) $m[1];
                }

                return 0;
            })
            ->max() ?? 0;

        return 'INV-'.str_pad((string) ($max + 1), 4, '0', STR_PAD_LEFT);
    }

    /**
     * تصنيفات المخزون: افتراضيات + المستخدمة فعلياً في الأصناف.
     *
     * @return list<string>
     */
    public function categoryOptions(): array
    {
        return $this->mergeCatalogOptions(
            ['زيوت', 'فلاتر', 'فرامل', 'سوائل', 'إطارات', 'كهرباء', 'هياكل', 'قطع غيار', 'أخرى'],
            InventoryItem::query()->whereNotNull('category')->where('category', '!=', '')->distinct()->orderBy('category')->pluck('category')->all(),
        );
    }

    /**
     * وحدات القياس: افتراضيات + المستخدمة فعلياً.
     *
     * @return list<string>
     */
    public function unitOptions(): array
    {
        return $this->mergeCatalogOptions(
            ['لتر', 'قطعة', 'طقم', 'زوج', 'علبة', 'متر', 'كجم', 'جالون'],
            InventoryItem::query()->whereNotNull('unit')->where('unit', '!=', '')->distinct()->orderBy('unit')->pluck('unit')->all(),
        );
    }

    /**
     * @param  list<string>  $defaults
     * @param  list<string>  $used
     * @return list<string>
     */
    private function mergeCatalogOptions(array $defaults, array $used): array
    {
        $out = [];
        $seen = [];
        foreach ([...$defaults, ...$used] as $value) {
            $trimmed = trim((string) $value);
            if ($trimmed === '' || isset($seen[$trimmed])) {
                continue;
            }
            $seen[$trimmed] = true;
            $out[] = $trimmed;
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function receiveBatch(array $data, ?int $userId = null): InventoryBatch
    {
        return DB::transaction(function () use ($data, $userId) {
            $fromPetty = (bool) ($data['from_petty_cash'] ?? false);
            $employeeId = isset($data['petty_cash_employee_id']) ? (int) $data['petty_cash_employee_id'] : 0;
            if ($fromPetty) {
                $actor = $userId ? User::query()->find($userId) : null;
                if (! $actor) {
                    throw new DomainException('تعذّر التحقق من صلاحية الصرف من العهدة.');
                }
                $employeeId = PettyCashSpendGuard::resolveEmployeeId(
                    $actor,
                    $employeeId > 0 ? $employeeId : null,
                );
            }

            $batch = InventoryBatch::query()->create([
                ...$data,
                'remaining' => $data['quantity'],
                'recorded_by' => $userId,
                'from_petty_cash' => $fromPetty,
                'petty_cash_employee_id' => $fromPetty ? $employeeId : null,
            ]);
            $total = (int) $batch->quantity * (int) $batch->unit_cost;
            if ($total > 0) {
                $day = $batch->received_on?->toDateString() ?? now()->toDateString();
                if ($fromPetty) {
                    $expense = $this->expenses->mirrorPettySpend([
                        'title' => 'شراء مخزون دفعة #'.$batch->id,
                        'amount' => $total,
                        'spent_on' => $day,
                        'employee_id' => $employeeId,
                        'category' => 'مخزون',
                        'notes' => $batch->supplier ? ('مورد: '.$batch->supplier) : null,
                        'recorded_by' => $userId,
                    ], $userId);
                    $this->pettyCash->debit(
                        $employeeId,
                        $total,
                        $day,
                        'شراء مخزون دفعة #'.$batch->id,
                        $userId,
                        'inventory_batch',
                        $expense->id,
                        null,
                        'رصيد العهدة غير كافٍ لشراء المخزون.',
                    );
                    $this->pettyCash->notifyEmployeeCustodySpend(
                        $userId,
                        $employeeId,
                        $total,
                        'صرف عهدة لشراء مخزون',
                        'دفعة مخزون #'.$batch->id.($batch->supplier ? ' · مورد: '.$batch->supplier : ''),
                        $day,
                    );
                }
                $this->accounting->postInventoryReceipt(
                    'inventory_receipt:'.$batch->id,
                    $total,
                    $day,
                    $userId,
                    $fromPetty,
                    $batch->payment_method,
                );
            }

            return $batch;
        });
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function catalog(): array
    {
        return $this->catalogPage(10000, 1)->items();
    }

    public function catalogPage(int $perPage, int $page, ?string $search = null): LengthAwarePaginator
    {
        $q = InventoryItem::query()->with('batches')->latest('id');
        if ($search !== null && trim($search) !== '') {
            SmartSearch::constrain($q, ['name', 'code', 'category'], $search);
        }
        $rows = $q->paginate($perPage, ['*'], 'page', $page);
        $rows->setCollection($rows->getCollection()->map(fn (InventoryItem $item) => $this->presentItem($item)));

        return $rows;
    }

    /**
     * @return array<string, mixed>
     */
    public function present(InventoryItem $item): array
    {
        if (! $item->relationLoaded('batches')) {
            $item->load('batches');
        }

        return $this->presentItem($item);
    }

    /**
     * @return array<string, mixed>
     */
    private function presentItem(InventoryItem $item): array
    {
        $remaining = $item->remainingQuantity();
        $nextBatch = $item->batches
            ->filter(fn ($b) => (float) $b->remaining > 0)
            ->sortBy([
                ['received_on', 'asc'],
                ['id', 'asc'],
            ])
            ->first();

        return [
            'id' => $item->id,
            'code' => $item->code,
            'name' => $item->name,
            'category' => $item->category,
            'unit' => $item->unit,
            'reorder_level' => $item->reorder_level,
            'remaining' => $remaining,
            'unit_cost' => $nextBatch ? (int) $nextBatch->unit_cost : null,
            'is_low' => $remaining <= $item->reorder_level,
        ];
    }
}
