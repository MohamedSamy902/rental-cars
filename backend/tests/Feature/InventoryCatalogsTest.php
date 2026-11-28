<?php

namespace Tests\Feature;

use App\Models\InventoryItem;
use App\Models\Role;
use App\Models\TenantSetting;
use App\Models\User;
use App\Support\PermissionCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class InventoryCatalogsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        PermissionCatalog::ensureSeeded();
        TenantSetting::query()->create([
            'center_name' => 'اختبار كتالوج مخزون',
            'feature_flags' => ['inventory' => true],
            'operational' => [],
        ]);
        $admin = Role::query()->where('name', 'super_admin')->firstOrFail();
        Sanctum::actingAs(User::factory()->create(['role_id' => $admin->id, 'is_active' => true]));
    }

    public function test_catalogs_include_defaults_and_used_values(): void
    {
        InventoryItem::query()->create([
            'code' => 'INV-CUST',
            'name' => 'لمبة LED',
            'category' => 'إضاءة مخصصة',
            'unit' => 'شريط',
            'reorder_level' => 1,
            'is_active' => true,
        ]);

        $res = $this->getJson('/api/inventory/catalogs')->assertOk();
        $categories = $res->json('data.categories');
        $units = $res->json('data.units');

        $this->assertContains('زيوت', $categories);
        $this->assertContains('إضاءة مخصصة', $categories);
        $this->assertContains('لتر', $units);
        $this->assertContains('شريط', $units);
    }
}
