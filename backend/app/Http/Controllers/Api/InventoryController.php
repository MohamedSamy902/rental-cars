<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\InventoryItem;
use App\Services\Inventory\InventoryService;
use App\Support\PaginationInput;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class InventoryController extends Controller
{
    public function __construct(private readonly InventoryService $inventory) {}

    public function index(Request $request): JsonResponse
    {
        $perPage = PaginationInput::perPage($request, 50, PaginationInput::MAX_PER_PAGE);
        $page = PaginationInput::page($request);
        $search = $request->string('search')->toString() ?: null;
        $rows = $this->inventory->catalogPage($perPage, $page, $search);

        return response()->json([
            'data' => $rows->items(),
            'meta' => [
                'current_page' => $rows->currentPage(),
                'last_page' => $rows->lastPage(),
                'total' => $rows->total(),
            ],
        ]);
    }

    public function catalogs(): JsonResponse
    {
        return response()->json([
            'data' => [
                'categories' => $this->inventory->categoryOptions(),
                'units' => $this->inventory->unitOptions(),
            ],
        ]);
    }

    public function storeItem(Request $request): JsonResponse
    {
        $data = $request->validate([
            'code' => ['nullable', 'string', 'max:50', 'unique:inventory_items,code'],
            'name' => ['required', 'string'],
            'category' => ['required', 'string'],
            'unit' => ['required', 'string'],
            'reorder_level' => ['required', 'integer', 'min:0'],
            'location' => ['nullable', 'string'],
            'notes' => ['nullable', 'string'],
            // كمية افتتاحية اختيارية في الـ API؛ الواجهة ترسلها دائماً مع سعر الوحدة.
            'quantity' => ['nullable', 'integer', 'min:1'],
            'unit_cost' => ['nullable', 'integer', 'min:1', 'required_with:quantity'],
            'received_on' => ['nullable', 'date'],
            'supplier' => ['nullable', 'string'],
            'payment_method' => ['nullable', 'string'],
            'from_petty_cash' => ['nullable', 'boolean'],
            'petty_cash_employee_id' => ['nullable', 'integer', 'exists:employees,id', 'required_if:from_petty_cash,true,1'],
        ], [
            'quantity.min' => 'الكمية يجب أن تكون ١ على الأقل.',
            'unit_cost.required_with' => 'سعر الوحدة مطلوب عند إدخال الكمية.',
            'unit_cost.min' => 'سعر الوحدة مطلوب ويجب أن يكون أكبر من صفر.',
            'petty_cash_employee_id.required_if' => 'شراء المخزون من العهدة يتطلب تحديد الموظف.',
        ], [
            'code' => 'الكود',
            'name' => 'الاسم',
            'category' => 'التصنيف',
            'unit' => 'وحدة القياس',
            'reorder_level' => 'حد التنبيه',
            'quantity' => 'الكمية',
            'unit_cost' => 'سعر الوحدة',
            'petty_cash_employee_id' => 'موظف العهدة',
        ]);

        if (array_key_exists('code', $data) && ($data['code'] === null || $data['code'] === '')) {
            unset($data['code']);
        }

        $opening = null;
        if (! empty($data['quantity'])) {
            $opening = [
                'quantity' => (int) $data['quantity'],
                'unit_cost' => (int) $data['unit_cost'],
                'received_on' => $data['received_on'] ?? now()->toDateString(),
                'supplier' => $data['supplier'] ?? null,
                'payment_method' => $data['payment_method'] ?? null,
                'from_petty_cash' => (bool) ($data['from_petty_cash'] ?? false),
                'petty_cash_employee_id' => $data['petty_cash_employee_id'] ?? null,
            ];
        }
        unset(
            $data['quantity'],
            $data['unit_cost'],
            $data['received_on'],
            $data['supplier'],
            $data['payment_method'],
            $data['from_petty_cash'],
            $data['petty_cash_employee_id'],
        );

        try {
            $item = $this->inventory->storeItem($data, $opening, $request->user()?->id);
        } catch (\DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json([
            'data' => $this->inventory->present($item->load('batches')),
            'message' => $opening ? 'تم إضافة الصنف مع الكمية.' : 'تم إضافة الصنف.',
        ], 201);
    }

    public function updateItem(Request $request, InventoryItem $item): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string'],
            'category' => ['required', 'string'],
            'unit' => ['required', 'string'],
            'reorder_level' => ['required', 'integer', 'min:0'],
            'location' => ['nullable', 'string'],
            'notes' => ['nullable', 'string'],
        ], [], [
            'name' => 'الاسم',
            'category' => 'التصنيف',
            'unit' => 'وحدة القياس',
            'reorder_level' => 'حد التنبيه',
        ]);

        // Codes are system-owned and never editable after creation.
        unset($data['code']);

        $item = $this->inventory->updateItem($item, $data);

        return response()->json(['data' => $item, 'message' => 'تم تحديث الصنف.']);
    }

    public function receiveBatch(Request $request): JsonResponse
    {
        $data = $request->validate([
            'inventory_item_id' => ['required', 'exists:inventory_items,id'],
            'received_on' => ['required', 'date'],
            'quantity' => ['required', 'integer', 'min:1'],
            'unit_cost' => ['required', 'integer', 'min:1'],
            'supplier' => ['nullable', 'string'],
            'payment_method' => ['nullable', 'string'],
            'from_petty_cash' => ['nullable', 'boolean'],
            'petty_cash_employee_id' => ['nullable', 'integer', 'exists:employees,id', 'required_if:from_petty_cash,true,1'],
            'reference' => ['nullable', 'string'],
            'notes' => ['nullable', 'string'],
        ], [
            'unit_cost.min' => 'سعر الوحدة مطلوب ويجب أن يكون أكبر من صفر.',
            'petty_cash_employee_id.required_if' => 'شراء المخزون من العهدة يتطلب تحديد الموظف.',
        ], [
            'inventory_item_id' => 'الصنف',
            'quantity' => 'الكمية',
            'unit_cost' => 'سعر الوحدة',
            'petty_cash_employee_id' => 'موظف العهدة',
        ]);

        $batch = $this->inventory->receiveBatch($data, $request->user()?->id);

        return response()->json(['data' => $batch, 'message' => 'تم إدخال دفعة المخزون.'], 201);
    }
}
