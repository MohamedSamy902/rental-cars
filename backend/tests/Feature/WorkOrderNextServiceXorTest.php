<?php

namespace Tests\Feature;

use App\Models\InventoryItem;
use App\Models\Role;
use App\Models\User;
use App\Models\Vehicle;
use App\Support\PermissionCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class WorkOrderNextServiceXorTest extends TestCase
{
    use RefreshDatabase;

    private Vehicle $vehicle;

    private int $stockItemId;

    protected function setUp(): void
    {
        parent::setUp();
        PermissionCatalog::ensureSeeded();
        $admin = User::factory()->create([
            'role_id' => Role::query()->where('name', 'super_admin')->firstOrFail()->id,
            'is_active' => true,
        ]);
        Sanctum::actingAs($admin);
        $this->vehicle = Vehicle::query()->create([
            'code' => 'WO-XOR',
            'plate' => 'و س ر 1',
            'brand' => 'هيونداي',
            'model' => 'إلنترا',
            'year' => 2024,
            'category' => 'اقتصادي',
            'fuel_type' => 'بنزين',
            'odometer' => 10000,
            'daily_rate' => 900,
            'default_deposit' => 3000,
            'is_active' => true,
        ]);
        $item = $this->postJson('/api/inventory/items', [
            'name' => 'زيت اختبار',
            'category' => 'زيوت',
            'unit' => 'لتر',
            'reorder_level' => 1,
            'quantity' => 50,
            'unit_cost' => 100,
        ])->assertCreated();
        $this->stockItemId = (int) $item->json('data.id');
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function fundedLine(string $description = 'فحص'): array
    {
        return [[
            'description' => $description,
            'part_source' => 'stock',
            'inventory_item_id' => $this->stockItemId,
            'quantity' => 1,
        ]];
    }

    public function test_rejects_missing_both_next_service_fields(): void
    {
        $this->postJson('/api/work-orders', [
            'vehicle_id' => $this->vehicle->id,
            'odometer' => 10050,
            'puts_in_maintenance' => false,
            'labor_cost' => 0,
            'lines' => $this->fundedLine(),
        ])->assertStatus(422);
    }

    public function test_rejects_both_next_service_fields_together(): void
    {
        $this->postJson('/api/work-orders', [
            'vehicle_id' => $this->vehicle->id,
            'odometer' => 10050,
            'puts_in_maintenance' => false,
            'labor_cost' => 0,
            'next_service_on' => now()->addMonths(3)->toDateString(),
            'next_service_odometer' => 20000,
            'lines' => $this->fundedLine(),
        ])->assertStatus(422);
    }

    public function test_accepts_date_only_or_odometer_only(): void
    {
        $this->postJson('/api/work-orders', [
            'vehicle_id' => $this->vehicle->id,
            'odometer' => 10050,
            'puts_in_maintenance' => false,
            'labor_cost' => 0,
            'next_service_on' => now()->addMonths(3)->toDateString(),
            'lines' => $this->fundedLine('توقيت'),
        ])->assertCreated();

        $this->postJson('/api/work-orders', [
            'vehicle_id' => $this->vehicle->id,
            'odometer' => 10100,
            'puts_in_maintenance' => false,
            'labor_cost' => 0,
            'next_service_odometer' => 25000,
            'lines' => $this->fundedLine('كيلومتر'),
        ])->assertCreated();
    }

    public function test_allows_zero_cost_purchase_without_funding(): void
    {
        $this->postJson('/api/work-orders', [
            'vehicle_id' => $this->vehicle->id,
            'odometer' => 10200,
            'puts_in_maintenance' => false,
            'labor_cost' => 0,
            'notes' => 'تسجيل أساس — أول صيانة قادمة',
            'next_service_on' => now()->addMonths(2)->toDateString(),
            'lines' => [
                [
                    'description' => 'زيت موتور',
                    'part_source' => 'purchase',
                    'quantity' => 1,
                    'unit_price' => 0,
                    'from_petty_cash' => false,
                ],
            ],
        ])->assertCreated();

        $this->assertSame(50, (int) InventoryItem::query()->findOrFail($this->stockItemId)->remainingQuantity());
        $this->assertSame(
            0,
            (int) \App\Models\PettyCashMovement::query()->where('type', 'spend')->count()
        );
    }

    public function test_allows_zero_cost_even_when_petty_flag_set(): void
    {
        $this->postJson('/api/work-orders', [
            'vehicle_id' => $this->vehicle->id,
            'odometer' => 10300,
            'puts_in_maintenance' => true,
            'next_service_on' => now()->addMonths(1)->toDateString(),
            'lines' => [[
                'description' => 'زيت موتور',
                'part_source' => 'purchase',
                'quantity' => 1,
                'unit_price' => 0,
                'from_petty_cash' => false,
            ]],
        ])->assertCreated();

        $this->postJson('/api/work-orders', [
            'vehicle_id' => $this->vehicle->id,
            'odometer' => 10310,
            'puts_in_maintenance' => true,
            'next_service_on' => now()->addMonths(1)->toDateString(),
            'lines' => [[
                'description' => 'فحص مجاني',
                'part_source' => 'purchase',
                'quantity' => 1,
                'unit_price' => 0,
                'from_petty_cash' => true,
                'petty_cash_employee_id' => 1,
                'petty_cash_amount' => 0,
            ]],
        ])->assertCreated();

        $this->assertSame(
            0,
            (int) \App\Models\PettyCashMovement::query()->where('type', 'spend')->count()
        );
    }
}
