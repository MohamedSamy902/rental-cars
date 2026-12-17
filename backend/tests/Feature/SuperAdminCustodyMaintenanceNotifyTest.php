<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\Notification;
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

class SuperAdminCustodyMaintenanceNotifyTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        PermissionCatalog::ensureSeeded();
        app(AccountingService::class)->ensureChartOfAccounts();
        TenantSetting::query()->create([
            'center_name' => 'إشعارات العهدة',
            'feature_flags' => ['petty_cash' => true],
            'operational' => [],
        ]);
        $role = Role::query()->where('name', 'super_admin')->firstOrFail();
        $this->admin = User::factory()->create([
            'role_id' => $role->id,
            'is_active' => true,
            'name' => 'المدير الأعلى',
        ]);
    }

    public function test_employee_self_topup_notifies_super_admin_with_details(): void
    {
        $employee = Employee::query()->create([
            'name' => 'موظف العهدة',
            'job_title' => 'مبيعات',
            'hired_on' => now()->toDateString(),
            'base_salary' => 4000,
            'status' => 'active',
        ]);
        $role = Role::query()->create(['name' => 'custody_clerk', 'label' => 'موظف']);
        $role->permissions()->sync(
            Permission::query()->where('key', 'petty_cash.self_topup')->pluck('id')
        );
        $clerk = User::factory()->create([
            'role_id' => $role->id,
            'employee_id' => $employee->id,
            'is_active' => true,
            'name' => 'موظف العهدة',
        ]);

        Sanctum::actingAs($clerk);
        $this->postJson('/api/petty-cash/self-topup', [
            'amount' => 1500,
            'notes' => 'استلام عهدة الصباح',
        ])->assertCreated();

        $note = Notification::query()->where('user_id', $this->admin->id)->latest('id')->first();
        $this->assertNotNull($note);
        $this->assertSame('إضافة عهدة من الموظف', $note->title);
        $this->assertSame('petty_cash', $note->link_type);
        $this->assertStringContainsString('موظف العهدة', $note->body);
        $this->assertStringContainsString('1,500 ج.م', $note->body);
        $this->assertStringContainsString('استلام عهدة الصباح', $note->body);
        $this->assertStringContainsString('الرصيد بعد', $note->body);
    }

    public function test_super_admin_topup_does_not_notify_himself(): void
    {
        Sanctum::actingAs($this->admin);
        $employee = Employee::query()->create([
            'name' => 'موظف آخر',
            'job_title' => 'سائق',
            'hired_on' => now()->toDateString(),
            'base_salary' => 3000,
            'status' => 'active',
        ]);

        $this->postJson('/api/petty-cash', [
            'employee_id' => $employee->id,
            'topup_amount' => 800,
        ])->assertCreated();

        $this->assertSame(0, Notification::query()->where('user_id', $this->admin->id)->count());
    }

    public function test_maintenance_spend_notifies_super_admin_with_vehicle_and_amount(): void
    {
        $employee = Employee::query()->create([
            'name' => 'فني الصيانة',
            'job_title' => 'فني',
            'hired_on' => now()->toDateString(),
            'base_salary' => 4000,
            'status' => 'active',
        ]);
        $role = Role::query()->create(['name' => 'maint_clerk', 'label' => 'صيانة']);
        $role->permissions()->sync(
            Permission::query()->whereIn('key', ['petty_cash.self_topup', 'maintenance.create', 'maintenance.view'])->pluck('id')
        );
        $clerk = User::factory()->create([
            'role_id' => $role->id,
            'employee_id' => $employee->id,
            'is_active' => true,
        ]);
        $vehicle = Vehicle::query()->create([
            'code' => 'NT-1',
            'plate' => 'ن ش ع 9',
            'brand' => 'كيا',
            'model' => 'سيراتو',
            'year' => 2022,
            'category' => 'اقتصادي',
            'fuel_type' => 'بنزين',
            'odometer' => 20000,
            'daily_rate' => 800,
            'default_deposit' => 1500,
            'is_active' => true,
        ]);

        Sanctum::actingAs($clerk);
        $this->postJson('/api/petty-cash/self-topup', ['amount' => 1000])->assertCreated();
        Notification::query()->delete();

        $this->postJson('/api/work-orders', [
            'vehicle_id' => $vehicle->id,
            'odometer' => 20040,
            'puts_in_maintenance' => false,
            'labor_cost' => 50,
            'next_service_on' => now()->addMonths(3)->toDateString(),
            'lines' => [[
                'description' => 'تيل فرامل',
                'part_source' => 'purchase',
                'quantity' => 1,
                'unit_price' => 300,
                'from_petty_cash' => true,
                'petty_cash_employee_id' => $employee->id,
                'petty_cash_amount' => 300,
            ]],
        ])->assertCreated();

        $note = Notification::query()
            ->where('user_id', $this->admin->id)
            ->where('title', 'صرف صيانة')
            ->first();
        $this->assertNotNull($note);
        $this->assertSame('maintenance', $note->link_type);
        $this->assertSame($vehicle->id, (int) $note->link_id);
        $this->assertStringContainsString('ن ش ع 9', $note->body);
        $this->assertStringContainsString('350 ج.م', $note->body);
        $this->assertStringContainsString('تيل فرامل', $note->body);
        $this->assertStringContainsString('شراء من العهدة', $note->body);
    }
}
