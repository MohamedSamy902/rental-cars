<?php

namespace Tests\Feature;

use App\Models\Contract;
use App\Models\Customer;
use App\Models\Employee;
use App\Models\Expense;
use App\Models\InventoryItem;
use App\Models\JournalEntry;
use App\Models\OwnerPayout;
use App\Models\PayrollLine;
use App\Models\Permission;
use App\Models\PettyCashAccount;
use App\Models\PettyCashMovement;
use App\Models\Role;
use App\Models\TenantSetting;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\VehicleOwner;
use App\Services\Accounting\AccountingService;
use App\Services\Hr\EmployeeMergeService;
use App\Support\PermissionCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * سدّ ثغرات إدخال/إخراج الفلوس الجديدة (مراجعة الحسابات) — مسارات جديدة فقط، بلا مساس ببيانات قائمة.
 */
class MoneyGatesHardeningTest extends TestCase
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
            'feature_flags' => ['showroom' => true, 'petty_cash' => true, 'inventory' => true, 'hr' => true],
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
            'full_name' => 'عميل ثغرات',
            'phone' => '01011112222',
            'birth_date' => '1990-01-01',
            'license_number' => 'LIC-GATE-1',
            'license_expires_on' => now()->addYears(2)->toDateString(),
            'status' => 'active',
            'credit_balance' => 0,
        ]);
        $this->vehicle = Vehicle::query()->create([
            'code' => 'GATE-1',
            'plate' => 'ج ج 111',
            'brand' => 'تويوتا',
            'model' => 'كورولا',
            'year' => 2024,
            'category' => 'اقتصادي',
            'fuel_type' => 'بنزين',
            'transmission' => 'أوتوماتيك',
            'seats' => 5,
            'daily_rate' => 1000,
            'default_deposit' => 0,
            'odometer' => 10000,
            'status' => 'available',
            'license_expires_on' => now()->addYear()->toDateString(),
        ]);
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    private function newContract(int $paid = 1000, array $extra = [], bool $activate = false): Contract
    {
        $id = $this->postJson('/api/contracts', array_merge([
            'customer_id' => $this->customer->id,
            'vehicle_id' => $this->vehicle->id,
            'starts_at' => now()->toIso8601String(),
            'duration_days' => 4,
            'daily_rate' => 1000,
            'deposit' => 0,
            'payment_amount' => $paid,
            'payment_method' => 'cash',
            'balance_due_on' => now()->addDays(5)->toDateString(),
        ], $extra))->assertCreated()->json('data.id');

        if ($activate) {
            $this->postJson("/api/contracts/{$id}/approve")->assertOk();
            $this->postJson("/api/contracts/{$id}/handover", ['odometer_out' => 10000])->assertOk();
        }

        return Contract::query()->findOrFail($id);
    }

    public function test_manual_payment_rejects_memo_methods_vehicle_link_and_future_dates(): void
    {
        $contract = $this->newContract();

        foreach (['deposit', 'credit'] as $method) {
            $this->postJson('/api/accounting/payments', [
                'amount' => 100, 'method' => $method, 'direction' => 'in',
                'link_type' => 'contract', 'link_id' => $contract->id,
            ])->assertStatus(422);
        }

        $this->postJson('/api/accounting/payments', [
            'amount' => 100, 'method' => 'cash', 'direction' => 'in',
            'link_type' => 'vehicle', 'link_id' => $this->vehicle->id,
        ])->assertStatus(422);

        $this->postJson('/api/accounting/payments', [
            'amount' => 100, 'method' => 'cash', 'direction' => 'in',
            'link_type' => 'contract', 'link_id' => $contract->id,
            'paid_at' => now()->addDays(3)->toDateString(),
        ])->assertStatus(422);

        $this->postJson('/api/accounting/payments', [
            'amount' => 100, 'method' => 'cash', 'direction' => 'in',
            'link_type' => 'contract', 'link_id' => $contract->id,
            'paid_at' => now()->subYears(2)->toDateString(),
        ])->assertStatus(422);

        $this->postJson('/api/accounting/payments', [
            'amount' => 100, 'method' => 'cash', 'direction' => 'in',
            'link_type' => 'contract', 'link_id' => $contract->id,
        ])->assertCreated();
    }

    public function test_outgoing_payment_cannot_exceed_net_paid_on_contract(): void
    {
        $contract = $this->newContract(1000);

        $this->postJson('/api/accounting/payments', [
            'amount' => 99999, 'method' => 'cash', 'direction' => 'out',
            'link_type' => 'contract', 'link_id' => $contract->id,
        ])->assertStatus(422);

        $this->postJson('/api/accounting/payments', [
            'amount' => 1000, 'method' => 'cash', 'direction' => 'out',
            'link_type' => 'contract', 'link_id' => $contract->id,
        ])->assertCreated();

        $this->postJson('/api/accounting/payments', [
            'amount' => 1, 'method' => 'cash', 'direction' => 'out',
            'link_type' => 'contract', 'link_id' => $contract->id,
        ])->assertStatus(422);
    }

    public function test_payment_on_cancelled_contract_is_rejected(): void
    {
        $contract = $this->newContract(1000);
        $this->postJson("/api/contracts/{$contract->id}/cancel", ['reason' => 'اختبار إلغاء'])->assertOk();

        $this->postJson('/api/accounting/payments', [
            'amount' => 100, 'method' => 'cash', 'direction' => 'in',
            'link_type' => 'contract', 'link_id' => $contract->id,
        ])->assertStatus(422);
    }

    public function test_return_before_contract_start_is_rejected(): void
    {
        $contract = $this->newContract(4000, [], true);

        $this->postJson("/api/contracts/{$contract->id}/return", [
            'odometer_in' => 10100,
            'returned_at' => now()->subDays(10)->toIso8601String(),
        ])->assertStatus(422);

        $this->assertSame('active', $contract->fresh()->status);
    }

    public function test_zero_rent_close_stays_zero_and_is_not_repriced_live(): void
    {
        $contract = $this->newContract(0 + 1, [], true);

        $this->postJson("/api/contracts/{$contract->id}/return", [
            'odometer_in' => 10050,
            'returned_at' => now()->addHour()->toIso8601String(),
            'period_rent_amount' => 0,
            'excess_km_amount' => 0,
            'surplus_action' => 'refund',
            'surplus_payment_method' => 'cash',
        ])->assertOk();

        $contract->refresh();
        $this->assertSame(0, (int) $contract->final_total);
        $this->assertNotNull($contract->total_locked_at);

        $ledger = $this->getJson("/api/contracts/{$contract->id}")->assertOk()->json('data.ledger');
        $this->assertSame(0, (int) $ledger['contract_total']);
        $this->assertSame(0, (int) $ledger['balance']);

        $rent = DB::table('journal_lines')
            ->join('journal_entries', 'journal_entries.id', '=', 'journal_lines.journal_entry_id')
            ->join('accounts', 'accounts.id', '=', 'journal_lines.account_id')
            ->whereNull('journal_lines.deleted_at')->whereNull('journal_entries.deleted_at')
            ->where('accounts.code', '4000')
            ->selectRaw('COALESCE(SUM(journal_lines.credit),0) - COALESCE(SUM(journal_lines.debit),0) as v')
            ->value('v');
        $this->assertSame(0, (int) $rent);
    }

    public function test_close_audit_records_manual_overrides(): void
    {
        $contract = $this->newContract(4000, [], true);

        $this->postJson("/api/contracts/{$contract->id}/return", [
            'odometer_in' => 10050,
            'returned_at' => now()->addHour()->toIso8601String(),
            'period_rent_amount' => 500,
            'surplus_action' => 'credit',
        ])->assertOk();

        $log = DB::table('audit_logs')->where('action', 'completed')->where('record_id', $contract->id)->first();
        $after = json_decode((string) $log->after, true);
        $this->assertSame(500, $after['manual_overrides']['period_rent']['applied']);
        $this->assertSame(1000, $after['manual_overrides']['period_rent']['calculated']);
    }

    public function test_credit_refund_tagged_to_contract_is_limited_to_its_surplus(): void
    {
        $contract = $this->newContract(1000);
        $this->customer->update(['credit_balance' => 500]);

        $this->postJson("/api/customers/{$this->customer->id}/refund-credit", [
            'amount' => 300, 'method' => 'cash', 'contract_id' => $contract->id,
        ])->assertStatus(422);

        $this->postJson("/api/customers/{$this->customer->id}/refund-credit", [
            'amount' => 300, 'method' => 'cash',
        ])->assertOk();
        $this->assertSame(200, (int) $this->customer->fresh()->credit_balance);
    }

    public function test_refund_credit_requires_payments_create_permission(): void
    {
        $ops = Role::query()->where('name', 'ops_manager')->firstOrFail();
        $ops->permissions()->sync(Permission::query()->whereIn('key', ['contracts.update'])->pluck('id'));
        Sanctum::actingAs(User::factory()->create(['role_id' => $ops->id, 'is_active' => true]));
        $this->customer->update(['credit_balance' => 500]);

        $this->postJson("/api/customers/{$this->customer->id}/refund-credit", [
            'amount' => 100, 'method' => 'cash',
        ])->assertStatus(403);
    }

    public function test_foreign_currency_deposit_is_not_deducted_as_pounds(): void
    {
        $contract = $this->newContract(1000, ['deposit' => 500, 'deposit_currency' => 'دولار']);
        $this->postJson("/api/contracts/{$contract->id}/deposit", [
            'method' => 'cash', 'receipt_number' => 'R-USD',
        ])->assertCreated();

        $this->postJson("/api/contracts/{$contract->id}/deposit/deduct", [
            'reason' => 'خصم', 'amount' => 200,
        ])->assertStatus(422);

        $this->assertSame(0, DB::table('payments')->where('method', 'deposit')->count());
    }

    public function test_cancel_restores_credit_applied_to_contract(): void
    {
        $contract = $this->newContract(1000);
        $this->customer->update(['credit_balance' => 700]);

        $this->postJson("/api/customers/{$this->customer->id}/apply-credit", [
            'contract_id' => $contract->id, 'amount' => 700,
        ])->assertOk();
        $this->assertSame(0, (int) $this->customer->fresh()->credit_balance);

        $this->postJson("/api/contracts/{$contract->id}/cancel", ['reason' => 'اختبار إلغاء'])->assertOk();

        $this->assertSame(700, (int) $this->customer->fresh()->credit_balance);
    }

    public function test_payroll_unpaid_approved_line_is_carried_into_next_cycle(): void
    {
        $employee = Employee::query()->create(['name' => 'موظف ترحيل', 'base_salary' => 10000, 'status' => 'active']);

        $run = $this->postJson('/api/payroll/draft', ['year' => 2026, 'month' => 8])->assertCreated()->json('data');
        $this->postJson("/api/payroll/{$run['id']}/approve")->assertOk();

        $line = PayrollLine::query()->where('employee_id', $employee->id)->firstOrFail();
        $this->assertSame(10000, (int) $line->carried_over);

        $this->postJson('/api/payroll/draft', ['year' => 2026, 'month' => 9])
            ->assertCreated()
            ->assertJsonPath('data.lines.0.carried_in', 10000)
            ->assertJsonPath('data.lines.0.net_amount', 20000);
    }

    public function test_zero_net_line_advance_is_applied_to_salary_expense_on_approval(): void
    {
        $employee = Employee::query()->create(['name' => 'موظف سلفة كاملة', 'base_salary' => 5000, 'status' => 'active']);
        $this->postJson('/api/salary-advances', [
            'employee_id' => $employee->id, 'amount' => 5000, 'advanced_on' => '2026-08-10',
        ])->assertCreated();

        $run = $this->postJson('/api/payroll/draft', ['year' => 2026, 'month' => 8])->assertCreated()->json('data');
        $this->postJson("/api/payroll/{$run['id']}/approve")->assertOk();

        $lineId = PayrollLine::query()->where('employee_id', $employee->id)->value('id');
        $entry = JournalEntry::query()->where('source', 'payroll_advance_apply:'.$lineId)->first();
        $this->assertNotNull($entry);
        $this->assertSame(5000, (int) $entry->lines()->sum('debit'));
    }

    public function test_payroll_payout_keeps_actual_paid_date_next_to_settlement_month(): void
    {
        $employee = Employee::query()->create(['name' => 'موظف تاريخ فعلي', 'base_salary' => 10000, 'status' => 'active']);
        $run = $this->postJson('/api/payroll/draft', ['year' => 2026, 'month' => 8])->assertCreated()->json('data');
        $this->postJson("/api/payroll/{$run['id']}/approve")->assertOk();
        $lineId = PayrollLine::query()->where('employee_id', $employee->id)->value('id');

        $this->postJson("/api/payroll/lines/{$lineId}/payout", ['amount' => 4000, 'paid_on' => '2026-09-03'])->assertOk();

        $this->assertDatabaseHas('payroll_payouts', [
            'payroll_line_id' => $lineId, 'paid_on' => '2026-08-31', 'actual_paid_on' => '2026-09-03',
        ]);
    }

    public function test_voided_advance_reverses_on_its_original_date(): void
    {
        $employee = Employee::query()->create(['name' => 'موظف إلغاء سلفة', 'base_salary' => 10000, 'status' => 'active']);
        $id = $this->postJson('/api/salary-advances', [
            'employee_id' => $employee->id, 'amount' => 800, 'advanced_on' => '2026-08-10',
        ])->assertCreated()->json('data.id');

        $this->deleteJson("/api/salary-advances/{$id}")->assertOk();

        $void = JournalEntry::query()->where('source', 'salary_advance_void:'.$id)->firstOrFail();
        $this->assertSame('2026-08-10', $void->entry_date->toDateString());
    }

    public function test_direct_expense_rejects_non_cash_style_methods_and_keeps_employee_on_edit(): void
    {
        $employee = Employee::query()->create(['name' => 'موظف مصروف', 'status' => 'active']);

        $this->postJson('/api/expenses', [
            'title' => 'مصروف', 'amount' => 70, 'spent_on' => now()->toDateString(),
            'payment_method' => 'petty_cash', 'scope' => 'general',
            'from_petty_cash' => false,
        ])->assertStatus(422);

        $id = $this->postJson('/api/expenses', [
            'title' => 'مصروف', 'amount' => 70, 'spent_on' => now()->toDateString(),
            'payment_method' => 'cash', 'scope' => 'general', 'employee_id' => $employee->id,
            'from_petty_cash' => false,
        ])->assertCreated()->json('data.id');

        $this->putJson("/api/expenses/{$id}", [
            'title' => 'مصروف معدل', 'amount' => 80, 'spent_on' => now()->toDateString(),
            'payment_method' => 'cash', 'scope' => 'general', 'employee_id' => $employee->id,
            'from_petty_cash' => false,
        ])->assertOk();
        $this->assertSame($employee->id, (int) Expense::query()->findOrFail($id)->employee_id);

        $this->putJson("/api/expenses/{$id}", [
            'title' => 'مصروف معدل 2', 'amount' => 90, 'spent_on' => now()->toDateString(),
            'payment_method' => 'cash', 'scope' => 'general',
            'from_petty_cash' => false,
        ])->assertOk();
        $this->assertSame($employee->id, (int) Expense::query()->findOrFail($id)->employee_id);
    }

    public function test_mirror_expense_cannot_be_edited_to_avoid_double_journal(): void
    {
        $employee = Employee::query()->create(['name' => 'موظف مرآة', 'job_title' => 'فني', 'status' => 'active']);
        $this->admin->update(['employee_id' => $employee->id]);
        $account = PettyCashAccount::query()->create([
            'employee_id' => $employee->id, 'limit_amount' => 10000, 'opening_balance' => 5000, 'balance' => 5000, 'is_active' => true,
        ]);
        PettyCashMovement::query()->create([
            'petty_cash_account_id' => $account->id, 'type' => 'topup', 'source_type' => 'manual_topup',
            'amount' => 5000, 'moved_on' => now()->subDays(3)->toDateString(), 'performed_by' => $this->admin->id,
        ]);
        $item = InventoryItem::query()->create([
            'name' => 'فلتر', 'code' => 'FLT-GATE', 'category' => 'زيوت', 'unit' => 'قطعة', 'reorder_level' => 1,
        ]);
        $this->postJson('/api/inventory/batches', [
            'inventory_item_id' => $item->id, 'quantity' => 2, 'unit_cost' => 100,
            'received_on' => now()->toDateString(), 'from_petty_cash' => true,
            'petty_cash_employee_id' => $employee->id,
        ])->assertCreated();

        $mirrorId = (int) PettyCashMovement::query()->where('source_type', 'inventory_batch')->value('expense_id');
        $journalsBefore = JournalEntry::query()->count();

        $this->putJson("/api/expenses/{$mirrorId}", [
            'title' => 'تعديل مرآة', 'amount' => 200, 'spent_on' => now()->toDateString(),
            'category' => 'مخزون', 'scope' => 'general', 'from_petty_cash' => true,
            'employee_id' => $employee->id,
        ])->assertStatus(422);

        $this->assertSame($journalsBefore, JournalEntry::query()->count());
    }

    public function test_owner_payout_validates_method_and_books_card_on_bank(): void
    {
        $owner = VehicleOwner::query()->create([
            'full_name' => 'مالك اختبار', 'phone' => '01055556666', 'national_id' => '29001010101011',
        ]);
        $this->vehicle->update([
            'owner_id' => $owner->id, 'owner_monthly_amount' => 3000,
            'owner_agreement_starts_on' => '2026-06-01', 'owner_agreement_ends_on' => '2027-06-01',
        ]);

        $this->postJson("/api/owners/{$owner->id}/payouts", ['amount' => 500, 'payment_method' => 'petty_cash'])
            ->assertStatus(422);

        $this->postJson("/api/owners/{$owner->id}/payouts", [
            'amount' => 500, 'payment_method' => 'card', 'paid_on' => now()->toDateString(),
        ])->assertSuccessful();

        $payout = OwnerPayout::query()->firstOrFail();
        $this->assertSame(now()->toDateString(), $payout->actual_paid_on->toDateString());
        $bank = DB::table('journal_lines')
            ->join('accounts', 'accounts.id', '=', 'journal_lines.account_id')
            ->where('journal_lines.journal_entry_id', $payout->journal_entry_id)
            ->where('journal_lines.credit', '>', 0)
            ->value('accounts.code');
        $this->assertSame('1100', $bank);
    }

    public function test_employee_merge_keeps_conflicting_payroll_line_on_source(): void
    {
        $keep = Employee::query()->create(['name' => 'موظف أساسي', 'base_salary' => 6000, 'status' => 'active']);
        $dup = Employee::query()->create(['name' => 'موظف مكرر', 'base_salary' => 6000, 'status' => 'active']);
        $run = $this->postJson('/api/payroll/draft', ['year' => 2026, 'month' => 8])->assertCreated()->json('data');
        $this->postJson("/api/payroll/{$run['id']}/approve")->assertOk();

        app(EmployeeMergeService::class)->mergeInto($dup, $keep, $this->admin);

        $this->assertSame(1, PayrollLine::query()->where('employee_id', $keep->id)->count());
        $this->assertSame(1, PayrollLine::query()->where('employee_id', $dup->id)->count());
    }

    public function test_carry_unpaid_command_is_dry_run_by_default_and_reports_lost_lines(): void
    {
        $employee = Employee::query()->create(['name' => 'موظف قديم', 'base_salary' => 8000, 'status' => 'active']);
        $run = $this->postJson('/api/payroll/draft', ['year' => 2026, 'month' => 6])->assertCreated()->json('data');
        $this->postJson("/api/payroll/{$run['id']}/approve")->assertOk();
        $lineId = (int) PayrollLine::query()->where('employee_id', $employee->id)->value('id');
        // حالة ما قبل الإصلاح: بند معتمد لم يُرحَّل متبقيه.
        PayrollLine::query()->whereKey($lineId)->update(['carried_over' => 0]);

        $this->artisan('payroll:carry-unpaid')->assertSuccessful();
        $this->assertSame(0, (int) PayrollLine::query()->find($lineId)->carried_over);

        $this->artisan('payroll:carry-unpaid', ['--apply' => true])->assertFailed();

        $this->artisan('payroll:carry-unpaid', ['--apply' => true, '--force' => true])->assertSuccessful();
        $this->assertSame(8000, (int) PayrollLine::query()->find($lineId)->carried_over);
    }
}
