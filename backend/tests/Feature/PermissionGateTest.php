<?php

namespace Tests\Feature;

use App\Models\Permission;
use App\Models\Role;
use App\Models\TenantSetting;
use App\Models\User;
use App\Support\PermissionCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PermissionGateTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        PermissionCatalog::ensureSeeded();
        TenantSetting::query()->create([
            'center_name' => 'اختبار',
            'feature_flags' => [
                'showroom' => false,
                'petty_cash' => true,
                'inventory' => true,
                'department_notice' => true,
                'chat' => true,
                'evaluations' => true,
                'hr' => true,
            ],
        ]);
    }

    public function test_viewer_cannot_approve_contract(): void
    {
        $viewer = Role::query()->where('name', 'viewer')->firstOrFail();
        $user = User::factory()->create(['role_id' => $viewer->id, 'is_active' => true]);
        Sanctum::actingAs($user);

        $this->postJson('/api/contracts/1/approve')
            ->assertStatus(403)
            ->assertJsonPath('message', 'ليست لديك صلاحية لتنفيذ هذا الإجراء.');
    }

    public function test_showroom_flag_blocks_endpoint(): void
    {
        $admin = Role::query()->where('name', 'super_admin')->firstOrFail();
        $user = User::factory()->create(['role_id' => $admin->id, 'is_active' => true]);
        Sanctum::actingAs($user);

        $this->getJson('/api/showroom')
            ->assertStatus(403)
            ->assertJsonPath('feature', 'showroom');
    }

    public function test_non_integrator_cannot_update_integrator_settings(): void
    {
        $ops = Role::query()->where('name', 'ops_manager')->firstOrFail();
        // give settings.update only
        $ops->permissions()->sync(
            \App\Models\Permission::query()->whereIn('key', ['settings.view', 'settings.update'])->pluck('id')
        );
        $user = User::factory()->create(['role_id' => $ops->id, 'is_active' => true]);
        Sanctum::actingAs($user);

        $this->putJson('/api/integrator/tenant', [
            'feature_flags' => ['showroom' => true],
        ])->assertStatus(403);
    }

    public function test_ops_can_update_operational_settings(): void
    {
        $ops = Role::query()->where('name', 'ops_manager')->firstOrFail();
        $ops->permissions()->sync(
            \App\Models\Permission::query()->whereIn('key', ['settings.view', 'settings.update'])->pluck('id')
        );
        $user = User::factory()->create(['role_id' => $ops->id, 'is_active' => true]);
        Sanctum::actingAs($user);

        $this->putJson('/api/settings/operational', [
            'print_footer' => 'تذييل تشغيل',
            'operational' => ['require_handover_signature' => true],
        ])->assertOk()
            ->assertJsonPath('data.print_footer', 'تذييل تشغيل');
    }

    /**
     * @param  list<string>  $keys
     */
    private function actingWithKeys(array $keys): User
    {
        $role = Role::query()->create([
            'name' => 'perm_'.md5(implode(',', $keys).microtime(true)),
            'label' => 'اختبار صلاحيات',
        ]);
        $role->permissions()->sync(
            Permission::query()->whereIn('key', $keys)->pluck('id')
        );
        $user = User::factory()->create(['role_id' => $role->id, 'is_active' => true]);
        Sanctum::actingAs($user);

        return $user;
    }

    public function test_customers_create_works_without_customers_view(): void
    {
        $this->actingWithKeys(['customers.create']);

        $this->getJson('/api/customers')->assertStatus(403);

        $this->postJson('/api/customers', [
            'full_name' => 'عميل إضافة فقط',
            'phone' => '01011112222',
            'nationality' => 'مصري',
            'birth_date' => '1990-01-01',
            'license_number' => 'LIC-CREATE-ONLY',
            'license_expires_on' => now()->addYears(2)->toDateString(),
        ])->assertCreated();

        $this->getJson('/api/media/limits')->assertOk();
        $this->getJson('/api/settings/tenant')->assertOk();
    }

    public function test_contracts_create_can_use_recommend_and_tenant_without_view(): void
    {
        $this->actingWithKeys(['contracts.create']);

        $this->getJson('/api/contracts')->assertStatus(403);
        $this->getJson('/api/customers')->assertStatus(403);

        $this->getJson('/api/vehicles/recommend')->assertOk();
        $this->getJson('/api/settings/tenant')->assertOk();
        $this->getJson('/api/media/limits')->assertOk();
    }

    public function test_inventory_create_can_read_catalogs_without_view(): void
    {
        $this->actingWithKeys(['inventory.create']);

        $this->getJson('/api/inventory')->assertStatus(403);
        $this->getJson('/api/inventory/catalogs')->assertOk();
    }
}
