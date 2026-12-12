<?php

namespace Tests\Feature;

use App\Models\Expense;
use App\Models\InventoryItem;
use App\Models\PettyCashAccount;
use App\Models\PettyCashMovement;
use App\Models\Role;
use App\Models\TenantSetting;
use App\Models\User;
use App\Models\Vehicle;
use App\Services\Accounting\AccountingService;
use App\Support\PermissionCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PettySpendExpenseMirrorTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Vehicle $vehicle;

    private PettyCashAccount $account;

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
        $role = Role::query()->where('name', 'super_admin')->firstOrFail();
        $this->admin = User::factory()->create(['role_id' => $role->id, 'is_active' => true]);
        Sanctum::actingAs($this->admin);
        app(AccountingService::class)->ensureChartOfAccounts();

        $employee = \App\Models\Employee::query()->create([
            'name' => 'موظف مرآة مصروف',
            'job_title' => 'فني',
            'status' => 'active',
        ]);
        $this->admin->update(['employee_id' => $employee->id]);
        $this->account = PettyCashAccount::query()->create([
            'employee_id' => $employee->id,
            'limit_amount' => 10000,
            'opening_balance' => 5000,
            'balance' => 5000,
            'is_active' => true,
        ]);
        PettyCashMovement::query()->create([
            'petty_cash_account_id' => $this->account->id,
            'type' => 'topup',
            'source_type' => 'manual_topup',
            'amount' => 5000,
            'moved_on' => now()->subDays(3)->toDateString(),
            'performed_by' => $this->admin->id,
            'notes' => 'افتتاح',
        ]);
        $this->vehicle = Vehicle::query()->create([
            'code' => 'MIRROR-1',
            'plate' => 'MIR 111',
            'brand' => 'كيا',
            'model' => 'سبورتاج',
            'year' => 2022,
            'category' => 'SUV',
            'fuel_type' => 'بنزين',
            'odometer' => 20000,
            'daily_rate' => 1000,
            'default_deposit' => 2000,
            'is_active' => true,
        ]);
    }

    public function test_work_order_petty_spend_creates_expense_row(): void
    {
        $wo = $this->postJson('/api/work-orders', [
            'vehicle_id' => $this->vehicle->id,
            'workshop' => 'ورشة مرآة',
            'opened_on' => now()->toDateString(),
            'odometer' => 20100,
            'puts_in_maintenance' => false,
            'labor_cost' => 0,
            'next_service_on' => now()->addMonths(2)->toDateString(),
            'lines' => [[
                'description' => 'قطعة من العهدة',
                'part_source' => 'purchase',
                'quantity' => 1,
                'unit_price' => 250,
                'from_petty_cash' => true,
                'petty_cash_employee_id' => $this->account->employee_id,
            ]],
        ])->assertCreated();

        $woId = (int) $wo->json('data.id');
        $movement = PettyCashMovement::query()
            ->where('petty_cash_account_id', $this->account->id)
            ->where('type', 'spend')
            ->where('source_type', 'work_order')
            ->where('work_order_id', $woId)
            ->first();
        $this->assertNotNull($movement);
        $this->assertNotNull($movement->expense_id);

        $expense = Expense::query()->findOrFail($movement->expense_id);
        $this->assertTrue((bool) $expense->from_petty_cash);
        $this->assertSame(250, (int) $expense->amount);
        $this->assertSame('صيانة', $expense->category);
        $this->assertSame($woId, (int) $expense->work_order_id);

        $list = $this->getJson('/api/expenses?employee_id='.$this->account->employee_id)->assertOk();
        $this->assertTrue(collect($list->json('data'))->contains(fn ($r) => (int) $r['id'] === $expense->id));
    }

    public function test_inventory_petty_purchase_creates_expense_row(): void
    {
        $item = InventoryItem::query()->create([
            'name' => 'فلتر زيت',
            'code' => 'FLT-MIRROR',
            'category' => 'زيوت',
            'unit' => 'قطعة',
            'reorder_level' => 1,
        ]);

        $batch = $this->postJson('/api/inventory/batches', [
            'inventory_item_id' => $item->id,
            'quantity' => 2,
            'unit_cost' => 100,
            'received_on' => now()->toDateString(),
            'from_petty_cash' => true,
            'petty_cash_employee_id' => $this->account->employee_id,
        ])->assertCreated();

        $movement = PettyCashMovement::query()
            ->where('petty_cash_account_id', $this->account->id)
            ->where('type', 'spend')
            ->where('source_type', 'inventory_batch')
            ->where('expense_id', '!=', null)
            ->first();
        $this->assertNotNull($movement);
        $this->assertSame(200, (int) $movement->amount);

        $expense = Expense::query()->findOrFail($movement->expense_id);
        $this->assertSame('مخزون', $expense->category);
        $this->assertSame(200, (int) $expense->amount);
        $this->assertNotNull($batch->json('data.id'));
    }

    public function test_backfill_command_mirrors_orphan_spends(): void
    {
        $orphan = PettyCashMovement::query()->create([
            'petty_cash_account_id' => $this->account->id,
            'type' => 'spend',
            'source_type' => '',
            'amount' => 175,
            'moved_on' => now()->subDay()->toDateString(),
            'performed_by' => $this->admin->id,
            'notes' => 'صرف قديم بلا مصروف',
        ]);
        $this->account->update(['balance' => (int) $this->account->balance - 175]);

        $this->artisan('expenses:backfill-from-petty-spends', [
            '--apply' => true,
            '--force' => true,
        ])->assertSuccessful();

        $orphan->refresh();
        $this->assertNotNull($orphan->expense_id);
        $this->assertSame('expense', $orphan->source_type);
        $expense = Expense::query()->findOrFail($orphan->expense_id);
        $this->assertSame(175, (int) $expense->amount);
        $this->assertSame('صرف قديم بلا مصروف', $expense->title);
    }

    public function test_dossier_does_not_double_count_work_order_mirror_in_vehicle_expenses(): void
    {
        $this->postJson('/api/work-orders', [
            'vehicle_id' => $this->vehicle->id,
            'opened_on' => now()->toDateString(),
            'odometer' => 20100,
            'puts_in_maintenance' => false,
            'labor_cost' => 0,
            'next_service_on' => now()->addMonths(2)->toDateString(),
            'lines' => [[
                'description' => 'قطعة من العهدة',
                'part_source' => 'purchase',
                'quantity' => 1,
                'unit_price' => 250,
                'from_petty_cash' => true,
                'petty_cash_employee_id' => $this->account->employee_id,
            ]],
        ])->assertCreated();

        Expense::query()->create([
            'title' => 'وقود عادي',
            'category' => 'وقود',
            'amount' => 100,
            'spent_on' => now()->toDateString(),
            'payment_method' => 'cash',
            'vehicle_id' => $this->vehicle->id,
            'from_petty_cash' => false,
        ]);
        for ($i = 0; $i < 105; $i++) {
            Expense::query()->create([
                'title' => 'مصروف '.$i,
                'category' => 'تشغيل',
                'amount' => 1,
                'spent_on' => now()->toDateString(),
                'payment_method' => 'cash',
                'vehicle_id' => $this->vehicle->id,
                'from_petty_cash' => false,
            ]);
        }

        $ym = now()->format('Y-m');
        $dossier = $this->getJson('/api/vehicles/'.$this->vehicle->id.'/dossier')->assertOk()->json('data');

        $this->assertSame(250, (int) $dossier['totals']['maintenance_cost']);
        $this->assertSame(205, (int) $dossier['totals']['expenses_amount']);
        $expMonth = collect($dossier['charts']['expenses_by_month'])->firstWhere('month', $ym);
        $maintMonth = collect($dossier['charts']['maintenance_by_month'])->firstWhere('month', $ym);
        $this->assertSame(205, (int) $expMonth['amount']);
        $this->assertSame(250, (int) $maintMonth['amount']);
        $this->assertSame(1, (int) $maintMonth['count']);

        $summary = $this->getJson('/api/vehicles/'.$this->vehicle->id.'/monthly-summary')->assertOk()->json('data.months.0');
        $this->assertSame(250, (int) $summary['maintenance']);
        $this->assertSame(205, (int) $summary['expenses']);
    }
}
