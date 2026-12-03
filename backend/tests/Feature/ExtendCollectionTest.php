<?php

namespace Tests\Feature;

use App\Models\Contract;
use App\Models\Customer;
use App\Models\Payment;
use App\Models\Role;
use App\Models\TenantSetting;
use App\Models\User;
use App\Models\Vehicle;
use App\Services\Accounting\AccountingService;
use App\Support\PermissionCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ExtendCollectionTest extends TestCase
{
    use RefreshDatabase;

    private Customer $customer;

    private Vehicle $vehicle;

    protected function setUp(): void
    {
        parent::setUp();
        PermissionCatalog::ensureSeeded();
        TenantSetting::query()->create([
            'center_name' => 'اختبار',
            'feature_flags' => ['showroom' => true],
            'operational' => [
                'require_handover_signature' => false,
                'block_expired_license' => false,
                'block_expired_vehicle_docs' => false,
            ],
        ]);
        $admin = Role::query()->where('name', 'super_admin')->firstOrFail();
        Sanctum::actingAs(User::factory()->create(['role_id' => $admin->id, 'is_active' => true]));
        app(AccountingService::class)->ensureChartOfAccounts();

        $this->customer = Customer::query()->create([
            'full_name' => 'عميل اختبار',
            'phone' => '01001112233',
            'birth_date' => '1990-01-01',
            'license_number' => 'LIC-1',
            'license_expires_on' => now()->addYears(2)->toDateString(),
            'status' => 'active',
        ]);
        $this->vehicle = Vehicle::query()->create([
            'code' => 'T-EXT',
            'plate' => 'TEST EXT',
            'brand' => 'هيونداي',
            'model' => 'إلنترا',
            'year' => 2023,
            'category' => 'اقتصادي',
            'fuel_type' => 'بنزين',
            'odometer' => 10000,
            'daily_rate' => 1000,
            'default_deposit' => 2000,
            'is_active' => true,
        ]);
    }

    private function approvedContract(): int
    {
        $create = $this->postJson('/api/contracts', [
            'payment_amount' => 1000,
            'payment_method' => 'cash',
            'customer_id' => $this->customer->id,
            'vehicle_id' => $this->vehicle->id,
            'starts_at' => now()->toIso8601String(),
            'planned_ends_at' => now()->addDays(4)->toIso8601String(),
            'daily_rate' => 1000,
            'deposit' => 2000,
            'balance_due_on' => now()->addDays(10)->toDateString(),
        ])->assertCreated();
        $id = (int) $create->json('data.id');
        $this->postJson("/api/contracts/{$id}/approve")->assertOk();

        return $id;
    }

    public function test_partial_extension_payment_requires_due_date(): void
    {
        $id = $this->approvedContract();

        $this->postJson("/api/contracts/{$id}/extend", [
            'extension_days' => 3,
            'period_rent' => 2600,
            'payment_amount' => 1000,
            'payment_method' => 'cash',
        ])->assertStatus(422)->assertJsonPath('message', 'حدد تاريخ تحصيل باقي مبلغ التمديد.');

        $before = Contract::query()->findOrFail($id);
        $this->assertSame(5, (int) $before->approved_days);
        $this->assertSame(0, Payment::query()->where('link_id', $id)->where('notes', 'دفعة عند تمديد العقد')->count());
    }

    public function test_partial_extension_payment_records_payment_and_history(): void
    {
        $id = $this->approvedContract();
        $due = now()->addDays(7)->toDateString();

        $extend = $this->postJson("/api/contracts/{$id}/extend", [
            'extension_days' => 3,
            'period_rent' => 2600,
            'payment_amount' => 1000,
            'payment_method' => 'cash',
            'balance_due_on' => $due,
        ])->assertOk();

        $this->assertSame(8, (int) $extend->json('data.approved_days'));
        $this->assertSame(2600, (int) $extend->json('data.extension_history.0.extension_rent'));
        $this->assertSame(1000, (int) $extend->json('data.extension_history.0.payment_amount'));
        $this->assertSame(1600, (int) $extend->json('data.extension_history.0.remaining'));
        $this->assertSame($due, $extend->json('data.extension_history.0.balance_due_on'));
        $this->assertNotEmpty($extend->json('data.balance_due_on'));

        $payment = Payment::query()->where('link_id', $id)->where('notes', 'دفعة عند تمديد العقد')->first();
        $this->assertNotNull($payment);
        $this->assertSame(1000, (int) $payment->amount);
        $this->assertSame('in', $payment->direction);
    }

    public function test_full_extension_payment_clears_due_when_no_balance_left(): void
    {
        $create = $this->postJson('/api/contracts', [
            'payment_amount' => 5000,
            'payment_method' => 'cash',
            'customer_id' => $this->customer->id,
            'vehicle_id' => $this->vehicle->id,
            'starts_at' => now()->subDay()->toIso8601String(),
            'planned_ends_at' => now()->addDays(4)->toIso8601String(),
            'daily_rate' => 1000,
            'deposit' => 2000,
        ])->assertCreated();
        $id = (int) $create->json('data.id');
        $this->postJson("/api/contracts/{$id}/approve")->assertOk();

        $extend = $this->postJson("/api/contracts/{$id}/extend", [
            'extension_days' => 3,
            'period_rent' => 2600,
            'payment_amount' => 2600,
            'payment_method' => 'card',
        ])->assertOk();

        $this->assertSame(0, (int) $extend->json('data.extension_history.0.remaining'));
        $this->assertNull($extend->json('data.extension_history.0.balance_due_on'));
        $this->assertNull($extend->json('data.balance_due_on'));
        $this->assertSame(1, Payment::query()->where('link_id', $id)->where('notes', 'دفعة عند تمديد العقد')->count());
    }

    public function test_extension_payment_above_rent_is_rejected(): void
    {
        $id = $this->approvedContract();

        $this->postJson("/api/contracts/{$id}/extend", [
            'extension_days' => 3,
            'period_rent' => 2600,
            'payment_amount' => 3000,
            'payment_method' => 'cash',
            'balance_due_on' => now()->addDays(7)->toDateString(),
        ])->assertStatus(422)->assertJsonPath('message', 'المحصّل عند التمديد لا يزيد عن إيجار مدة التمديد.');
    }

    public function test_handover_after_full_payment_plus_unpaid_extension_uses_remaining(): void
    {
        $create = $this->postJson('/api/contracts', [
            'payment_amount' => 5000,
            'payment_method' => 'cash',
            'customer_id' => $this->customer->id,
            'vehicle_id' => $this->vehicle->id,
            'starts_at' => now()->toIso8601String(),
            'planned_ends_at' => now()->addDays(4)->toIso8601String(),
            'daily_rate' => 1000,
            'deposit' => 2000,
        ])->assertCreated();
        $id = (int) $create->json('data.id');
        $this->postJson("/api/contracts/{$id}/approve")->assertOk();

        $this->postJson("/api/contracts/{$id}/extend", [
            'extension_days' => 3,
            'period_rent' => 2600,
        ])->assertOk();

        $before = Contract::query()->findOrFail($id);
        $this->assertSame(2600, app(\App\Services\Contracts\ContractLedgerMath::class)->remainingCollectible($before));

        $due = now()->addDays(7)->toDateString();
        $this->postJson("/api/contracts/{$id}/handover", [
            'odometer_out' => 10000,
            'payment_amount' => 1000,
            'payment_method' => 'cash',
            'balance_due_on' => $due,
        ])->assertOk()->assertJsonPath('data.status', 'active');

        $after = Contract::query()->findOrFail($id);
        $this->assertSame(1600, app(\App\Services\Contracts\ContractLedgerMath::class)->remainingCollectible($after));
        $this->assertNotEmpty($after->balance_due_on?->toDateString());
        $this->assertSame(1, Payment::query()->where('link_id', $id)->where('amount', 1000)->where('paid_at', '>', now()->subMinute())->count());
    }

    public function test_extension_without_payment_keeps_history_visible(): void
    {
        $id = $this->approvedContract();

        $extend = $this->postJson("/api/contracts/{$id}/extend", [
            'extension_days' => 3,
            'period_rent' => 2600,
        ])->assertOk();

        $this->assertSame(0, (int) $extend->json('data.extension_history.0.payment_amount'));
        $this->assertSame(2600, (int) $extend->json('data.extension_history.0.remaining'));
        $this->assertNull($extend->json('data.extension_history.0.balance_due_on'));
        $this->assertSame(0, Payment::query()->where('link_id', $id)->where('notes', 'دفعة عند تمديد العقد')->count());
    }
}
