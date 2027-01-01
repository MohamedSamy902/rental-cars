<?php

namespace Tests\Feature;

use App\Models\Contract;
use App\Models\Customer;
use App\Models\Permission;
use App\Models\Role;
use App\Models\TenantSetting;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\VehicleDocument;
use App\Models\WorkOrder;
use App\Services\Accounting\AccountingService;
use App\Support\PermissionCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class HomeImportantTasksTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        PermissionCatalog::ensureSeeded();
        app(AccountingService::class)->ensureChartOfAccounts();
        TenantSetting::query()->create([
            'center_name' => 'اختبار مهام مهمة',
            'feature_flags' => [],
            'operational' => [],
        ]);
    }

    public function test_dashboard_includes_permission_filtered_important_tasks(): void
    {
        $adminRole = Role::query()->where('name', 'super_admin')->firstOrFail();
        Sanctum::actingAs(User::factory()->create([
            'role_id' => $adminRole->id,
            'is_active' => true,
        ]));

        $customer = Customer::query()->create([
            'full_name' => 'عميل مهام',
            'phone' => '01011112222',
            'birth_date' => '1990-01-01',
            'license_number' => 'LIC-TASK',
            'license_expires_on' => now()->addYears(2)->toDateString(),
            'status' => 'active',
        ]);
        $vehicle = Vehicle::query()->create([
            'code' => 'TASK-1',
            'plate' => 'ط س ك 1',
            'brand' => 'تويوتا',
            'model' => 'كورولا',
            'year' => 2022,
            'category' => 'اقتصادي',
            'fuel_type' => 'بنزين',
            'odometer' => 40000,
            'daily_rate' => 700,
            'default_deposit' => 3000,
            'is_active' => true,
            'tracker_sim_number' => '01099990000',
            'tracker_sim_next_recharge_on' => now()->addDays(3)->toDateString(),
        ]);

        Contract::query()->create([
            'number' => 'C-TASK-PEND',
            'customer_id' => $customer->id,
            'vehicle_id' => $vehicle->id,
            'status' => 'pending',
            'starts_at' => now()->addDay(),
            'planned_ends_at' => now()->addDays(4),
            'frozen_daily_rate' => 700,
            'frozen_deposit' => 3000,
        ]);

        WorkOrder::query()->create([
            'vehicle_id' => $vehicle->id,
            'status' => 'open',
            'opened_on' => now()->toDateString(),
            'odometer' => 40000,
            'puts_in_maintenance' => true,
            'workshop' => 'ورشة الاختبار',
            'notes' => 'صيانة عاجلة',
            'parts_cost' => 0,
            'labor_cost' => 0,
        ]);

        VehicleDocument::query()->create([
            'vehicle_id' => $vehicle->id,
            'type' => 'رخصة تسيير',
            'expires_on' => now()->addDays(10)->toDateString(),
            'file_path' => 'docs/license-front.jpg',
        ]);

        $res = $this->getJson('/api/dashboard')
            ->assertOk()
            ->assertJsonStructure([
                'important_tasks' => [
                    ['id', 'rule', 'severity', 'title', 'subtitle', 'href', 'due_on'],
                ],
            ]);

        $rules = collect($res->json('important_tasks'))->pluck('rule')->all();
        $this->assertContains('contract_pending', $rules);
        $this->assertContains('work_order_open', $rules);
        $this->assertContains('license_expiring', $rules);
        $this->assertContains('sim_recharge', $rules);
    }

    public function test_important_tasks_hide_modules_without_permission(): void
    {
        $role = Role::query()->create([
            'name' => 'limited_home',
            'label' => 'محدود',
        ]);
        $role->permissions()->sync(
            Permission::query()->whereIn('key', ['contracts.view'])->pluck('id')
        );

        Sanctum::actingAs(User::factory()->create([
            'role_id' => $role->id,
            'is_active' => true,
        ]));

        $customer = Customer::query()->create([
            'full_name' => 'عميل محدود',
            'phone' => '01033334444',
            'birth_date' => '1992-02-02',
            'license_number' => 'LIC-LIM',
            'license_expires_on' => now()->addYears(1)->toDateString(),
            'status' => 'active',
        ]);
        $vehicle = Vehicle::query()->create([
            'code' => 'LIM-1',
            'plate' => 'ل م د 2',
            'brand' => 'نيسان',
            'model' => 'صني',
            'year' => 2021,
            'category' => 'اقتصادي',
            'fuel_type' => 'بنزين',
            'odometer' => 20000,
            'daily_rate' => 500,
            'default_deposit' => 2000,
            'is_active' => true,
            'tracker_sim_next_recharge_on' => now()->addDays(2)->toDateString(),
        ]);

        Contract::query()->create([
            'number' => 'C-LIM-PEND',
            'customer_id' => $customer->id,
            'vehicle_id' => $vehicle->id,
            'status' => 'pending',
            'starts_at' => now()->addDay(),
            'planned_ends_at' => now()->addDays(3),
            'frozen_daily_rate' => 500,
            'frozen_deposit' => 2000,
        ]);

        WorkOrder::query()->create([
            'vehicle_id' => $vehicle->id,
            'status' => 'open',
            'opened_on' => now()->toDateString(),
            'odometer' => 20000,
            'puts_in_maintenance' => true,
            'workshop' => 'ورشة',
            'parts_cost' => 0,
            'labor_cost' => 0,
        ]);

        VehicleDocument::query()->create([
            'vehicle_id' => $vehicle->id,
            'type' => 'رخصة تسيير',
            'expires_on' => now()->addDays(5)->toDateString(),
            'file_path' => 'docs/lim-license.jpg',
        ]);

        $rules = collect($this->getJson('/api/dashboard')->assertOk()->json('important_tasks'))
            ->pluck('rule')
            ->all();

        $this->assertContains('contract_pending', $rules);
        $this->assertNotContains('contract_balance', $rules);
        $this->assertNotContains('work_order_open', $rules);
        $this->assertNotContains('license_expiring', $rules);
        $this->assertNotContains('sim_recharge', $rules);
    }

    public function test_collection_dues_appear_first_with_timing_labels(): void
    {
        $adminRole = Role::query()->where('name', 'super_admin')->firstOrFail();
        Sanctum::actingAs(User::factory()->create([
            'role_id' => $adminRole->id,
            'is_active' => true,
        ]));

        $customer = Customer::query()->create([
            'full_name' => 'عميل التحصيل',
            'phone' => '01055556666',
            'birth_date' => '1991-03-03',
            'license_number' => 'LIC-COL',
            'license_expires_on' => now()->addYears(2)->toDateString(),
            'status' => 'active',
        ]);
        $vehicle = Vehicle::query()->create([
            'code' => 'COL-1',
            'plate' => 'ت ح ص 1',
            'brand' => 'هيونداي',
            'model' => 'توسان',
            'year' => 2023,
            'category' => 'SUV',
            'fuel_type' => 'بنزين',
            'odometer' => 9000,
            'daily_rate' => 1000,
            'default_deposit' => 2000,
            'is_active' => true,
        ]);

        $overdue = Contract::query()->create([
            'number' => 'C-COL-LATE',
            'customer_id' => $customer->id,
            'vehicle_id' => $vehicle->id,
            'status' => 'active',
            'starts_at' => now()->subDays(10),
            'planned_ends_at' => now()->addDays(10),
            'approved_days' => 20,
            'frozen_daily_rate' => 1000,
            'frozen_agreed_deposit' => 0,
            'balance_due_on' => now()->subDays(3)->toDateString(),
        ]);
        $this->postJson('/api/accounting/payments', [
            'amount' => 500,
            'method' => 'cash',
            'direction' => 'in',
            'link_type' => 'contract',
            'link_id' => $overdue->id,
        ])->assertCreated();
        // الإبقاء على موعد التحصيل الماضي (API الدفع يرفض تاريخاً سابقاً في الحقل).
        $overdue->forceFill(['balance_due_on' => now()->subDays(3)->toDateString()])->save();

        $soonVehicle = Vehicle::query()->create([
            'code' => 'COL-2',
            'plate' => 'ت ح ص 2',
            'brand' => 'كيا',
            'model' => 'سبورتاج',
            'year' => 2023,
            'category' => 'SUV',
            'fuel_type' => 'بنزين',
            'odometer' => 8000,
            'daily_rate' => 900,
            'default_deposit' => 2000,
            'is_active' => true,
        ]);
        $soon = Contract::query()->create([
            'number' => 'C-COL-SOON',
            'customer_id' => $customer->id,
            'vehicle_id' => $soonVehicle->id,
            'status' => 'active',
            'starts_at' => now()->subDays(2),
            'planned_ends_at' => now()->addDays(12),
            'approved_days' => 14,
            'frozen_daily_rate' => 900,
            'frozen_agreed_deposit' => 0,
            'balance_due_on' => now()->addDays(2)->toDateString(),
        ]);
        $this->postJson('/api/accounting/payments', [
            'amount' => 400,
            'method' => 'cash',
            'direction' => 'in',
            'link_type' => 'contract',
            'link_id' => $soon->id,
            'balance_due_on' => now()->addDays(2)->toDateString(),
        ])->assertCreated();

        // خارج النافذة: لا يظهر في التحصيل
        $farVehicle = Vehicle::query()->create([
            'code' => 'COL-3',
            'plate' => 'ت ح ص 3',
            'brand' => 'شيري',
            'model' => 'تيجو',
            'year' => 2022,
            'category' => 'SUV',
            'fuel_type' => 'بنزين',
            'odometer' => 7000,
            'daily_rate' => 800,
            'default_deposit' => 1500,
            'is_active' => true,
        ]);
        $far = Contract::query()->create([
            'number' => 'C-COL-FAR',
            'customer_id' => $customer->id,
            'vehicle_id' => $farVehicle->id,
            'status' => 'active',
            'starts_at' => now()->subDay(),
            'planned_ends_at' => now()->addDays(20),
            'approved_days' => 21,
            'frozen_daily_rate' => 800,
            'frozen_agreed_deposit' => 0,
            'balance_due_on' => now()->addDays(5)->toDateString(),
        ]);
        $this->postJson('/api/accounting/payments', [
            'amount' => 300,
            'method' => 'cash',
            'direction' => 'in',
            'link_type' => 'contract',
            'link_id' => $far->id,
            'balance_due_on' => now()->addDays(5)->toDateString(),
        ])->assertCreated();

        Contract::query()->create([
            'number' => 'C-COL-PEND',
            'customer_id' => $customer->id,
            'vehicle_id' => $vehicle->id,
            'status' => 'pending',
            'starts_at' => now()->addDay(),
            'planned_ends_at' => now()->addDays(4),
            'frozen_daily_rate' => 700,
            'frozen_deposit' => 2000,
        ]);

        $tasks = $this->getJson('/api/dashboard')->assertOk()->json('important_tasks');
        $this->assertSame('contract_balance', $tasks[0]['rule']);
        $this->assertStringContainsString('متأخر', $tasks[0]['title']);
        $this->assertStringContainsString('عميل التحصيل', $tasks[0]['title']);

        $balanceIds = collect($tasks)->where('rule', 'contract_balance')->pluck('id')->all();
        $this->assertContains('contract_balance:'.$overdue->id, $balanceIds);
        $this->assertContains('contract_balance:'.$soon->id, $balanceIds);
        $this->assertNotContains('contract_balance:'.$far->id, $balanceIds);

        $soonTask = collect($tasks)->firstWhere('id', 'contract_balance:'.$soon->id);
        $this->assertNotNull($soonTask);
        $this->assertStringContainsString('باقي', $soonTask['title']);
        $this->assertStringContainsString('يوم', $soonTask['title']);
    }

    public function test_collection_dues_are_hidden_without_payments_create(): void
    {
        $sales = Role::query()->where('name', 'sales')->firstOrFail();
        $sales->permissions()->sync(
            Permission::query()->whereIn('key', ['contracts.view', 'payments.view'])->pluck('id')
        );
        Sanctum::actingAs(User::factory()->create([
            'role_id' => $sales->id,
            'is_active' => true,
        ]));

        $customer = Customer::query()->create([
            'full_name' => 'عميل مبيعات',
            'phone' => '01066667777',
            'birth_date' => '1990-04-04',
            'license_number' => 'LIC-SALES',
            'license_expires_on' => now()->addYear()->toDateString(),
            'status' => 'active',
        ]);
        $vehicle = Vehicle::query()->create([
            'code' => 'SAL-1',
            'plate' => 'م ب 9',
            'brand' => 'كيا',
            'model' => 'سيراتو',
            'year' => 2022,
            'category' => 'اقتصادي',
            'fuel_type' => 'بنزين',
            'odometer' => 5000,
            'daily_rate' => 700,
            'default_deposit' => 1500,
            'is_active' => true,
        ]);
        Contract::query()->create([
            'number' => 'C-SALES-DUE',
            'customer_id' => $customer->id,
            'vehicle_id' => $vehicle->id,
            'status' => 'active',
            'starts_at' => now()->subDays(4),
            'planned_ends_at' => now()->addDays(4),
            'approved_days' => 8,
            'frozen_daily_rate' => 700,
            'frozen_agreed_deposit' => 0,
            'balance_due_on' => now()->subDay()->toDateString(),
        ]);

        $rules = collect($this->getJson('/api/dashboard')->assertOk()->json('important_tasks'))
            ->pluck('rule')
            ->all();
        $this->assertNotContains('contract_balance', $rules);
    }

    public function test_collection_dues_appear_for_payments_create_permission(): void
    {
        $sales = Role::query()->where('name', 'sales')->firstOrFail();
        $sales->permissions()->sync(
            Permission::query()->whereIn('key', ['contracts.view', 'payments.create'])->pluck('id')
        );
        Sanctum::actingAs(User::factory()->create([
            'role_id' => $sales->id,
            'is_active' => true,
        ]));

        $customer = Customer::query()->create([
            'full_name' => 'عميل تحصيل',
            'phone' => '01088889999',
            'birth_date' => '1990-05-05',
            'license_number' => 'LIC-PAY',
            'license_expires_on' => now()->addYear()->toDateString(),
            'status' => 'active',
        ]);
        $vehicle = Vehicle::query()->create([
            'code' => 'PAY-1',
            'plate' => 'د ف 4',
            'brand' => 'هيونداي',
            'model' => 'إلنترا',
            'year' => 2023,
            'category' => 'اقتصادي',
            'fuel_type' => 'بنزين',
            'odometer' => 4000,
            'daily_rate' => 650,
            'default_deposit' => 1500,
            'is_active' => true,
        ]);
        $contract = Contract::query()->create([
            'number' => 'C-PAY-DUE',
            'customer_id' => $customer->id,
            'vehicle_id' => $vehicle->id,
            'status' => 'active',
            'starts_at' => now()->subDays(3),
            'planned_ends_at' => now()->addDays(5),
            'approved_days' => 8,
            'frozen_daily_rate' => 650,
            'frozen_agreed_deposit' => 0,
            'balance_due_on' => now()->toDateString(),
        ]);

        $tasks = $this->getJson('/api/dashboard')->assertOk()->json('important_tasks');
        $this->assertContains('contract_balance:'.$contract->id, collect($tasks)->pluck('id')->all());
    }
}
