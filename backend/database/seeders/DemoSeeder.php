<?php

namespace Database\Seeders;

use App\Models\Contract;
use App\Models\Customer;
use App\Models\Employee;
use App\Models\InventoryBatch;
use App\Models\InventoryItem;
use App\Models\Notification;
use App\Models\Permission;
use App\Models\PettyCashAccount;
use App\Models\PettyCashMovement;
use App\Models\Role;
use App\Models\TenantSetting;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\VehicleAccessory;
use App\Models\VehicleOwner;
use App\Models\WorkOrder;
use App\Models\WorkOrderLine;
use App\Services\Accounting\AccountingService;
use App\Services\Notifications\NotificationDispatchService;
use App\Support\PermissionCatalog;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class DemoSeeder extends Seeder
{
    public function run(): void
    {
        PermissionCatalog::ensureSeeded();
        $adminRole = Role::query()->where('name', 'super_admin')->firstOrFail();

        $user = User::query()->updateOrCreate(
            ['email' => 'admin@rpm.local'],
            [
                'name' => 'أحمد المنصور',
                'password' => Hash::make('password'),
                'phone' => '01000000000',
                'role_id' => $adminRole->id,
                'is_active' => true,
            ],
        );

        $roleUsers = [
            // [email, name, phone] — stable phones for phone-login demos
            'ops_manager' => ['ops@rpm.local', 'محمد سامي', '01000000001'],
            'sales' => ['sales@rpm.local', 'سارة أحمد', '01000000002'],
            'fleet' => ['fleet@rpm.local', 'خالد حسن', '01000000003'],
            'maintenance' => ['maint@rpm.local', 'يوسف علي', '01000000004'],
            'accounts' => ['accounts@rpm.local', 'أحمد محمد', '01000000005'],
            'hr' => ['hr@rpm.local', 'محمود إبراهيم', '01000000006'],
            'viewer' => ['viewer@rpm.local', 'نور الدين', '01000000007'],
        ];
        foreach ($roleUsers as $roleName => [$email, $name, $phone]) {
            $role = Role::query()->where('name', $roleName)->first();
            if (! $role) {
                continue;
            }
            // امنح أدوار التشغيل صلاحيات عملية أساسية للمعاينة
            if (in_array($roleName, ['ops_manager', 'sales', 'fleet'], true)) {
                $role->permissions()->syncWithoutDetaching(
                    Permission::query()
                        ->where(function ($q) {
                            $q->where('key', 'like', 'contracts.%')
                                ->orWhere('key', 'like', 'contracts_extend.%')
                                ->orWhere('key', 'like', 'contracts_swap.%')
                                ->orWhere('key', 'like', 'contracts_cancel.%')
                                ->orWhere('key', 'like', 'customers.%')
                                ->orWhere('key', 'like', 'vehicles.%')
                                ->orWhere('key', 'like', 'owners.%')
                                ->orWhere('key', 'like', 'violations.%')
                                ->orWhere('key', 'like', 'deposits.%')
                                ->orWhere('key', 'like', 'media.%')
                                ->orWhere('key', 'like', 'notifications.%')
                                ->orWhere('key', 'like', 'reports.%')
                                ->orWhere('key', 'like', 'chat.%');
                        })
                        ->pluck('id')
                );
            }
            // المبيعات بلا اعتماد/إلغاء/تبديل — للتحقق من RBAC أمام الأدمن
            if (in_array($roleName, ['ops_manager', 'sales', 'fleet'], true)) {
                // تعديل العقد للسوبر أدمن فقط — التسليم/الاستلام يبقى على contracts.update.
                $denyEdit = Permission::query()
                    ->whereIn('key', ['contracts_edit.execute', 'contracts_price.override'])
                    ->pluck('id');
                $role->permissions()->detach($denyEdit);
            }
            if ($roleName === 'sales') {
                $deny = Permission::query()
                    ->whereIn('key', [
                        'contracts.approve',
                        'contracts_cancel.approve',
                        'contracts_swap.execute',
                        'accounting.lock_month',
                        'accounting.reopen_month',
                        'hr.custody',
                        'staff.manage',
                    ])
                    ->pluck('id');
                $role->permissions()->detach($deny);
            }
            if ($roleName === 'maintenance') {
                $role->permissions()->syncWithoutDetaching(
                    Permission::query()
                        ->where(function ($q) {
                            $q->where('key', 'like', 'maintenance.%')
                                ->orWhere('key', 'like', 'vehicles.view')
                                ->orWhere('key', 'like', 'media.%')
                                ->orWhere('key', 'like', 'inventory.%')
                                ->orWhere('key', 'like', 'petty_cash.%');
                        })
                        ->pluck('id')
                );
            }
            if ($roleName === 'accounts') {
                $role->permissions()->syncWithoutDetaching(
                    Permission::query()
                        ->where(function ($q) {
                            $q->where('key', 'like', 'accounting.%')
                                ->orWhere('key', 'like', 'payments.%')
                                ->orWhere('key', 'like', 'expenses.%')
                                ->orWhere('key', 'like', 'reports.%')
                                ->orWhere('key', 'like', 'owners.%');
                        })
                        ->pluck('id')
                );
            }
            if ($roleName === 'hr') {
                $role->permissions()->syncWithoutDetaching(
                    Permission::query()->where('key', 'like', 'hr.%')->pluck('id')
                );
            }
            if (in_array($roleName, ['accounts', 'hr', 'maintenance'], true)) {
                $role->permissions()->syncWithoutDetaching(
                    Permission::query()->where('key', 'notifications.view')->pluck('id')
                );
            }

            User::query()->updateOrCreate(
                ['email' => $email],
                [
                    'name' => $name,
                    'password' => Hash::make('password'),
                    'phone' => $phone,
                    'role_id' => $role->id,
                    'is_active' => true,
                ],
            );
        }

        $tenant = TenantSetting::query()->firstOrCreate([]);
        $tenant->fill([
            'center_name' => 'شركة آر بي إم للنقل والسياحة',
            'multi_branch' => false,
            'inventory_mode' => 'unified',
            'colors' => [
                'nav' => '#0B1220',
                'brand' => '#0D9488',
                'bg' => '#F1F5F9',
            ],
            'feature_flags' => [
                'inventory' => true,
                'petty_cash' => true,
                'showroom' => true,
                'department_notice' => true,
                'chat' => true,
                'hr' => true,
            ],
            'print_footer' => 'شركة آر بي إم للنقل والسياحة — نسخة داخلية',
            'operational' => [
                'default_daily_km' => 200,
                'excess_km_rate' => 5,
                'currency' => 'EGP',
                'block_expired_license' => false,
                'block_expired_vehicle_docs' => false,
                'require_handover_signature' => true,
                'require_return_signature_always' => false,
                'print_phone' => '01125253888',
                'print_address' => '17 شارع كورنيش النيل - حدائق حلوان - محافظة القاهرة',
                'print_commercial_register' => '18766',
                'print_tax_info' => '',
                'print_signer_name' => 'محمد عبد القادر محمد',
                'company_tagline' => 'لخدمات رجال الأعمال',
            ],
        ])->save();

        app(AccountingService::class)->ensureChartOfAccounts();

        $vehicles = [
            ['code' => 'C-101', 'plate' => 'أ ب ج 1234', 'brand' => 'هيونداي', 'model' => 'إلنترا', 'year' => 2023, 'category' => 'اقتصادي', 'fuel_type' => 'بنزين', 'odometer' => 41200, 'daily_rate' => 900, 'default_deposit' => 3000],
            ['code' => 'C-214', 'plate' => 'س ص ع 7788', 'brand' => 'تويوتا', 'model' => 'كورولا', 'year' => 2022, 'category' => 'اقتصادي', 'fuel_type' => 'بنزين', 'odometer' => 61500, 'daily_rate' => 950, 'default_deposit' => 3000],
            ['code' => 'S-012', 'plate' => 'ل م ن 4501', 'brand' => 'كيا', 'model' => 'سبورتاج', 'year' => 2024, 'category' => 'SUV', 'fuel_type' => 'بنزين', 'odometer' => 18200, 'daily_rate' => 1400, 'default_deposit' => 5000],
            ['code' => 'C-088', 'plate' => 'ق ر ش 3320', 'brand' => 'نيسان', 'model' => 'صني', 'year' => 2021, 'category' => 'اقتصادي', 'fuel_type' => 'بنزين', 'odometer' => 89000, 'daily_rate' => 750, 'default_deposit' => 2500, 'manual_status' => 'maintenance'],
        ];

        foreach ($vehicles as $row) {
            $v = Vehicle::query()->updateOrCreate(
                ['code' => $row['code']],
                [...$row, 'odometer_source' => 'manual', 'is_active' => true],
            );
            VehicleAccessory::query()->firstOrCreate(
                ['vehicle_id' => $v->id, 'name' => 'مثلث تحذير'],
                ['default_qty' => 1, 'required_each_rental' => true],
            );
            VehicleAccessory::query()->firstOrCreate(
                ['vehicle_id' => $v->id, 'name' => 'طفاية حريق'],
                ['default_qty' => 1, 'required_each_rental' => true],
            );
        }

        $customers = [
            ['full_name' => 'أحمد محمود', 'phone' => '01011112222', 'birth_date' => '1990-05-12', 'license_number' => 'L-1001', 'license_expires_on' => '2028-01-01', 'nationality' => 'مصري', 'national_id' => '29005121234567'],
            ['full_name' => 'منى حسين', 'phone' => '01022223333', 'birth_date' => '1993-08-20', 'license_number' => 'L-1002', 'license_expires_on' => '2027-06-01', 'nationality' => 'سعودي', 'national_id' => 'A1234567890'],
            ['full_name' => 'يوسف علي', 'phone' => '01033334444', 'birth_date' => '1988-01-03', 'license_number' => 'L-1003', 'license_expires_on' => '2029-03-15', 'nationality' => 'مصري', 'national_id' => '28801031234567'],
        ];
        foreach ($customers as $c) {
            Customer::query()->updateOrCreate(
                ['phone' => $c['phone']],
                [...$c, 'status' => 'active'],
            );
        }

        $corolla = Vehicle::query()->where('code', 'C-214')->first();
        $sportage = Vehicle::query()->where('code', 'S-012')->first();
        $elantra = Vehicle::query()->where('code', 'C-101')->first();
        $ahmed = Customer::query()->where('phone', '01011112222')->first();
        $mona = Customer::query()->where('phone', '01022223333')->first();
        $youssef = Customer::query()->where('phone', '01033334444')->first();

        Contract::query()->updateOrCreate(
            ['number' => 'CNT-00001'],
            [
                'customer_id' => $ahmed->id,
                'vehicle_id' => $corolla->id,
                'status' => 'active',
                'starts_at' => now()->subDays(2)->setTime(10, 0),
                'planned_ends_at' => now()->setTime(10, 0),
                'frozen_daily_rate' => 950,
                'frozen_daily_km_allowance' => 200,
                'frozen_excess_km_rate' => 5,
                'frozen_agreed_deposit' => 3000,
                'odometer_out' => 61000,
                'sales_user_id' => $user->id,
            ],
        );

        Contract::query()->updateOrCreate(
            ['number' => 'CNT-00002'],
            [
                'customer_id' => $mona->id,
                'vehicle_id' => $sportage->id,
                'status' => 'approved',
                'starts_at' => now()->addDay()->setTime(9, 0),
                'planned_ends_at' => now()->addDays(5)->setTime(9, 0),
                'frozen_daily_rate' => 1400,
                'frozen_daily_km_allowance' => 200,
                'frozen_excess_km_rate' => 5,
                'frozen_agreed_deposit' => 5000,
                'sales_user_id' => $user->id,
            ],
        );

        Contract::query()->updateOrCreate(
            ['number' => 'CNT-00003'],
            [
                'customer_id' => $youssef->id,
                'vehicle_id' => $elantra->id,
                'status' => 'pending',
                'starts_at' => now()->addDays(2)->setTime(12, 0),
                'planned_ends_at' => now()->addDays(4)->setTime(12, 0),
                'frozen_daily_rate' => 900,
                'frozen_daily_km_allowance' => 200,
                'frozen_excess_km_rate' => 5,
                'frozen_agreed_deposit' => 3000,
                'sales_user_id' => $user->id,
            ],
        );

        $oil = InventoryItem::query()->updateOrCreate(
            ['code' => 'OIL-5W30'],
            ['name' => 'زيت محرك 5W30', 'category' => 'زيوت', 'unit' => 'لتر', 'reorder_level' => 10, 'is_active' => true],
        );
        InventoryBatch::query()->firstOrCreate(
            ['inventory_item_id' => $oil->id, 'received_on' => now()->subDays(20)->toDateString(), 'unit_cost' => 180],
            ['quantity' => 20, 'remaining' => 14, 'supplier' => 'مورد الزيوت', 'recorded_by' => $user->id],
        );
        InventoryBatch::query()->firstOrCreate(
            ['inventory_item_id' => $oil->id, 'received_on' => now()->subDays(5)->toDateString(), 'unit_cost' => 200],
            ['quantity' => 10, 'remaining' => 10, 'supplier' => 'مورد الزيوت', 'recorded_by' => $user->id],
        );

        InventoryItem::query()->updateOrCreate(
            ['code' => 'FLT-OIL'],
            ['name' => 'فلتر زيت', 'category' => 'فلاتر', 'unit' => 'قطعة', 'reorder_level' => 5, 'is_active' => true],
        );

        $sunny = Vehicle::query()->where('code', 'C-088')->first();
        $demoWo = WorkOrder::query()->updateOrCreate(
            ['vehicle_id' => $sunny->id, 'status' => 'in_progress'],
            [
                'workshop' => 'ورشة النور',
                'opened_on' => now()->subDay()->toDateString(),
                'odometer' => 89000,
                'puts_in_maintenance' => true,
                'parts_cost' => 850,
                'labor_cost' => 300,
                'notes' => 'صيانة دورية',
            ],
        );
        if (! WorkOrderLine::query()->where('work_order_id', $demoWo->id)->exists()) {
            WorkOrderLine::query()->create([
                'work_order_id' => $demoWo->id,
                'description' => 'قطع صيانة دورية — بذرة',
                'part_source' => 'purchase',
                'quantity' => 1,
                'unit_price' => 850,
                'from_petty_cash' => false,
                'petty_cash_amount' => 0,
            ]);
        }

        $tech = Employee::query()->updateOrCreate(
            ['name' => 'محمود فني'],
            [
                'job_title' => 'فني صيانة',
                'hired_on' => '2024-01-01',
                'base_salary' => 6000,
                'status' => 'active',
            ],
        );

        $petty = PettyCashAccount::query()->updateOrCreate(
            ['employee_id' => $tech->id],
            [
                'limit_amount' => 15000,
                'balance' => 12000,
                'is_active' => true,
            ],
        );
        if (! PettyCashMovement::query()->where('petty_cash_account_id', $petty->id)->where('type', 'topup')->exists()) {
            PettyCashMovement::query()->create([
                'petty_cash_account_id' => $petty->id,
                'type' => 'topup',
                'amount' => 15000,
                'moved_on' => now()->subDays(10)->toDateString(),
                'performed_by' => $user->id,
                'notes' => 'افتتاح عهدة نقدية للمعاينة',
            ]);
            if ((int) $petty->balance !== 12000) {
                // spend sample already reflected in balance seed above
            }
            PettyCashMovement::query()->create([
                'petty_cash_account_id' => $petty->id,
                'type' => 'spend',
                'amount' => 3000,
                'moved_on' => now()->subDays(7)->toDateString(),
                'performed_by' => $user->id,
                'notes' => 'مصروف تشغيلي سابق (بذرة)',
            ]);
        }

        $owner = VehicleOwner::query()->updateOrCreate(
            ['phone' => '01055556666'],
            [
                'full_name' => 'خالد عبد الله',
                'phone_alt' => '01155556666',
                'nationality' => 'مصري',
                'national_id' => '28001011234567',
                'notes' => 'مالك معاينة — عربيتين للسيناريو الشامل',
                'is_active' => true,
            ],
        );

        $ownerVehicles = [
            [
                'code' => 'VEH-9001',
                'plate' => 'ط ي ك 9001',
                'brand' => 'شيري',
                'model' => 'تيجو 7',
                'year' => 2024,
                'category' => 'SUV',
                'fuel_type' => 'بنزين',
                'odometer' => 8500,
                'daily_rate' => 1200,
                'default_deposit' => 4000,
                'owner_monthly_amount' => 9000,
            ],
            [
                'code' => 'VEH-9002',
                'plate' => 'ط ي ك 9002',
                'brand' => 'MG',
                'model' => 'ZS',
                'year' => 2023,
                'category' => 'SUV',
                'fuel_type' => 'بنزين',
                'odometer' => 14200,
                'daily_rate' => 1100,
                'default_deposit' => 4000,
                'owner_monthly_amount' => 8500,
            ],
        ];
        // اربط باقي الأسطول النشط بنفس المالك إن لم يكن له مالك — لشاشة استعلامات المخالفات
        Vehicle::query()
            ->where('is_active', true)
            ->whereNull('owner_id')
            ->update([
                'owner_id' => $owner->id,
                'owner_since' => now()->subMonths(2)->toDateString(),
            ]);

        foreach ($ownerVehicles as $row) {
            $v = Vehicle::query()->updateOrCreate(
                ['code' => $row['code']],
                [
                    ...$row,
                    'owner_id' => $owner->id,
                    'owner_since' => now()->subMonths(2)->toDateString(),
                    'odometer_source' => 'manual',
                    'is_active' => true,
                ],
            );
            VehicleAccessory::query()->firstOrCreate(
                ['vehicle_id' => $v->id, 'name' => 'مثلث تحذير'],
                ['default_qty' => 1, 'required_each_rental' => true],
            );
            VehicleAccessory::query()->firstOrCreate(
                ['vehicle_id' => $v->id, 'name' => 'طفاية حريق'],
                ['default_qty' => 1, 'required_each_rental' => true],
            );
        }

        // عقد معاينة للعميل أحمد على عربية المالك — معلّق للطباعة/الاتصال
        $veh9001 = Vehicle::query()->where('code', 'VEH-9001')->first();
        if ($veh9001 && $ahmed) {
            Contract::query()->updateOrCreate(
                ['number' => 'CNT-E2E-01'],
                [
                    'customer_id' => $ahmed->id,
                    'vehicle_id' => $veh9001->id,
                    'status' => 'approved',
                    'starts_at' => now()->addDays(3)->setTime(10, 0),
                    'planned_ends_at' => now()->addDays(6)->setTime(10, 0),
                    'frozen_daily_rate' => 1200,
                    'frozen_daily_km_allowance' => 200,
                    'frozen_excess_km_rate' => 5,
                    'frozen_agreed_deposit' => 4000,
                    'sales_user_id' => $user->id,
                    'notes' => 'عقد بذرة سيناريو E2E — جاهز للتسليم والطباعة',
                ],
            );
        }

        if (! Notification::query()->where('user_id', $user->id)->where('title', 'قرب انتهاء عقد CNT-00001')->exists()) {
            app(NotificationDispatchService::class)->notify(
                $user,
                'قرب انتهاء عقد CNT-00001',
                'عقد أحمد محمود ينتهي اليوم — جهّز الاستلام.',
                'contract',
                1,
            );
        }
    }
}
