<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Customer;
use App\Models\JournalLine;
use App\Models\Role;
use App\Models\TenantSetting;
use App\Models\User;
use App\Models\Vehicle;
use App\Services\Accounting\AccountingService;
use App\Support\PermissionCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ContractLifecycleTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Customer $customer;

    private Vehicle $vehicle;

    protected function setUp(): void
    {
        parent::setUp();
        PermissionCatalog::ensureSeeded();
        TenantSetting::query()->create([
            'center_name' => 'اختبار',
            'feature_flags' => [
                'showroom' => true, 'petty_cash' => true, 'inventory' => true,
                'department_notice' => true, 'chat' => true, 'evaluations' => true, 'hr' => true,
            ],
            'operational' => [
                'require_handover_signature' => true,
                'block_expired_license' => false,
                'block_expired_vehicle_docs' => false,
            ],
        ]);
        $admin = Role::query()->where('name', 'super_admin')->firstOrFail();
        $this->user = User::factory()->create(['role_id' => $admin->id, 'is_active' => true]);
        Sanctum::actingAs($this->user);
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
            'code' => 'T-001',
            'plate' => 'TEST 111',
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

    public function test_full_happy_path_approve_handover_return_and_reports(): void
    {
        $create = $this->postJson('/api/contracts', [
            'payment_amount' => 1,
            'payment_method' => 'cash',
            'customer_id' => $this->customer->id,
            'vehicle_id' => $this->vehicle->id,
            'starts_at' => now()->toIso8601String(),
            'planned_ends_at' => now()->addDays(3)->toIso8601String(),
            'daily_rate' => 1000,
            'deposit' => 2000,
        ]);
        $create->assertCreated();
        $id = $create->json('data.id');

        $this->postJson("/api/contracts/{$id}/approve")->assertOk();
        $this->postJson("/api/contracts/{$id}/deposit", [
            'method' => 'cash',
            'receipt_number' => 'R-1',
        ])->assertCreated();
        $signature = 'sig-'.str_repeat('client-ok-', 6);
        $this->postJson("/api/contracts/{$id}/handover", [
            'odometer_out' => 10000,
            'signature_data' => $signature,
            'accessories' => [
                ['name' => 'مثلث تحذير', 'expected_qty' => 1, 'actual_qty' => 1, 'ok' => true],
            ],
        ])->assertOk();
        $this->postJson("/api/contracts/{$id}/return", [
            'odometer_in' => 10300,
            'damage_fee' => 100,
            'signature_data' => $signature,
            'damages' => [
                ['position' => 'الباب الأمامي', 'description' => 'خدش سطحي'],
            ],
        ])->assertOk()
            ->assertJsonPath('data.status', 'completed');

        $this->getJson('/api/reports/summary')
            ->assertOk()
            ->assertJsonPath('data.completed_contracts', 1);

        $this->getJson('/api/accounting/overview')
            ->assertOk()
            ->assertJsonStructure(['data' => ['months', 'accounts', 'payments_in']]);
    }

    public function test_prepaid_excess_km_covers_usage_and_bills_only_beyond(): void
    {
        $create = $this->postJson('/api/contracts', [
            'payment_amount' => 1000,
            'payment_method' => 'cash',
            'customer_id' => $this->customer->id,
            'vehicle_id' => $this->vehicle->id,
            'starts_at' => now()->startOfDay()->toIso8601String(),
            'planned_ends_at' => now()->startOfDay()->addDays(2)->toIso8601String(), // ٣ أيام تقويمية
            'daily_rate' => 1000,
            'daily_km_allowance' => 200,
            'excess_km_rate' => 5,
            'prepaid_excess_km' => 1000,
            'balance_due_on' => now()->addDays(5)->toDateString(),
        ])->assertCreated();

        $id = (int) $create->json('data.id');
        $this->assertSame(1000, (int) $create->json('data.prepaid_excess_km'));
        $this->assertSame(5000, (int) $create->json('data.prepaid_excess_km_amount'));

        $this->postJson("/api/contracts/{$id}/approve")->assertOk();
        $this->postJson("/api/contracts/{$id}/deposit", [
            'method' => 'cash',
            'receipt_number' => 'R-PRE',
        ])->assertCreated();
        $signature = 'sig-'.str_repeat('prepaid-ok-', 5);
        $this->postJson("/api/contracts/{$id}/handover", [
            'odometer_out' => 10000,
            'signature_data' => $signature,
        ])->assertOk();

        // 3 days × 200 = 600 allowed; driven 1800 → excess 1200; prepaid 1000 → billable 200 × 5 = 1000.
        $ret = $this->postJson("/api/contracts/{$id}/return", [
            'odometer_in' => 11800,
            'returned_at' => now()->startOfDay()->addDays(2)->toIso8601String(),
            'signature_data' => $signature,
        ])->assertOk();

        $this->assertSame(1200, (int) $ret->json('data.excess_km'));
        $this->assertSame(1000, (int) $ret->json('data.excess_km_amount'));
        $this->assertSame(5000, (int) $ret->json('data.prepaid_excess_km_amount'));
        // period_rent 3000 + prepaid 5000 + extra 1000 = 9000
        $this->assertSame(9000, (int) $ret->json('data.final_total'));

        $income4100 = Account::query()->where('code', '4100')->firstOrFail();
        $credit = (int) JournalLine::query()->where('account_id', $income4100->id)->sum('credit');
        $this->assertSame(6000, $credit);
    }

    public function test_return_accepts_manual_excess_km_amount_override(): void
    {
        $create = $this->postJson('/api/contracts', [
            'payment_amount' => 1000,
            'payment_method' => 'cash',
            'customer_id' => $this->customer->id,
            'vehicle_id' => $this->vehicle->id,
            'starts_at' => now()->startOfDay()->toIso8601String(),
            'planned_ends_at' => now()->startOfDay()->addDays(2)->toIso8601String(),
            'daily_rate' => 1000,
            'daily_km_allowance' => 200,
            'excess_km_rate' => 5,
            'prepaid_excess_km' => 1000,
            'balance_due_on' => now()->addDays(5)->toDateString(),
        ])->assertCreated();

        $id = (int) $create->json('data.id');
        $this->postJson("/api/contracts/{$id}/approve")->assertOk();
        $this->postJson("/api/contracts/{$id}/deposit", [
            'method' => 'cash',
            'receipt_number' => 'R-OVR',
        ])->assertCreated();
        $signature = 'sig-'.str_repeat('override-', 5);
        $this->postJson("/api/contracts/{$id}/handover", [
            'odometer_out' => 10000,
            'signature_data' => $signature,
        ])->assertOk();

        // 3 days × 200 = 600 allowed; driven 1800 → excess 1200; automatic excess total would be 6000.
        // Manual input is the whole excess fee: the prepaid package amount is not added again.
        $ret = $this->postJson("/api/contracts/{$id}/return", [
            'odometer_in' => 11800,
            'returned_at' => now()->startOfDay()->addDays(2)->toIso8601String(),
            'excess_km_amount' => 2000,
            'signature_data' => $signature,
        ])->assertOk();

        $this->assertSame(1200, (int) $ret->json('data.excess_km'));
        $this->assertSame(2000, (int) $ret->json('data.excess_km_amount'));
        $this->assertSame(5000, (int) $ret->json('data.prepaid_excess_km_amount'));
        // period_rent 3000 + manual excess total 2000 = 5000
        $this->assertSame(5000, (int) $ret->json('data.final_total'));

        $income4100 = Account::query()->where('code', '4100')->firstOrFail();
        $credit = (int) JournalLine::query()->where('account_id', $income4100->id)->sum('credit');
        $this->assertSame(2000, $credit);
    }

    public function test_correct_return_fixes_wrong_odometer_and_excess_fee(): void
    {
        $create = $this->postJson('/api/contracts', [
            'payment_amount' => 1000,
            'payment_method' => 'cash',
            'customer_id' => $this->customer->id,
            'vehicle_id' => $this->vehicle->id,
            'starts_at' => now()->startOfDay()->toIso8601String(),
            'planned_ends_at' => now()->startOfDay()->addDays(2)->toIso8601String(),
            'daily_rate' => 1000,
            'daily_km_allowance' => 200,
            'excess_km_rate' => 5,
            'prepaid_excess_km' => 0,
            'balance_due_on' => now()->addDays(5)->toDateString(),
        ])->assertCreated();
        $id = (int) $create->json('data.id');
        $this->postJson("/api/contracts/{$id}/approve")->assertOk();
        $this->postJson("/api/contracts/{$id}/deposit", [
            'method' => 'cash',
            'receipt_number' => 'R-FIX',
        ])->assertCreated();
        $signature = 'sig-'.str_repeat('fixodo-', 5);
        $this->postJson("/api/contracts/{$id}/handover", [
            'odometer_out' => 10000,
            'signature_data' => $signature,
        ])->assertOk();

        // Wrong odometer at return: 30000 instead of 10600 → huge excess.
        $this->postJson("/api/contracts/{$id}/return", [
            'odometer_in' => 30000,
            'returned_at' => now()->startOfDay()->addDays(2)->toIso8601String(),
            'signature_data' => $signature,
        ])->assertOk()
            ->assertJsonPath('data.excess_km_amount', 97000); // (20000-600)*5

        $fixed = $this->postJson("/api/contracts/{$id}/correct-return", [
            'odometer_in' => 10600,
            'notes' => 'تصحيح غلط إدخال العداد',
        ])->assertOk();

        $this->assertSame(10600, (int) $fixed->json('data.odometer_in'));
        $this->assertSame(0, (int) $fixed->json('data.excess_km'));
        $this->assertSame(0, (int) $fixed->json('data.excess_km_amount'));
        $this->assertSame(3000, (int) $fixed->json('data.final_total'));

        $income4100 = Account::query()->where('code', '4100')->firstOrFail();
        $net4100 = (int) JournalLine::query()->where('account_id', $income4100->id)
            ->selectRaw('COALESCE(SUM(credit), 0) - COALESCE(SUM(debit), 0) as n')
            ->value('n');
        $this->assertSame(0, $net4100);
        $this->assertTrue(
            \App\Models\JournalEntry::query()
                ->where('source', 'like', 'contract_close_excess_adj:'.$id.':%')
                ->exists()
        );

        $audit = \App\Models\AuditLog::query()
            ->where('action', 'return_corrected')
            ->where('record_id', $id)
            ->latest('id')
            ->first();
        $this->assertNotNull($audit);
        $this->assertSame(30000, (int) ($audit->before['odometer_in'] ?? 0));
        $this->assertSame(10600, (int) ($audit->after['odometer_in'] ?? 0));
        $this->assertSame(97000, (int) ($audit->before['excess_km_amount'] ?? 0));
        $this->assertSame(0, (int) ($audit->after['excess_km_amount'] ?? 0));

        $sentence = app(\App\Services\Operations\AuditNarrator::class)
            ->summarize($audit, 'مدير أعلى', 'مدير أعلى');
        $this->assertStringContainsString('العداد من 30000 إلى 10600', $sentence);
        $this->assertStringContainsString('رسوم كم الزيادة من 97000 إلى 0', $sentence);
    }

    public function test_correct_return_manual_total_excludes_prepaid_package(): void
    {
        $create = $this->postJson('/api/contracts', [
            'payment_amount' => 1000,
            'payment_method' => 'cash',
            'customer_id' => $this->customer->id,
            'vehicle_id' => $this->vehicle->id,
            'starts_at' => now()->startOfDay()->toIso8601String(),
            'planned_ends_at' => now()->startOfDay()->addDays(2)->toIso8601String(),
            'daily_rate' => 1000,
            'daily_km_allowance' => 200,
            'excess_km_rate' => 5,
            'prepaid_excess_km' => 1000,
            'balance_due_on' => now()->addDays(5)->toDateString(),
        ])->assertCreated();
        $id = (int) $create->json('data.id');
        $this->postJson("/api/contracts/{$id}/approve")->assertOk();
        $this->postJson("/api/contracts/{$id}/deposit", [
            'method' => 'cash',
            'receipt_number' => 'R-FIX-PRE',
        ])->assertCreated();
        $signature = 'sig-'.str_repeat('correction-prepaid-', 4);
        $this->postJson("/api/contracts/{$id}/handover", [
            'odometer_out' => 10000,
            'signature_data' => $signature,
        ])->assertOk();

        $this->postJson("/api/contracts/{$id}/return", [
            'odometer_in' => 11800,
            'returned_at' => now()->startOfDay()->addDays(2)->toIso8601String(),
            'signature_data' => $signature,
        ])->assertOk()
            ->assertJsonPath('data.final_total', 9000);

        $corrected = $this->postJson("/api/contracts/{$id}/correct-return", [
            'excess_km_amount' => 2000,
            'notes' => 'إجمالي كم الزيادة المعتمد',
        ])->assertOk();
        $this->assertSame(2000, (int) $corrected->json('data.excess_km_amount'));
        $this->assertSame(5000, (int) $corrected->json('data.final_total'));

        $income4100 = Account::query()->where('code', '4100')->firstOrFail();
        $net4100 = (int) JournalLine::query()->where('account_id', $income4100->id)
            ->selectRaw('COALESCE(SUM(credit), 0) - COALESCE(SUM(debit), 0) as n')
            ->value('n');
        $this->assertSame(2000, $net4100);

        $correctedAgain = $this->postJson("/api/contracts/{$id}/correct-return", [
            'excess_km_amount' => 3000,
            'notes' => 'تعديل لاحق للإجمالي اليدوي',
        ])->assertOk();
        $this->assertSame(6000, (int) $correctedAgain->json('data.final_total'));

        $net4100 = (int) JournalLine::query()->where('account_id', $income4100->id)
            ->selectRaw('COALESCE(SUM(credit), 0) - COALESCE(SUM(debit), 0) as n')
            ->value('n');
        $this->assertSame(3000, $net4100);
    }

    public function test_correct_return_forbidden_for_non_super_admin(): void
    {
        $create = $this->postJson('/api/contracts', [
            'payment_amount' => 1000,
            'payment_method' => 'cash',
            'customer_id' => $this->customer->id,
            'vehicle_id' => $this->vehicle->id,
            'starts_at' => now()->startOfDay()->toIso8601String(),
            'planned_ends_at' => now()->startOfDay()->addDays(2)->toIso8601String(),
            'daily_rate' => 1000,
            'daily_km_allowance' => 200,
            'excess_km_rate' => 5,
            'prepaid_excess_km' => 0,
            'balance_due_on' => now()->addDays(5)->toDateString(),
        ])->assertCreated();
        $id = (int) $create->json('data.id');
        $this->postJson("/api/contracts/{$id}/approve")->assertOk();
        $this->postJson("/api/contracts/{$id}/deposit", [
            'method' => 'cash',
            'receipt_number' => 'R-OPS',
        ])->assertCreated();
        $signature = 'sig-'.str_repeat('ops-', 6);
        $this->postJson("/api/contracts/{$id}/handover", [
            'odometer_out' => 10000,
            'signature_data' => $signature,
        ])->assertOk();
        $this->postJson("/api/contracts/{$id}/return", [
            'odometer_in' => 30000,
            'returned_at' => now()->startOfDay()->addDays(2)->toIso8601String(),
            'signature_data' => $signature,
        ])->assertOk();

        $ops = Role::query()->where('name', 'ops_manager')->firstOrFail();
        $manager = User::factory()->create(['role_id' => $ops->id, 'is_active' => true]);
        Sanctum::actingAs($manager);

        $this->postJson("/api/contracts/{$id}/correct-return", [
            'odometer_in' => 10600,
        ])->assertForbidden();
    }

    public function test_unused_prepaid_excess_km_is_not_refunded(): void
    {
        $vehicle = Vehicle::query()->create([
            'code' => 'T-PRE-2',
            'plate' => 'TEST 222',
            'brand' => 'هيونداي',
            'model' => 'أكسنت',
            'year' => 2022,
            'category' => 'اقتصادي',
            'fuel_type' => 'بنزين',
            'odometer' => 5000,
            'daily_rate' => 1000,
            'default_deposit' => 2000,
            'is_active' => true,
        ]);

        $create = $this->postJson('/api/contracts', [
            'payment_amount' => 1000,
            'payment_method' => 'cash',
            'customer_id' => $this->customer->id,
            'vehicle_id' => $vehicle->id,
            'starts_at' => now()->startOfDay()->toIso8601String(),
            'planned_ends_at' => now()->startOfDay()->addDays(2)->toIso8601String(), // ٣ أيام تقويمية
            'daily_rate' => 1000,
            'daily_km_allowance' => 200,
            'excess_km_rate' => 5,
            'prepaid_excess_km' => 1000,
            'balance_due_on' => now()->addDays(5)->toDateString(),
        ])->assertCreated();
        $id = (int) $create->json('data.id');

        $this->postJson("/api/contracts/{$id}/approve")->assertOk();
        $this->postJson("/api/contracts/{$id}/deposit", [
            'method' => 'cash',
            'receipt_number' => 'R-UNDER',
        ])->assertCreated();
        $signature = 'sig-'.str_repeat('under-use-', 5);
        $this->postJson("/api/contracts/{$id}/handover", [
            'odometer_out' => 5000,
            'signature_data' => $signature,
        ])->assertOk();

        // allowed 600; driven 900 → excess 300 < prepaid 1000 → no additional charge.
        $ret = $this->postJson("/api/contracts/{$id}/return", [
            'odometer_in' => 5900,
            'returned_at' => now()->startOfDay()->addDays(2)->toIso8601String(),
            'signature_data' => $signature,
        ])->assertOk();

        $this->assertSame(300, (int) $ret->json('data.excess_km'));
        $this->assertSame(0, (int) $ret->json('data.excess_km_amount'));
        $this->assertSame(5000, (int) $ret->json('data.prepaid_excess_km_amount'));
        $this->assertSame(8000, (int) $ret->json('data.final_total'));
    }

    public function test_cancel_before_handover_is_allowed(): void
    {
        $create = $this->postJson('/api/contracts', [
            'payment_amount' => 1,
            'payment_method' => 'cash',
            'customer_id' => $this->customer->id,
            'vehicle_id' => $this->vehicle->id,
            'starts_at' => now()->addDay()->toIso8601String(),
            'planned_ends_at' => now()->addDays(4)->toIso8601String(),
        ])->assertCreated();

        $id = $create->json('data.id');
        $this->postJson("/api/contracts/{$id}/cancel", ['reason' => 'طلب العميل'])
            ->assertOk()
            ->assertJsonPath('data.status', 'cancelled');
    }

    public function test_overlap_is_rejected(): void
    {
        $this->postJson('/api/contracts', [
            'payment_amount' => 1,
            'payment_method' => 'cash',
            'customer_id' => $this->customer->id,
            'vehicle_id' => $this->vehicle->id,
            'starts_at' => '2026-11-01T10:00:00',
            'planned_ends_at' => '2026-11-05T10:00:00',
        ])->assertCreated();

        $this->postJson('/api/contracts', [
            'payment_amount' => 1,
            'payment_method' => 'cash',
            'customer_id' => $this->customer->id,
            'vehicle_id' => $this->vehicle->id,
            'starts_at' => '2026-11-03T10:00:00',
            'planned_ends_at' => '2026-11-07T10:00:00',
        ])->assertStatus(422);
    }

    public function test_extend_active_contract_updates_same_row_with_history(): void
    {
        $create = $this->postJson('/api/contracts', [
            'payment_amount' => 1,
            'payment_method' => 'cash',
            'customer_id' => $this->customer->id,
            'vehicle_id' => $this->vehicle->id,
            'starts_at' => now()->subDay()->toIso8601String(),
            'planned_ends_at' => now()->addDays(2)->toIso8601String(),
            'daily_rate' => 1000,
            'deposit' => 2000,
            'balance_due_on' => now()->addDays(5)->toDateString(),
        ])->assertCreated();
        $sourceId = (int) $create->json('data.id');
        $frozenRate = (int) $create->json('data.frozen_daily_rate');

        $this->postJson("/api/contracts/{$sourceId}/approve")->assertOk();
        $this->postJson("/api/contracts/{$sourceId}/deposit", [
            'method' => 'cash',
            'receipt_number' => 'R-EXT',
        ])->assertCreated();
        $signature = 'sig-'.str_repeat('extend-ok-', 5);
        $this->postJson("/api/contracts/{$sourceId}/handover", [
            'odometer_out' => 10000,
            'signature_data' => $signature,
        ])->assertOk()->assertJsonPath('data.status', 'active');

        $newEnd = now()->addDays(10)->toIso8601String();
        $extend = $this->postJson("/api/contracts/{$sourceId}/extend", [
            'planned_ends_at' => $newEnd,
            'period_rent' => 8000,
        ])->assertOk();

        $this->assertSame($sourceId, (int) $extend->json('data.id'));
        $this->assertSame('active', $extend->json('data.status'));
        $this->assertNull($extend->json('data.extended_from_contract_id'));
        $this->assertIsArray($extend->json('data.extension_history'));
        $this->assertCount(1, $extend->json('data.extension_history'));
        $this->assertGreaterThan(2, (int) $extend->json('data.approved_days'));
        $this->assertSame(8000, (int) $extend->json('data.extension_history.0.extension_rent'));
        $this->assertGreaterThan(8000, (int) $extend->json('data.extension_history.0.period_rent'));

        $this->getJson("/api/contracts/{$sourceId}")
            ->assertOk()
            ->assertJsonPath('data.status', 'active')
            ->assertJsonPath('data.id', $sourceId);
    }

    public function test_extend_keeps_daily_basis_when_only_few_days_added(): void
    {
        $create = $this->postJson('/api/contracts', [
            'payment_amount' => 1,
            'payment_method' => 'cash',
            'customer_id' => $this->customer->id,
            'vehicle_id' => $this->vehicle->id,
            'starts_at' => now()->toIso8601String(),
            'planned_ends_at' => now()->addDays(9)->toIso8601String(),
            'daily_rate' => 1000,
            'half_monthly_rate' => 15000,
            'monthly_rate' => 22000,
            'deposit' => 2000,
            'balance_due_on' => now()->addDays(5)->toDateString(),
        ])->assertCreated();
        $id = (int) $create->json('data.id');
        $this->assertSame('daily', $create->json('data.rent_basis'));

        $this->postJson("/api/contracts/{$id}/approve")->assertOk();
        $this->postJson("/api/contracts/{$id}/deposit", [
            'method' => 'cash',
            'receipt_number' => 'R-TIER',
        ])->assertCreated();
        $signature = 'sig-'.str_repeat('tier-ok-', 5);
        $this->postJson("/api/contracts/{$id}/handover", [
            'odometer_out' => 10000,
            'signature_data' => $signature,
        ])->assertOk();

        // ٩ → ١٢ يوماً: المجموع دخل عتبة نص شهري لكن الإضافة ٣ أيام فقط → يبقى يومي
        $extend = $this->postJson("/api/contracts/{$id}/extend", [
            'extension_days' => 3,
            'period_rent' => 3000,
        ])->assertOk();

        $this->assertSame('daily', $extend->json('data.rent_basis'));
        $this->assertSame(1000, (int) $extend->json('data.frozen_daily_rate'));
        $this->assertGreaterThanOrEqual(11, (int) $extend->json('data.approved_days'));
        $this->assertSame(3000, (int) $extend->json('data.extension_history.0.extension_rent'));
    }

    public function test_extend_upgrades_to_monthly_when_added_span_is_full_month(): void
    {
        $create = $this->postJson('/api/contracts', [
            'payment_amount' => 1,
            'payment_method' => 'cash',
            'customer_id' => $this->customer->id,
            'vehicle_id' => $this->vehicle->id,
            'starts_at' => now()->toIso8601String(),
            'planned_ends_at' => now()->addDays(14)->toIso8601String(), // ١٥ يوماً تقويمية
            'daily_rate' => 1000,
            'half_monthly_rate' => 15000,
            'monthly_rate' => 22000,
            'deposit' => 2000,
            'balance_due_on' => now()->addDays(5)->toDateString(),
        ])->assertCreated();
        $id = (int) $create->json('data.id');
        $this->assertSame('half_monthly', $create->json('data.rent_basis'));

        $this->postJson("/api/contracts/{$id}/approve")->assertOk();
        $this->postJson("/api/contracts/{$id}/deposit", [
            'method' => 'cash',
            'receipt_number' => 'R-MON',
        ])->assertCreated();
        $signature = 'sig-'.str_repeat('month-ok', 5);
        $this->postJson("/api/contracts/{$id}/handover", [
            'odometer_out' => 10000,
            'signature_data' => $signature,
        ])->assertOk();

        // ١٥ + ٣٠ = ٤٥: المدة المضافة شهر كامل → شهري
        $extend = $this->postJson("/api/contracts/{$id}/extend", [
            'extension_days' => 30,
            'period_rent' => 22000,
        ])->assertOk();

        $this->assertSame('monthly', $extend->json('data.rent_basis'));
        // سابق ١٥×نص شهري ١٥٠٠٠ + تمديد ٢٢٠٠٠ = ٣٧٠٠٠ على ٤٥ يوماً شهري
        $this->assertSame(24667, (int) $extend->json('data.frozen_monthly_rate'));
        $this->assertSame(22000, (int) $extend->json('data.extension_history.0.extension_rent'));
        $this->assertSame(15000, (int) $extend->json('data.extension_history.0.previous_period_rent'));
    }

    public function test_extend_rejects_completed_contract(): void
    {
        $create = $this->postJson('/api/contracts', [
            'payment_amount' => 1,
            'payment_method' => 'cash',
            'customer_id' => $this->customer->id,
            'vehicle_id' => $this->vehicle->id,
            'starts_at' => now()->subDays(2)->toIso8601String(),
            'planned_ends_at' => now()->addDays(5)->toIso8601String(),
            'daily_rate' => 1000,
            'deposit' => 2000,
            'balance_due_on' => now()->addDays(5)->toDateString(),
        ])->assertCreated();
        $sourceId = (int) $create->json('data.id');
        $this->postJson("/api/contracts/{$sourceId}/approve")->assertOk();
        $this->postJson("/api/contracts/{$sourceId}/deposit", [
            'method' => 'cash',
            'receipt_number' => 'R-EARLY',
        ])->assertCreated();
        $signature = 'sig-'.str_repeat('early-ret-', 5);
        $this->postJson("/api/contracts/{$sourceId}/handover", [
            'odometer_out' => 10000,
            'signature_data' => $signature,
        ])->assertOk();

        $this->postJson("/api/contracts/{$sourceId}/return", [
            'odometer_in' => 10150,
            'signature_data' => $signature,
        ])->assertOk()->assertJsonPath('data.status', 'completed');

        $this->postJson("/api/contracts/{$sourceId}/extend", [
            'extension_days' => 7,
            'period_rent' => 10000,
        ])->assertStatus(422);
    }
}
