<?php

namespace Tests\Feature;

use App\Models\Contract;
use App\Models\Customer;
use App\Models\MediaFile;
use App\Models\Role;
use App\Models\TenantSetting;
use App\Models\User;
use App\Models\Vehicle;
use App\Support\PermissionCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ContractVehiclePhotoTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        PermissionCatalog::ensureSeeded();
        TenantSetting::query()->create([
            'center_name' => 'اختبار صورة عقد',
            'feature_flags' => [],
            'operational' => [],
        ]);
        $admin = Role::query()->where('name', 'super_admin')->firstOrFail();
        Sanctum::actingAs(User::factory()->create(['role_id' => $admin->id, 'is_active' => true]));
    }

    public function test_contract_list_and_show_include_vehicle_primary_photo(): void
    {
        $customer = Customer::query()->create([
            'full_name' => 'عميل صورة',
            'phone' => '01055554444',
            'birth_date' => '1990-01-01',
            'license_number' => 'LIC-PHOTO',
            'license_expires_on' => now()->addYear()->toDateString(),
            'status' => 'active',
        ]);
        $vehicle = Vehicle::query()->create([
            'code' => 'CNT-PH-1',
            'plate' => 'ص و ر 7788',
            'brand' => 'كيا',
            'model' => 'سيراتو',
            'year' => 2022,
            'category' => 'سيدان',
            'fuel_type' => 'بنزين',
            'odometer' => 3000,
            'daily_rate' => 500,
            'default_deposit' => 1000,
            'is_active' => true,
        ]);
        $primary = MediaFile::query()->create([
            'disk' => 'local',
            'path' => 'media/vehicle_photos/contract-primary.png',
            'original_name' => 'contract-primary.png',
            'mime_type' => 'image/png',
            'kind' => 'image',
            'collection' => 'vehicle_photos',
            'purpose' => 'primary',
            'size_bytes' => 12,
            'attachable_type' => Vehicle::class,
            'attachable_id' => $vehicle->id,
        ]);
        $contract = Contract::query()->create([
            'number' => 'CNT-PHOTO-1',
            'customer_id' => $customer->id,
            'vehicle_id' => $vehicle->id,
            'status' => 'pending',
            'starts_at' => now()->addDay(),
            'planned_ends_at' => now()->addDays(4),
            'frozen_daily_rate' => 500,
            'frozen_agreed_deposit' => 1000,
            'rent_basis' => 'daily',
        ]);

        $expected = url('/api/media/'.$primary->id.'/file');

        $listRow = collect($this->getJson('/api/contracts?search=CNT-PHOTO&per_page=20')->assertOk()->json('data'))
            ->firstWhere('id', $contract->id);
        $this->assertNotNull($listRow);
        $this->assertSame($expected, $listRow['vehicle']['primary_photo_url'] ?? null);

        $show = $this->getJson('/api/contracts/'.$contract->id)->assertOk()->json('data');
        $this->assertSame($expected, $show['vehicle']['primary_photo_url'] ?? null);
    }
}
