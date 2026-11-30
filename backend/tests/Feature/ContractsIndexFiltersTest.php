<?php

namespace Tests\Feature;

use App\Models\Contract;
use App\Models\Customer;
use App\Models\Role;
use App\Models\TenantSetting;
use App\Models\User;
use App\Models\Vehicle;
use App\Support\PermissionCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ContractsIndexFiltersTest extends TestCase
{
    use RefreshDatabase;

    private Customer $customer;

    private Vehicle $vehicle;

    protected function setUp(): void
    {
        parent::setUp();
        PermissionCatalog::ensureSeeded();
        TenantSetting::query()->create([
            'center_name' => 'اختبار فلاتر',
            'feature_flags' => [],
            'operational' => [],
        ]);
        $admin = Role::query()->where('name', 'super_admin')->firstOrFail();
        Sanctum::actingAs(User::factory()->create(['role_id' => $admin->id, 'is_active' => true]));

        $this->customer = Customer::query()->create([
            'full_name' => 'عميل فلاتر',
            'phone' => '01009998877',
            'birth_date' => '1990-01-01',
            'license_number' => 'LIC-FILTER',
            'license_expires_on' => now()->addYears(2)->toDateString(),
            'status' => 'active',
        ]);
        $this->vehicle = Vehicle::query()->create([
            'code' => 'FLT-1',
            'plate' => 'ف ل 1001',
            'brand' => 'هيونداي',
            'model' => 'إلنترا',
            'year' => 2022,
            'category' => 'اقتصادي',
            'fuel_type' => 'بنزين',
            'odometer' => 1000,
            'daily_rate' => 500,
            'default_deposit' => 1000,
            'is_active' => true,
        ]);
    }

    private function contract(string $number, string $status, string $starts, string $ends): Contract
    {
        return Contract::query()->create([
            'number' => $number,
            'customer_id' => $this->customer->id,
            'vehicle_id' => $this->vehicle->id,
            'status' => $status,
            'starts_at' => $starts,
            'planned_ends_at' => $ends,
            'approved_days' => 3,
            'frozen_daily_rate' => 500,
            'frozen_agreed_deposit' => 1000,
        ]);
    }

    public function test_from_to_overlap_filter_works_with_status_and_sort(): void
    {
        $inRange = $this->contract(
            'C-FLT-IN',
            'active',
            '2026-03-01T10:00:00+02:00',
            '2026-03-10T10:00:00+02:00',
        );
        $before = $this->contract(
            'C-FLT-BEFORE',
            'active',
            '2026-02-01T10:00:00+02:00',
            '2026-02-05T10:00:00+02:00',
        );
        $pending = $this->contract(
            'C-FLT-PEND',
            'pending',
            '2026-03-02T10:00:00+02:00',
            '2026-03-08T10:00:00+02:00',
        );
        $laterStart = $this->contract(
            'C-FLT-LATE',
            'active',
            '2026-03-20T10:00:00+02:00',
            '2026-03-25T10:00:00+02:00',
        );

        $res = $this->getJson('/api/contracts?from=2026-03-01&to=2026-03-15&status=active&sort=starts_at_asc&per_page=50')
            ->assertOk()
            ->json('data');
        $ids = collect($res)->pluck('id')->all();

        $this->assertContains($inRange->id, $ids);
        $this->assertNotContains($before->id, $ids);
        $this->assertNotContains($pending->id, $ids);
        $this->assertNotContains($laterStart->id, $ids);
        $this->assertSame([$inRange->id], array_values(array_intersect($ids, [
            $inRange->id, $before->id, $pending->id, $laterStart->id,
        ])));
    }

    public function test_filters_apply_on_top_of_due_receive_tab(): void
    {
        $old = $this->contract(
            'C-FLT-OLD',
            'active',
            now()->subDays(10)->toIso8601String(),
            now()->subDays(2)->toIso8601String(),
        );
        $newer = $this->contract(
            'C-FLT-NEW',
            'active',
            now()->subDays(4)->toIso8601String(),
            now()->setTime(18, 0)->toIso8601String(),
        );
        $this->contract(
            'C-FLT-LATER',
            'active',
            now()->subDay()->toIso8601String(),
            now()->copy()->addDays(5)->toIso8601String(),
        );

        $default = $this->getJson('/api/contracts?tab=due_receive&per_page=50')->assertOk()->json('data');
        $defaultIds = collect($default)->pluck('id')->all();
        $this->assertContains($old->id, $defaultIds);
        $this->assertContains($newer->id, $defaultIds);

        $sorted = $this->getJson('/api/contracts?tab=due_receive&sort=id_desc&per_page=50')
            ->assertOk()
            ->json('data');
        $sortedIds = collect($sorted)->pluck('id')->all();
        $pair = array_values(array_intersect($sortedIds, [$old->id, $newer->id]));
        $this->assertSame([$newer->id, $old->id], $pair, 'sort=id_desc يتجاوز ترتيب التاب');

        $fromOnly = $this->getJson('/api/contracts?tab=due_receive&from='.now()->toDateString().'&per_page=50')
            ->assertOk()
            ->json('data');
        $fromIds = collect($fromOnly)->pluck('id')->all();
        $this->assertNotContains($old->id, $fromIds);
        $this->assertContains($newer->id, $fromIds);
    }
}
