<?php

namespace Tests\Feature;

use App\Models\Contract;
use App\Models\Customer;
use App\Models\Role;
use App\Models\TenantSetting;
use App\Models\User;
use App\Models\Vehicle;
use App\Services\Accounting\AccountingService;
use App\Support\PermissionCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SuperAdminContractPricingTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Contract $contract;

    protected function setUp(): void
    {
        parent::setUp();
        PermissionCatalog::ensureSeeded();
        app(AccountingService::class)->ensureChartOfAccounts();
        TenantSetting::query()->create([
            'center_name' => 'تعديل أسعار',
            'feature_flags' => [],
            'operational' => [],
        ]);
        $role = Role::query()->where('name', 'super_admin')->firstOrFail();
        $this->admin = User::factory()->create(['role_id' => $role->id, 'is_active' => true]);
        Sanctum::actingAs($this->admin);

        $vehicle = Vehicle::query()->create([
            'code' => 'PR-1', 'plate' => 'PR 111', 'brand' => 'كيا', 'model' => 'ريو',
            'year' => 2022, 'category' => 'اقتصادي', 'fuel_type' => 'بنزين',
            'odometer' => 10000, 'daily_rate' => 500, 'default_deposit' => 1000, 'is_active' => true,
        ]);
        $customer = Customer::query()->create([
            'full_name' => 'عميل سعر',
            'phone' => '01000002222',
            'national_id' => '29001010100022',
            'birth_date' => '1990-01-01',
            'license_number' => 'LIC-PR-1',
            'license_expires_on' => '2030-01-01',
        ]);
        $this->contract = Contract::query()->create([
            'number' => 'CNT-PR-1',
            'customer_id' => $customer->id,
            'vehicle_id' => $vehicle->id,
            'status' => 'completed',
            'starts_at' => '2026-12-01 10:00:00',
            'planned_ends_at' => '2026-12-05 10:00:00',
            'actual_ends_at' => '2026-12-05 10:00:00',
            'approved_days' => 4,
            'booked_days' => 4,
            'rent_basis' => 'daily',
            'frozen_daily_rate' => 500,
            'frozen_half_monthly_rate' => 7500,
            'frozen_monthly_rate' => 11000,
            'frozen_daily_km_allowance' => 200,
            'frozen_excess_km_rate' => 5,
            'frozen_agreed_deposit' => 1000,
            'period_rent' => 2000,
            'discount' => 0,
            'other_fees' => 100,
            'final_total' => 2100,
            'total_locked_at' => now(),
        ]);

        app(AccountingService::class)->postContractClose($this->contract->fresh(), $this->admin->id);
    }

    public function test_super_admin_price_change_updates_total_and_rent_journals(): void
    {
        $this->postJson('/api/contracts/'.$this->contract->id.'/pricing', [
            'daily_rate' => 700,
            'half_monthly_rate' => 7500,
            'monthly_rate' => 11000,
            'period_rent_amount' => 2800,
            'daily_km_allowance' => 200,
            'excess_km_rate' => 5,
            'deposit' => 1000,
            'discount' => 0,
            'other_fees' => 100,
        ])->assertOk();

        $fresh = $this->contract->fresh();
        $this->assertSame(700, (int) $fresh->frozen_daily_rate);
        $this->assertSame(2800, (int) $fresh->period_rent);
        $this->assertSame(2900, (int) $fresh->final_total);

        $recognized = app(AccountingService::class)->rentRecognizedNet(
            (int) $fresh->id,
            2026,
            12,
        );
        $this->assertSame(2800, $recognized);
    }

    public function test_daily_rate_change_recomputes_period_rent_even_if_old_amount_is_sent(): void
    {
        $this->postJson('/api/contracts/'.$this->contract->id.'/pricing', [
            'daily_rate' => 700,
            'half_monthly_rate' => 7500,
            'monthly_rate' => 11000,
            'period_rent_amount' => 2000,
            'daily_km_allowance' => 200,
            'excess_km_rate' => 5,
            'deposit' => 1000,
            'discount' => 0,
            'other_fees' => 100,
        ])->assertOk();

        $fresh = $this->contract->fresh();
        $this->assertSame(700, (int) $fresh->frozen_daily_rate);
        $this->assertSame(2800, (int) $fresh->period_rent);
        $this->assertSame(2900, (int) $fresh->final_total);
        $this->assertSame(2800, app(AccountingService::class)->rentRecognizedNet((int) $fresh->id, 2026, 12));
        $this->assertSame(2900, app(\App\Services\Contracts\ContractLedgerMath::class)->chargeTotal($fresh));
    }

    public function test_completed_fee_and_discount_changes_true_up_close_income(): void
    {
        $this->postJson('/api/contracts/'.$this->contract->id.'/pricing', [
            'daily_rate' => 500,
            'period_rent_amount' => 2000,
            'daily_km_allowance' => 200,
            'excess_km_rate' => 5,
            'deposit' => 1500,
            'discount' => 200,
            'other_fees' => 250,
        ])->assertOk();

        $fresh = $this->contract->fresh();
        $this->assertSame(1500, (int) $fresh->frozen_agreed_deposit);
        $this->assertSame(2050, (int) $fresh->final_total);

        $accounting = app(AccountingService::class);
        $this->assertSame(-200, $accounting->contractCloseAccountNet((int) $fresh->id, '4000'));
        $this->assertSame(250, $accounting->contractCloseAccountNet((int) $fresh->id, '4300'));
    }

    public function test_active_contract_rate_change_updates_live_total_and_rent_recognition(): void
    {
        $this->contract->forceFill([
            'status' => 'active',
            'actual_ends_at' => null,
            'final_total' => null,
            'total_locked_at' => null,
            'period_rent' => null,
            'other_fees' => 0,
        ])->save();
        app(AccountingService::class)->realignContractRentRecognition($this->contract->fresh(), $this->admin->id, true);

        $this->postJson('/api/contracts/'.$this->contract->id.'/pricing', [
            'daily_rate' => 700,
            'period_rent_amount' => 2000,
            'daily_km_allowance' => 200,
            'excess_km_rate' => 5,
            'deposit' => 1000,
            'discount' => 0,
            'other_fees' => 0,
        ])->assertOk();

        $fresh = $this->contract->fresh();
        $ledger = app(\App\Services\Contracts\ContractLedgerMath::class);
        $this->assertSame(700, (int) $fresh->frozen_daily_rate);
        $this->assertSame(2800, $ledger->displayPeriodRent($fresh));
        $this->assertSame(2800, $ledger->chargeTotal($fresh));
        $this->assertSame(2800, (int) $fresh->final_total);
        $this->assertSame(2800, app(AccountingService::class)->rentRecognizedNet((int) $fresh->id, 2026, 12));
    }

    public function test_daily_rate_calculator_sets_period_rent_on_half_monthly_contract(): void
    {
        $this->contract->forceFill([
            'approved_days' => 12,
            'booked_days' => 12,
            'starts_at' => '2026-12-01 10:00:00',
            'planned_ends_at' => '2026-12-13 10:00:00',
            'actual_ends_at' => '2026-12-13 10:00:00',
            'rent_basis' => 'half_monthly',
            'frozen_daily_rate' => 500,
            'frozen_half_monthly_rate' => 7500,
            'period_rent' => 6000,
            'other_fees' => 0,
            'final_total' => 6000,
        ])->save();

        $this->postJson('/api/contracts/'.$this->contract->id.'/pricing', [
            'daily_rate' => 600,
            'half_monthly_rate' => 7500,
            'monthly_rate' => 11000,
            'period_rent_amount' => 6000,
            'daily_km_allowance' => 200,
            'excess_km_rate' => 5,
            'deposit' => 1000,
            'discount' => 0,
            'other_fees' => 0,
        ])->assertOk();

        $fresh = $this->contract->fresh();
        $this->assertSame(600, (int) $fresh->frozen_daily_rate);
        $this->assertSame(7200, (int) $fresh->period_rent);
        $this->assertSame(7200, (int) $fresh->final_total);
        $this->assertSame(9000, (int) $fresh->frozen_half_monthly_rate);
    }

    public function test_pending_contract_price_edit_does_not_recheck_unrelated_overlap(): void
    {
        $this->contract->forceFill([
            'status' => 'pending',
            'actual_ends_at' => null,
            'final_total' => null,
            'total_locked_at' => null,
        ])->save();

        $this->postJson('/api/contracts/'.$this->contract->id.'/pricing', [
            'daily_rate' => 650,
            'period_rent_amount' => 2600,
            'daily_km_allowance' => 200,
            'excess_km_rate' => 5,
            'deposit' => 1000,
            'discount' => 0,
            'other_fees' => 100,
        ])->assertOk();

        $fresh = $this->contract->fresh();
        $this->assertSame('pending', $fresh->status);
        $this->assertSame(650, (int) $fresh->frozen_daily_rate);
        $this->assertSame(2600, (int) $fresh->period_rent);
    }

    public function test_price_edit_without_discount_keeps_the_stored_discount(): void
    {
        $this->contract->forceFill(['discount' => 150, 'final_total' => 1950])->save();

        $this->postJson('/api/contracts/'.$this->contract->id.'/pricing', [
            'daily_rate' => 500,
            'period_rent_amount' => 2000,
            'daily_km_allowance' => 200,
            'excess_km_rate' => 5,
            'deposit' => 1000,
            'prepaid_excess_km' => 0,
        ])->assertOk();

        $fresh = $this->contract->fresh();
        $this->assertSame(150, (int) $fresh->discount);
        $this->assertSame(100, (int) $fresh->other_fees);
    }

    public function test_non_super_admin_cannot_change_price_after_approval(): void
    {
        $role = Role::query()->create(['name' => 'desk', 'label' => 'مكتب']);
        $role->permissions()->sync(
            \App\Models\Permission::query()->whereIn('key', ['contracts.view', 'contracts_price.override'])->pluck('id')
        );
        Sanctum::actingAs(User::factory()->create(['role_id' => $role->id, 'is_active' => true]));

        $this->postJson('/api/contracts/'.$this->contract->id.'/pricing', [
            'daily_rate' => 700,
            'daily_km_allowance' => 200,
            'excess_km_rate' => 5,
            'deposit' => 1000,
            'discount' => 0,
            'other_fees' => 100,
        ])->assertForbidden();
    }
}
