<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Role;
use App\Models\User;
use App\Models\Vehicle;
use App\Support\PermissionCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class OwnerVehicleContractRequiredFieldsTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Customer $customer;

    private Vehicle $vehicle;

    protected function setUp(): void
    {
        parent::setUp();
        PermissionCatalog::ensureSeeded();
        $this->admin = User::factory()->create([
            'role_id' => Role::query()->where('name', 'super_admin')->firstOrFail()->id,
            'is_active' => true,
        ]);
        Sanctum::actingAs($this->admin);
        $this->customer = Customer::query()->create([
            'full_name' => 'عميل إلزام',
            'phone' => '01099887766',
            'birth_date' => '1992-01-01',
            'license_number' => 'LIC-REQ',
            'license_expires_on' => now()->addYears(2)->toDateString(),
            'status' => 'active',
        ]);
        $this->vehicle = Vehicle::query()->create([
            'code' => 'REQ-1',
            'plate' => 'ر ق ب 1',
            'brand' => 'نيسان',
            'model' => 'صني',
            'year' => 2022,
            'category' => 'اقتصادي',
            'fuel_type' => 'بنزين',
            'odometer' => 1000,
            'daily_rate' => 500,
            'default_deposit' => 1500,
            'chassis_number' => 'REQCHS00001',
            'is_active' => true,
        ]);
    }

    public function test_owner_create_requires_phone_national_id_and_id_images(): void
    {
        $this->injectRequiredCreateFields = false;
        $this->postJson('/api/owners', [
            'full_name' => 'مالك ناقص',
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['phone', 'nationality', 'national_id', 'id_front_path', 'id_back_path']);

        $this->injectRequiredCreateFields = true;
        $this->postJson('/api/owners', [
            'full_name' => 'مالك مكتمل',
            'phone' => '01011112222',
            'nationality' => 'مصري',
            'national_id' => '29001011234567',
            'id_front_path' => 'tests/owners/front.jpg',
            'id_back_path' => 'tests/owners/back.jpg',
        ])->assertCreated();
    }

    public function test_vehicle_create_requires_chassis_number(): void
    {
        $this->injectRequiredCreateFields = false;
        $this->postJson('/api/vehicles', [
            'plate_letters' => 'أ ب ج',
            'plate_numbers' => '7788',
            'brand' => 'هيونداي',
            'model' => 'إكسينت',
            'year' => 2021,
            'category' => 'اقتصادي',
            'fuel_type' => 'بنزين',
            'odometer' => 2000,
            'daily_rate' => 600,
            'default_deposit' => 2000,
            'chassis_number' => '',
        ])->assertStatus(422)->assertJsonValidationErrors(['chassis_number']);
    }

    public function test_vehicle_with_owner_requires_agreement_dates_and_monthly_amount(): void
    {
        $this->injectRequiredCreateFields = false;
        $ownerId = \App\Models\VehicleOwner::query()->create([
            'full_name' => 'مالك تواريخ',
            'phone' => '01022223333',
            'national_id' => '29001019999888',
            'is_active' => true,
        ])->id;

        $this->postJson('/api/vehicles', [
            'plate_letters' => 'أ ب ج',
            'plate_numbers' => '8899',
            'brand' => 'نيسان',
            'model' => 'صني',
            'year' => 2020,
            'category' => 'اقتصادي',
            'fuel_type' => 'بنزين',
            'odometer' => 1000,
            'daily_rate' => 500,
            'default_deposit' => 1500,
            'chassis_number' => 'CHSREQOWN01',
            'owner_id' => $ownerId,
        ])->assertStatus(422)->assertJsonValidationErrors([
            'owner_monthly_amount',
            'owner_agreement_starts_on',
            'owner_agreement_ends_on',
        ]);
    }

    public function test_contract_create_allows_zero_payment_with_balance_due(): void
    {
        $this->injectRequiredCreateFields = false;
        $starts = now()->addDay()->startOfHour();
        $ends = $starts->copy()->addDays(2);
        $due = now()->addDays(3)->toDateString();

        $this->postJson('/api/contracts', [
            'customer_id' => $this->customer->id,
            'vehicle_id' => $this->vehicle->id,
            'starts_at' => $starts->toDateTimeString(),
            'planned_ends_at' => $ends->toDateTimeString(),
            'daily_rate' => 500,
        ])->assertStatus(422)->assertJsonValidationErrors(['payment_amount']);

        // صفر بلا تاريخ تحصيل = مرفوض
        $this->postJson('/api/contracts', [
            'customer_id' => $this->customer->id,
            'vehicle_id' => $this->vehicle->id,
            'starts_at' => $starts->toDateTimeString(),
            'planned_ends_at' => $ends->toDateTimeString(),
            'daily_rate' => 500,
            'payment_amount' => 0,
        ])->assertStatus(422)->assertJsonValidationErrors(['balance_due_on']);

        $this->postJson('/api/contracts', [
            'customer_id' => $this->customer->id,
            'vehicle_id' => $this->vehicle->id,
            'starts_at' => $starts->toDateTimeString(),
            'planned_ends_at' => $ends->toDateTimeString(),
            'daily_rate' => 500,
            'payment_amount' => -50,
        ])->assertStatus(422)->assertJsonValidationErrors(['payment_amount']);

        // start→+٢ أيام تقويمية شاملة = ٣ أيام × 500 = 1500 — دفعة أعلى من السقف تترفض
        $this->postJson('/api/contracts', [
            'customer_id' => $this->customer->id,
            'vehicle_id' => $this->vehicle->id,
            'starts_at' => $starts->toDateTimeString(),
            'planned_ends_at' => $ends->toDateTimeString(),
            'daily_rate' => 500,
            'payment_amount' => 1501,
        ])->assertStatus(422)->assertJsonValidationErrors(['payment_amount']);

        // صفر مع تاريخ تحصيل = مسموح (المتبقي كله على العميل)
        $zero = $this->postJson('/api/contracts', [
            'customer_id' => $this->customer->id,
            'vehicle_id' => $this->vehicle->id,
            'starts_at' => $starts->toDateTimeString(),
            'planned_ends_at' => $ends->toDateTimeString(),
            'daily_rate' => 500,
            'payment_amount' => 0,
            'balance_due_on' => $due,
        ])->assertCreated();
        $createdId = (int) $zero->json('data.id');
        $this->assertNotNull(
            \App\Models\Contract::query()->findOrFail($createdId)->balance_due_on
        );
        $this->assertSame(
            0,
            \App\Models\Payment::query()->where('link_id', $createdId)->where('direction', 'in')->count()
        );

        $laterStarts = $ends->copy()->addDay();
        $laterEnds = $laterStarts->copy()->addDays(2);
        $this->postJson('/api/contracts', [
            'customer_id' => $this->customer->id,
            'vehicle_id' => $this->vehicle->id,
            'starts_at' => $laterStarts->toDateTimeString(),
            'planned_ends_at' => $laterEnds->toDateTimeString(),
            'daily_rate' => 500,
            'payment_amount' => 500,
            'payment_method' => 'cash',
            'balance_due_on' => $due,
        ])->assertCreated();
    }
}
