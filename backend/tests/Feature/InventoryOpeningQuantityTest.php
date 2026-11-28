<?php

namespace Tests\Feature;

use App\Models\InventoryBatch;
use App\Models\InventoryItem;
use App\Models\Role;
use App\Models\TenantSetting;
use App\Models\User;
use App\Models\Vehicle;
use App\Support\PermissionCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class InventoryOpeningQuantityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        PermissionCatalog::ensureSeeded();
        TenantSetting::query()->create([
            'center_name' => 'اختبار مخزون',
            'feature_flags' => ['inventory' => true],
            'operational' => [],
        ]);
        $admin = Role::query()->where('name', 'super_admin')->firstOrFail();
        Sanctum::actingAs(User::factory()->create(['role_id' => $admin->id, 'is_active' => true]));
    }

    public function test_create_item_with_opening_quantity_sets_remaining(): void
    {
        $res = $this->postJson('/api/inventory/items', [
            'name' => 'فلتر زيت',
            'category' => 'فلاتر',
            'unit' => 'قطعة',
            'reorder_level' => 2,
            'quantity' => 12,
            'unit_cost' => 75,
            'supplier' => 'مورد اختبار',
        ])->assertCreated();

        $this->assertSame(12, (int) $res->json('data.remaining'));
        $this->assertSame(75, (int) $res->json('data.unit_cost'));

        $itemId = (int) $res->json('data.id');
        $this->assertSame(12, (int) InventoryBatch::query()->where('inventory_item_id', $itemId)->sum('remaining'));
    }

    public function test_work_order_from_stock_deducts_opening_quantity(): void
    {
        $item = $this->postJson('/api/inventory/items', [
            'name' => 'زيت محرك',
            'category' => 'زيوت',
            'unit' => 'لتر',
            'reorder_level' => 1,
            'quantity' => 10,
            'unit_cost' => 100,
        ])->assertCreated();
        $itemId = (int) $item->json('data.id');

        $vehicle = Vehicle::query()->create([
            'code' => 'INV-QTY',
            'plate' => 'ق ت ي 1111',
            'brand' => 'كيا',
            'model' => 'سيراتو',
            'year' => 2022,
            'category' => 'سيدان',
            'fuel_type' => 'بنزين',
            'odometer' => 20000,
            'daily_rate' => 400,
            'default_deposit' => 1000,
            'is_active' => true,
        ]);

        $this->postJson('/api/work-orders', [
            'vehicle_id' => $vehicle->id,
            'odometer' => 20000,
            'next_service_on' => now()->addMonths(3)->toDateString(),
            'puts_in_maintenance' => false,
            'labor_cost' => 0,
            'workshop' => 'ورشة الكمية',
            'lines' => [[
                'description' => 'صرف زيت',
                'part_source' => 'stock',
                'inventory_item_id' => $itemId,
                'quantity' => 3,
            ]],
        ])->assertCreated();

        $this->assertSame(7, (int) InventoryItem::query()->findOrFail($itemId)->remainingQuantity());
        $this->assertSame(7, (int) InventoryBatch::query()->where('inventory_item_id', $itemId)->sum('remaining'));
    }
}
