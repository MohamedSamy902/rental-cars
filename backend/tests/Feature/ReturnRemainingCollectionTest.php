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
use App\Services\Contracts\ContractLedgerMath;
use App\Support\PermissionCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ReturnRemainingCollectionTest extends TestCase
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
            'license_number' => 'LIC-9',
            'license_expires_on' => now()->addYears(2)->toDateString(),
            'status' => 'active',
        ]);
        $this->vehicle = Vehicle::query()->create([
            'code' => 'T-RET',
            'plate' => 'TEST RET',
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

    /** عقد مدة من التسليم: 5 أيام × 1000 = 5000 — محصّل 3500 عند الإنشاء، متبقٍّ 1500. */
    private function activeContractWithBalance(): int
    {
        $create = $this->postJson('/api/contracts', [
            'payment_amount' => 3500,
            'payment_method' => 'cash',
            'customer_id' => $this->customer->id,
            'vehicle_id' => $this->vehicle->id,
            'starts_at' => now()->toIso8601String(),
            'duration_days' => 5,
            'daily_rate' => 1000,
            'deposit' => 2000,
            'balance_due_on' => now()->addDays(10)->toDateString(),
        ])->assertCreated();
        $id = (int) $create->json('data.id');
        $this->postJson("/api/contracts/{$id}/approve")->assertOk();
        $this->postJson("/api/contracts/{$id}/handover", ['odometer_out' => 10000])->assertOk();

        $contract = Contract::query()->findOrFail($id);
        $this->assertSame('handover_24h', $contract->rental_day_basis);
        $this->assertSame(1500, app(ContractLedgerMath::class)->remainingCollectible($contract));

        return $id;
    }

    public function test_remaining_marked_collected_records_payment_and_clears_balance(): void
    {
        $id = $this->activeContractWithBalance();

        $this->postJson("/api/contracts/{$id}/return", [
            'odometer_in' => 10100,
            'period_rent_amount' => 5000,
            'remaining_collected' => true,
            'remaining_payment_method' => 'cash',
        ])->assertOk()->assertJsonPath('data.status', 'completed');

        $contract = Contract::query()->findOrFail($id);
        $this->assertSame(0, app(ContractLedgerMath::class)->remainingCollectible($contract));
        $this->assertNull($contract->balance_due_on);

        $payment = Payment::query()
            ->where('link_id', $id)
            ->where('notes', 'تحصيل المتبقي عند استلام العربية')
            ->first();
        $this->assertNotNull($payment);
        $this->assertSame(1500, (int) $payment->amount);
        $this->assertSame('in', $payment->direction);
        $this->assertSame('RCT-'.$contract->number, $payment->reference);
    }

    public function test_remaining_marked_deferred_keeps_balance_with_due_date(): void
    {
        $id = $this->activeContractWithBalance();
        $due = now()->addDays(7)->toDateString();

        $this->postJson("/api/contracts/{$id}/return", [
            'odometer_in' => 10100,
            'period_rent_amount' => 5000,
            'remaining_collected' => false,
            'balance_due_on' => $due,
        ])->assertOk()->assertJsonPath('data.status', 'completed');

        $contract = Contract::query()->findOrFail($id);
        $this->assertSame(1500, app(ContractLedgerMath::class)->remainingCollectible($contract));
        $this->assertSame($due, $contract->balance_due_on?->toDateString());
        $this->assertSame(0, Payment::query()
            ->where('link_id', $id)
            ->where('notes', 'تحصيل المتبقي عند استلام العربية')
            ->count());
    }

    public function test_legacy_return_without_flag_keeps_previous_behaviour(): void
    {
        $id = $this->activeContractWithBalance();

        $this->postJson("/api/contracts/{$id}/return", [
            'odometer_in' => 10100,
            'period_rent_amount' => 5000,
        ])->assertOk()->assertJsonPath('data.status', 'completed');

        $contract = Contract::query()->findOrFail($id);
        $this->assertSame(1500, app(ContractLedgerMath::class)->remainingCollectible($contract));
        $this->assertSame(0, Payment::query()
            ->where('link_id', $id)
            ->where('notes', 'تحصيل المتبقي عند استلام العربية')
            ->count());
    }

    public function test_partial_collection_accepts_past_or_future_due_date(): void
    {
        $id = $this->activeContractWithBalance();
        $past = now()->subDays(2)->toDateString();

        $this->postJson('/api/accounting/payments', [
            'amount' => 500,
            'method' => 'cash',
            'direction' => 'in',
            'link_type' => 'contract',
            'link_id' => $id,
            'balance_due_on' => $past,
        ])->assertCreated();

        $this->assertSame($past, Contract::query()->findOrFail($id)->balance_due_on?->toDateString());

        $future = now()->addDays(20)->toDateString();
        $this->postJson('/api/accounting/payments', [
            'amount' => 200,
            'method' => 'cash',
            'direction' => 'in',
            'link_type' => 'contract',
            'link_id' => $id,
            'balance_due_on' => $future,
        ])->assertCreated();

        $contract = Contract::query()->findOrFail($id);
        $this->assertSame($future, $contract->balance_due_on?->toDateString());
        $this->assertSame(800, app(ContractLedgerMath::class)->remainingCollectible($contract));
    }

    public function test_unknown_remaining_payment_method_is_rejected(): void
    {
        $id = $this->activeContractWithBalance();

        $this->postJson("/api/contracts/{$id}/return", [
            'odometer_in' => 10100,
            'remaining_collected' => true,
            'remaining_payment_method' => 'bitcoin',
        ])->assertStatus(422);

        $this->assertSame('active', Contract::query()->findOrFail($id)->status);
    }

    public function test_unpaid_create_handover_and_return_keeps_full_balance_on_customer(): void
    {
        $due = now()->addDays(14)->toDateString();
        $create = $this->postJson('/api/contracts', [
            'payment_amount' => 0,
            'customer_id' => $this->customer->id,
            'vehicle_id' => $this->vehicle->id,
            'starts_at' => now()->toIso8601String(),
            'duration_days' => 5,
            'daily_rate' => 1000,
            'deposit' => 2000,
            'balance_due_on' => $due,
        ])->assertCreated();
        $id = (int) $create->json('data.id');

        $this->postJson("/api/contracts/{$id}/approve")->assertOk();
        $this->postJson("/api/contracts/{$id}/handover", ['odometer_out' => 10000])->assertOk();

        $active = Contract::query()->findOrFail($id);
        $this->assertSame('active', $active->status);
        $this->assertSame(5000, app(ContractLedgerMath::class)->remainingCollectible($active));

        $this->postJson("/api/contracts/{$id}/return", [
            'odometer_in' => 10100,
            'period_rent_amount' => 5000,
            'remaining_collected' => false,
            'balance_due_on' => $due,
        ])->assertOk()->assertJsonPath('data.status', 'completed');

        $done = Contract::query()->findOrFail($id);
        $this->assertSame(5000, app(ContractLedgerMath::class)->remainingCollectible($done));
        $this->assertSame($due, $done->balance_due_on?->toDateString());
        $this->assertSame(0, Payment::query()
            ->where('link_id', $id)
            ->where('direction', 'in')
            ->count());
    }
}
