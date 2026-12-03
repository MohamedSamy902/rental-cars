<?php

namespace Tests\Feature;

use App\Models\Contract;
use App\Models\Customer;
use App\Models\CustomerCreditMovement;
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

class EarlyReturnSurplusTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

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
                'require_return_signature' => false,
                'block_on_license_expiry' => false,
                'block_on_national_id_expiry' => false,
            ],
        ]);
        app(AccountingService::class)->ensureChartOfAccounts();

        $this->admin = User::factory()->create([
            'role_id' => Role::query()->where('name', 'super_admin')->value('id'),
            'is_active' => true,
        ]);
        Sanctum::actingAs($this->admin);

        $this->customer = Customer::query()->create([
            'full_name' => 'عميل استلام مبكر',
            'phone' => '01099887766',
            'birth_date' => '1991-05-05',
            'license_number' => 'LIC-ERS-1',
            'license_expires_on' => now()->addYears(2)->toDateString(),
            'status' => 'active',
            'credit_balance' => 0,
        ]);

        $this->vehicle = Vehicle::query()->create([
            'code' => 'ERS-1',
            'plate' => 'ق ق 901',
            'brand' => 'مرسيدس',
            'model' => 'C200',
            'year' => 2025,
            'category' => 'فاخر',
            'fuel_type' => 'بنزين',
            'transmission' => 'أوتوماتيك',
            'seats' => 5,
            'daily_rate' => 4000,
            'default_deposit' => 0,
            'odometer' => 10000,
            'status' => 'available',
            'license_expires_on' => now()->addYear()->toDateString(),
        ]);
    }

    private function createActive25kPaid20kContract(): Contract
    {
        $id = $this->postJson('/api/contracts', [
            'customer_id' => $this->customer->id,
            'vehicle_id' => $this->vehicle->id,
            'starts_at' => now()->toIso8601String(),
            'duration_days' => 5,
            'daily_rate' => 5000,
            'deposit' => 0,
            'payment_amount' => 20000,
            'payment_method' => 'cash',
            'balance_due_on' => now()->addDays(5)->toDateString(),
        ])->assertCreated()->json('data.id');

        $this->postJson("/api/contracts/{$id}/approve")->assertOk();
        $this->postJson("/api/contracts/{$id}/handover", [
            'odometer_out' => 10000,
        ])->assertOk();

        return Contract::query()->findOrFail($id);
    }

    public function test_early_return_with_immediate_refund_balances_contract_and_monthly_accounts(): void
    {
        $contract = $this->createActive25kPaid20kContract();

        $this->postJson("/api/contracts/{$contract->id}/return", [
            'odometer_in' => 10150,
            'returned_at' => now()->addHours(2)->toIso8601String(),
            'period_rent_amount' => 19000,
            'excess_km_amount' => 0,
            'damage_fee' => 0,
            'surplus_action' => 'refund',
            'surplus_payment_method' => 'cash',
        ])->assertOk();

        $contract->refresh();
        $this->customer->refresh();

        $this->assertSame(19000, (int) $contract->final_total);
        $this->assertSame(0, (int) $this->customer->credit_balance);

        $this->assertDatabaseHas('payments', [
            'link_type' => 'contract',
            'link_id' => $contract->id,
            'direction' => 'out',
            'amount' => 1000,
            'method' => 'cash',
        ]);

        // Dossier exposes exact settlement story & net paid = 19,000
        $dossier = $this->getJson("/api/contracts/{$contract->id}")->assertOk()->json('data');
        $this->assertSame(19000, (int) $dossier['ledger']['contract_total']);
        $this->assertSame(20000, (int) $dossier['ledger']['paid_in']);
        $this->assertSame(1000, (int) $dossier['ledger']['paid_out']);
        $this->assertSame(19000, (int) $dossier['ledger']['paid']);
        $this->assertSame(0, (int) $dossier['ledger']['balance']);
        $this->assertSame(0, (int) $dossier['ledger']['surplus']);
        $this->assertSame(25000, (int) $dossier['settlement']['original_total']);
        $this->assertSame(6000, (int) $dossier['settlement']['rent_reduction']);
        $this->assertSame('refund', $dossier['settlement']['surplus_action']);

        // Monthly overview and ledger deduct the 1,000 refund from net_collected & net_operating
        $year = (int) now()->format('Y');
        $month = (int) now()->format('n');
        $overviewMonths = collect($this->getJson('/api/accounting/overview')->assertOk()->json('data.months'));
        $current = $overviewMonths->first(fn (array $m) => (int) $m['year'] === $year && (int) $m['month'] === $month);
        $this->assertNotNull($current);
        $this->assertSame(19000, (int) $current['rent_revenue']);
        $this->assertSame(20000, (int) $current['payments_in']);
        $this->assertSame(1000, (int) $current['client_payouts']);
        $this->assertSame(19000, (int) $current['net_collected']);
        $this->assertSame(0, (int) $current['uncollected']);
        $this->assertSame(19000, (int) $current['net_operating']);

        $ledger = $this->getJson("/api/accounting/months/{$year}/{$month}")->assertOk()->json('data.summary');
        $this->assertSame(19000, (int) $ledger['rent_revenue']);
        $this->assertSame(20000, (int) $ledger['payments_in']);
        $this->assertSame(1000, (int) $ledger['client_payouts']);
        $this->assertSame(19000, (int) $ledger['net_collected']);
        $this->assertSame(0, (int) $ledger['uncollected']);
        $this->assertSame(19000, (int) $ledger['net_operating']);
    }

    public function test_early_return_credit_can_be_inspected_and_refunded_later_from_contract(): void
    {
        $contract = $this->createActive25kPaid20kContract();

        // Return without surplus_action → defaults to credit (backward-compatible)
        $this->postJson("/api/contracts/{$contract->id}/return", [
            'odometer_in' => 10100,
            'returned_at' => now()->addHours(2)->toIso8601String(),
            'period_rent_amount' => 19000,
            'excess_km_amount' => 0,
            'damage_fee' => 0,
        ])->assertOk();

        $this->customer->refresh();
        $this->assertSame(1000, (int) $this->customer->credit_balance);

        // Dossier clearly exposes the 25k → 19k reduction, 1k surplus, and refundable_credit
        $dossier = $this->getJson("/api/contracts/{$contract->id}")->assertOk()->json('data');
        $this->assertSame(25000, (int) $dossier['settlement']['original_total']);
        $this->assertSame(19000, (int) $dossier['settlement']['final_total']);
        $this->assertSame(6000, (int) $dossier['settlement']['rent_reduction']);
        $this->assertSame(1000, (int) $dossier['settlement']['surplus']);
        $this->assertSame(1000, (int) $dossier['settlement']['credited_amount']);
        $this->assertSame(1000, (int) $dossier['settlement']['refundable_credit']);
        $this->assertCount(1, $dossier['credit_movements']);

        // Now refund that 1,000 credit linked to the contract
        $this->postJson("/api/customers/{$this->customer->id}/refund-credit", [
            'amount' => 1000,
            'method' => 'transfer',
            'contract_id' => $contract->id,
            'notes' => 'تحويل فائض الاستلام المبكر للعميل',
        ])->assertOk();

        $this->customer->refresh();
        $this->assertSame(0, (int) $this->customer->credit_balance);
        $this->assertDatabaseHas('customer_credit_movements', [
            'customer_id' => $this->customer->id,
            'contract_id' => $contract->id,
            'direction' => 'debit',
            'reason' => 'refund',
            'amount' => 1000,
        ]);

        // Contract dossier and monthly accounts now balance cleanly to 19,000
        $afterDossier = $this->getJson("/api/contracts/{$contract->id}")->assertOk()->json('data');
        $this->assertSame(19000, (int) $afterDossier['ledger']['paid']);
        $this->assertSame(1000, (int) $afterDossier['ledger']['paid_out']);
        $this->assertSame(0, (int) $afterDossier['ledger']['surplus']);
        $this->assertSame(0, (int) $afterDossier['settlement']['refundable_credit']);

        $year = (int) now()->format('Y');
        $month = (int) now()->format('n');
        $ledger = $this->getJson("/api/accounting/months/{$year}/{$month}")->assertOk()->json('data.summary');
        $this->assertSame(1000, (int) $ledger['client_payouts']);
        $this->assertSame(19000, (int) $ledger['net_collected']);
        $this->assertSame(19000, (int) $ledger['net_operating']);
    }

    public function test_customer_credit_refund_without_contract_and_guards(): void
    {
        $this->customer->update(['credit_balance' => 1500]);

        // Over-limit rejected
        $this->postJson("/api/customers/{$this->customer->id}/refund-credit", [
            'amount' => 2000,
            'method' => 'cash',
        ])->assertStatus(422);

        // Partial refund succeeds and creates journal + cash outflow
        $this->postJson("/api/customers/{$this->customer->id}/refund-credit", [
            'amount' => 500,
            'method' => 'cash',
        ])->assertOk();

        $this->customer->refresh();
        $this->assertSame(1000, (int) $this->customer->credit_balance);
        $payment = Payment::query()
            ->where('link_type', 'customer')
            ->where('link_id', $this->customer->id)
            ->where('direction', 'out')
            ->first();
        $this->assertNotNull($payment);
        $this->assertSame(500, (int) $payment->amount);
        $this->assertDatabaseHas('journal_entries', [
            'source' => 'payment:'.$payment->id,
        ]);

        // Cannot refund more than remaining credit
        $this->assertSame(1, CustomerCreditMovement::query()->where('reason', 'refund')->count());
    }

    public function test_already_closed_legacy_contract_without_audit_before_still_shows_full_settlement(): void
    {
        $contract = $this->createActive25kPaid20kContract();

        $this->postJson("/api/contracts/{$contract->id}/return", [
            'odometer_in' => 10050,
            'returned_at' => now()->addMinutes(5)->toIso8601String(),
            'period_rent_amount' => 19000,
            'excess_km_amount' => 0,
            'damage_fee' => 0,
        ])->assertOk();

        // Simulate a live contract closed before this deploy (AuditLog had no `before` snapshot)
        \App\Models\AuditLog::query()
            ->where('record_type', Contract::class)
            ->where('record_id', $contract->id)
            ->where('action', 'completed')
            ->update(['before' => null]);

        $dossier = $this->getJson("/api/contracts/{$contract->id}")->assertOk()->json('data');
        $this->assertTrue($dossier['settlement']['is_early_return']);
        $this->assertSame(25000, (int) $dossier['settlement']['original_period_rent']);
        $this->assertSame(25000, (int) $dossier['settlement']['original_total']);
        $this->assertSame(19000, (int) $dossier['settlement']['final_total']);
        $this->assertSame(6000, (int) $dossier['settlement']['rent_reduction']);
        $this->assertSame(1000, (int) $dossier['settlement']['surplus']);
        $this->assertSame(1000, (int) $dossier['settlement']['credited_amount']);
        $this->assertSame(1000, (int) $dossier['settlement']['refundable_credit']);
    }
}
