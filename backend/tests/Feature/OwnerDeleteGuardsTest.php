<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\TenantSetting;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\VehicleOwner;
use App\Support\PermissionCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class OwnerDeleteGuardsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        PermissionCatalog::ensureSeeded();
        TenantSetting::query()->create([
            'center_name' => 'اختبار حذف مالك',
            'feature_flags' => [],
            'operational' => [],
        ]);
        $admin = Role::query()->where('name', 'super_admin')->firstOrFail();
        Sanctum::actingAs(User::factory()->create(['role_id' => $admin->id, 'is_active' => true]));
    }

    public function test_cannot_delete_owner_while_vehicles_linked(): void
    {
        $owner = VehicleOwner::query()->create([
            'full_name' => 'مالك مربوط',
            'phone' => '01001110000',
            'nationality' => 'مصري',
            'national_id' => '29901010100001',
            'id_front_path' => '/media/1/file',
            'id_back_path' => '/media/2/file',
            'is_active' => true,
        ]);
        Vehicle::query()->create([
            'code' => 'OWN-DEL-1',
            'plate' => 'م ل 1',
            'brand' => 'كيا',
            'model' => 'سيراتو',
            'year' => 2020,
            'category' => 'اقتصادي',
            'fuel_type' => 'بنزين',
            'odometer' => 1000,
            'daily_rate' => 400,
            'default_deposit' => 1000,
            'is_active' => true,
            'owner_id' => $owner->id,
            'owner_monthly_amount' => 5000,
            'owner_agreement_starts_on' => now()->subMonths(3)->toDateString(),
        ]);

        $this->deleteJson("/api/owners/{$owner->id}")
            ->assertStatus(422)
            ->assertJsonFragment(['message' => 'لا يمكن حذف المالك لوجود 1 عربية مرتبطة. احذف العربيات أولاً.']);
    }

    public function test_can_delete_owner_without_vehicles_or_dues(): void
    {
        $owner = VehicleOwner::query()->create([
            'full_name' => 'مالك فاضي',
            'phone' => '01001110001',
            'nationality' => 'مصري',
            'national_id' => '29901010100002',
            'id_front_path' => '/media/1/file',
            'id_back_path' => '/media/2/file',
            'is_active' => true,
        ]);

        $this->deleteJson("/api/owners/{$owner->id}")
            ->assertOk()
            ->assertJsonPath('message', 'تم حذف المالك.');

        $this->assertSoftDeleted('vehicle_owners', ['id' => $owner->id]);
    }
}
