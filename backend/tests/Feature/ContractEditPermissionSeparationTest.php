<?php

namespace Tests\Feature;

use App\Models\Contract;
use App\Models\Customer;
use App\Models\Permission;
use App\Models\Role;
use App\Models\TenantSetting;
use App\Models\User;
use App\Models\Vehicle;
use App\Services\Accounting\AccountingService;
use App\Support\PermissionCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ContractEditPermissionSeparationTest extends TestCase
{
    use RefreshDatabase;

    private Contract $contract;

    private User $ops;

    protected function setUp(): void
    {
        parent::setUp();
        PermissionCatalog::ensureSeeded();
        app(AccountingService::class)->ensureChartOfAccounts();
        TenantSetting::query()->create([
            'center_name' => 'فصل صلاحية التعديل',
            'feature_flags' => [],
            'operational' => ['require_handover_signature' => false],
        ]);

        $opsRole = Role::query()->where('name', 'ops_manager')->firstOrFail();
        $opsRole->permissions()->sync(
            Permission::query()->whereIn('key', [
                'contracts.view',
                'contracts.update',
                'contracts.approve',
                'contracts_edit.execute',
                'contracts_price.override',
            ])->pluck('id')
        );
        // ensureSeeded يزيل صلاحية التعديل من غير السوبر أدمن.
        PermissionCatalog::ensureSeeded();
        $this->ops = User::factory()->create(['role_id' => $opsRole->id, 'is_active' => true]);

        $vehicle = Vehicle::query()->create([
            'code' => 'ED-1', 'plate' => 'ED 111', 'brand' => 'هيونداي', 'model' => 'إلنترا',
            'year' => 2023, 'category' => 'سيدان', 'fuel_type' => 'بنزين',
            'odometer' => 10000, 'daily_rate' => 500, 'default_deposit' => 1000, 'is_active' => true,
        ]);
        $customer = Customer::query()->create([
            'full_name' => 'عميل فصل صلاحية',
            'phone' => '01000003333',
            'national_id' => '29001010100033',
            'birth_date' => '1990-01-01',
            'license_number' => 'LIC-ED-1',
            'license_expires_on' => '2030-01-01',
        ]);
        $this->contract = Contract::query()->create([
            'number' => 'CNT-ED-1',
            'customer_id' => $customer->id,
            'vehicle_id' => $vehicle->id,
            'status' => 'approved',
            'starts_at' => now()->toDateTimeString(),
            'planned_ends_at' => now()->addDays(3)->toDateTimeString(),
            'approved_days' => 3,
            'booked_days' => 3,
            'rent_basis' => 'daily',
            'rental_day_basis' => 'handover_24h',
            'frozen_daily_rate' => 500,
            'frozen_half_monthly_rate' => 7500,
            'frozen_monthly_rate' => 11000,
            'frozen_daily_km_allowance' => 200,
            'frozen_excess_km_rate' => 5,
            'frozen_agreed_deposit' => 1000,
            'period_rent' => 1500,
            'discount' => 0,
            'other_fees' => 0,
        ]);
    }

    public function test_ops_with_update_can_handover_but_cannot_edit_pricing(): void
    {
        Sanctum::actingAs($this->ops);

        $this->assertFalse($this->ops->fresh()->hasPermission('contracts_edit.execute'));
        $this->assertTrue($this->ops->fresh()->hasPermission('contracts.update'));

        $this->postJson('/api/contracts/'.$this->contract->id.'/pricing', [
            'daily_rate' => 700,
            'period_rent_amount' => 2100,
            'daily_km_allowance' => 200,
            'excess_km_rate' => 5,
            'deposit' => 1000,
        ])->assertForbidden();

        $this->postJson('/api/contracts/'.$this->contract->id.'/vehicle-value', [
            'include_vehicle_value_obligation' => true,
            'vehicle_value_text' => 'قيمة تجريبية',
        ])->assertForbidden();

        $this->postJson('/api/contracts/'.$this->contract->id.'/handover', [
            'odometer_out' => 10010,
        ])->assertOk();

        $this->assertSame('active', $this->contract->fresh()->status);
    }

    public function test_super_admin_can_edit_pricing_and_ops_roles_lose_edit_keys(): void
    {
        $admin = User::factory()->create([
            'role_id' => Role::query()->where('name', 'super_admin')->value('id'),
            'is_active' => true,
        ]);
        Sanctum::actingAs($admin);

        $this->postJson('/api/contracts/'.$this->contract->id.'/pricing', [
            'daily_rate' => 600,
            'period_rent_amount' => 1800,
            'daily_km_allowance' => 200,
            'excess_km_rate' => 5,
            'deposit' => 1000,
        ])->assertOk();

        $this->assertSame(600, (int) $this->contract->fresh()->frozen_daily_rate);

        $fleet = Role::query()->where('name', 'fleet')->firstOrFail();
        $this->assertFalse(
            $fleet->permissions()->where('key', 'contracts_edit.execute')->exists()
        );
        $this->assertFalse(
            $fleet->permissions()->where('key', 'contracts_price.override')->exists()
        );
    }
}
