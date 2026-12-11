<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Employee;
use App\Models\Expense;
use App\Models\Permission;
use App\Models\PettyCashAccount;
use App\Models\PettyCashMovement;
use App\Models\Role;
use App\Models\TenantSetting;
use App\Models\User;
use App\Models\Vehicle;
use App\Services\Accounting\AccountingService;
use App\Services\Operations\ExpenseService;
use App\Services\Operations\PettyCashService;
use App\Support\PermissionCatalog;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PettyCashExpensesHardeningTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Employee $haitham;

    private Employee $otherEmployee;

    private Vehicle $vehicle;

    protected function setUp(): void
    {
        parent::setUp();
        PermissionCatalog::ensureSeeded();
        app(AccountingService::class)->ensureChartOfAccounts();

        TenantSetting::query()->create([
            'center_name' => 'اختبار RPM',
            'feature_flags' => ['petty_cash' => true],
            'operational' => ['expense_ask_petty_cash_source' => true],
        ]);

        $adminRole = Role::query()->where('name', 'super_admin')->firstOrFail();
        $this->admin = User::factory()->create([
            'name' => 'محمد المدير',
            'role_id' => $adminRole->id,
            'is_active' => true,
        ]);

        $this->haitham = Employee::query()->create([
            'name' => 'هيثم',
            'job_title' => 'مشرف تشغيل',
            'hired_on' => now()->subYear()->toDateString(),
            'base_salary' => 6000,
            'status' => 'active',
        ]);

        $this->otherEmployee = Employee::query()->create([
            'name' => 'كريم',
            'job_title' => 'سائق',
            'hired_on' => now()->subYear()->toDateString(),
            'base_salary' => 4500,
            'status' => 'active',
        ]);

        $this->vehicle = Vehicle::query()->create([
            'code' => 'VEH-8801',
            'plate' => 'ق و 8801',
            'brand' => 'هيونداي',
            'model' => 'إلنترا',
            'year' => 2024,
            'category' => 'سيدان',
            'fuel_type' => 'بنزين',
            'odometer' => 15000,
            'odometer_source' => 'manual',
            'daily_rate' => 900,
            'default_deposit' => 2000,
            'is_active' => true,
        ]);
    }

    /**
     * @param  list<string>  $roleKeys
     * @param  list<string>  $directKeys
     */
    private function makeUser(string $name, ?int $employeeId, array $roleKeys, array $directKeys = [], ?Role $sharedRole = null): User
    {
        $role = $sharedRole ?? Role::query()->create([
            'name' => 'role_'.md5($name.microtime(true)),
            'label' => 'دور '.$name,
        ]);
        if (! $sharedRole) {
            $role->permissions()->sync(Permission::query()->whereIn('key', $roleKeys)->pluck('id'));
        }

        $user = User::factory()->create([
            'name' => $name,
            'role_id' => $role->id,
            'employee_id' => $employeeId,
            'is_active' => true,
        ]);

        if ($directKeys !== []) {
            $user->directPermissions()->sync(Permission::query()->whereIn('key', $directKeys)->pluck('id'));
        }

        return $user;
    }

    public function test_1_toggle_off_auto_charges_expense_to_employee_petty_cash(): void
    {
        // Admin opens custody for Haitham with 2000
        Sanctum::actingAs($this->admin);
        $this->postJson('/api/petty-cash', [
            'employee_id' => $this->haitham->id,
            'balance' => 2000,
        ])->assertCreated();

        // Turn OFF "ask petty cash source" question
        $this->putJson('/api/settings/operational', [
            'operational' => ['expense_ask_petty_cash_source' => false],
        ])->assertOk();

        // Haitham submits expense WITHOUT toggling from_petty_cash (or explicitly false)
        $haithamUser = $this->makeUser('هيثم', $this->haitham->id, ['expenses.create', 'expenses.view']);
        Sanctum::actingAs($haithamUser);

        $this->getJson('/api/me')
            ->assertOk()
            ->assertJsonPath('operational_flags.expense_ask_petty_cash_source', false);

        $res = $this->postJson('/api/expenses', [
            'title' => 'غسيل عربية',
            'scope' => 'general',
            'category' => 'تشغيل',
            'amount' => 150,
            'spent_on' => now()->toDateString(),
            'from_petty_cash' => false,
        ])->assertCreated();

        $res->assertJsonPath('data.from_petty_cash', true)
            ->assertJsonPath('data.payment_method', 'petty_cash')
            ->assertJsonPath('data.employee_id', $this->haitham->id);

        $account = PettyCashAccount::query()->where('employee_id', $this->haitham->id)->firstOrFail();
        $this->assertSame(1850, (int) $account->balance);
    }

    public function test_1_employee_is_forced_to_petty_cash_even_if_from_petty_false_is_sent(): void
    {
        Sanctum::actingAs($this->admin);
        $this->postJson('/api/petty-cash', [
            'employee_id' => $this->haitham->id,
            'balance' => 500,
        ])->assertCreated();

        $haithamUser = $this->makeUser('هيثم', $this->haitham->id, ['expenses.create', 'expenses.view']);
        Sanctum::actingAs($haithamUser);

        $res = $this->postJson('/api/expenses', [
            'title' => 'مستلزمات مكتب',
            'scope' => 'general',
            'amount' => 120,
            'spent_on' => now()->toDateString(),
            'from_petty_cash' => false,
            'payment_method' => 'cash',
        ])->assertCreated();

        $res->assertJsonPath('data.from_petty_cash', true)
            ->assertJsonPath('data.payment_method', 'petty_cash')
            ->assertJsonPath('data.employee_id', $this->haitham->id);

        $account = PettyCashAccount::query()->where('employee_id', $this->haitham->id)->firstOrFail();
        $this->assertSame(380, (int) $account->balance);
    }

    public function test_1_manager_can_still_record_non_petty_expense_when_requested(): void
    {
        Sanctum::actingAs($this->admin);

        $res = $this->postJson('/api/expenses', [
            'title' => 'مستلزمات مكتب إداري',
            'scope' => 'general',
            'amount' => 120,
            'spent_on' => now()->toDateString(),
            'from_petty_cash' => false,
            'payment_method' => 'cash',
        ])->assertCreated();

        $res->assertJsonPath('data.from_petty_cash', false)
            ->assertJsonPath('data.payment_method', 'cash');
    }


    public function test_1_expense_from_zero_balance_goes_negative(): void
    {
        Sanctum::actingAs($this->admin);
        $this->postJson('/api/petty-cash', [
            'employee_id' => $this->haitham->id,
            'balance' => 0,
        ])->assertCreated();

        $haithamUser = $this->makeUser('هيثم', $this->haitham->id, ['expenses.create', 'expenses.view']);
        Sanctum::actingAs($haithamUser);

        $this->postJson('/api/expenses', [
            'title' => 'صرف والرصيد صفر',
            'scope' => 'general',
            'amount' => 80,
            'spent_on' => now()->toDateString(),
        ])->assertCreated()
            ->assertJsonPath('data.from_petty_cash', true);

        $account = PettyCashAccount::query()->where('employee_id', $this->haitham->id)->firstOrFail();
        $this->assertSame(-80, (int) $account->balance);
    }

    public function test_1_expense_from_petty_cash_can_push_balance_below_zero(): void
    {
        Sanctum::actingAs($this->admin);
        $this->postJson('/api/petty-cash', [
            'employee_id' => $this->haitham->id,
            'balance' => 100,
        ])->assertCreated();

        $haithamUser = $this->makeUser('هيثم', $this->haitham->id, ['expenses.create', 'expenses.view']);
        Sanctum::actingAs($haithamUser);

        $this->postJson('/api/expenses', [
            'title' => 'وقود طارئ',
            'scope' => 'general',
            'amount' => 250,
            'spent_on' => now()->toDateString(),
            'from_petty_cash' => true,
            'employee_id' => $this->haitham->id,
        ])->assertCreated()
            ->assertJsonPath('data.from_petty_cash', true);

        $account = PettyCashAccount::query()->where('employee_id', $this->haitham->id)->firstOrFail();
        $this->assertSame(-150, (int) $account->balance);
    }

    public function test_expense_auto_opens_missing_custody_and_goes_negative(): void
    {
        $this->assertNull(
            PettyCashAccount::query()->where('employee_id', $this->haitham->id)->first()
        );

        $haithamUser = $this->makeUser('هيثم بلا عهدة', $this->haitham->id, ['expenses.create', 'expenses.view']);
        Sanctum::actingAs($haithamUser);

        $this->postJson('/api/expenses', [
            'title' => 'مصروف بلا عهدة مسبقة',
            'scope' => 'general',
            'amount' => 180,
            'spent_on' => now()->toDateString(),
            'from_petty_cash' => true,
            'employee_id' => $this->haitham->id,
        ])->assertCreated()
            ->assertJsonPath('data.from_petty_cash', true);

        $account = PettyCashAccount::query()->where('employee_id', $this->haitham->id)->firstOrFail();
        $this->assertTrue((bool) $account->is_active);
        $this->assertSame(-180, (int) $account->balance);
        $this->assertTrue(
            AuditLog::query()->where('action', 'petty_cash_auto_opened')->where('record_id', $account->id)->exists()
        );
    }

    public function test_expense_reactivates_inactive_custody_and_goes_negative(): void
    {
        $account = PettyCashAccount::query()->create([
            'employee_id' => $this->haitham->id,
            'limit_amount' => 0,
            'opening_balance' => 0,
            'balance' => 40,
            'is_active' => false,
        ]);

        $haithamUser = $this->makeUser('هيثم عهدة موقوفة', $this->haitham->id, ['expenses.create', 'expenses.view']);
        Sanctum::actingAs($haithamUser);

        $this->postJson('/api/expenses', [
            'title' => 'مصروف على عهدة موقوفة',
            'scope' => 'general',
            'amount' => 100,
            'spent_on' => now()->toDateString(),
            'from_petty_cash' => true,
            'employee_id' => $this->haitham->id,
        ])->assertCreated();

        $account->refresh();
        $this->assertTrue((bool) $account->is_active);
        $this->assertSame(-60, (int) $account->balance);
        $this->assertTrue(
            AuditLog::query()->where('action', 'petty_cash_reactivated')->where('record_id', $account->id)->exists()
        );
    }

    public function test_2_expense_scope_general_vs_vehicle_enforced(): void
    {
        Sanctum::actingAs($this->admin);

        // scope=general must strip any vehicle_id
        $general = $this->postJson('/api/expenses', [
            'title' => 'إيجار مكتب',
            'scope' => 'general',
            'amount' => 500,
            'spent_on' => now()->toDateString(),
            'vehicle_id' => $this->vehicle->id,
            'from_petty_cash' => false,
        ])->assertCreated();
        $general->assertJsonPath('data.vehicle_id', null);

        // scope=vehicle without vehicle_id must fail 422
        $this->postJson('/api/expenses', [
            'title' => 'زيت عربية',
            'scope' => 'vehicle',
            'amount' => 300,
            'spent_on' => now()->toDateString(),
            'from_petty_cash' => false,
        ])->assertStatus(422)
            ->assertJsonFragment(['message' => 'اختر العربية عند تسجيل مصروف عربيات.']);

        // scope=vehicle with vehicle_id succeeds (and user with expenses.create can fetch /vehicles)
        $this->getJson('/api/vehicles')->assertOk();

        $carExp = $this->postJson('/api/expenses', [
            'title' => 'بنزين عربية',
            'scope' => 'vehicle',
            'amount' => 300,
            'spent_on' => now()->toDateString(),
            'vehicle_id' => $this->vehicle->id,
            'from_petty_cash' => false,
        ])->assertCreated();
        $carExp->assertJsonPath('data.vehicle_id', $this->vehicle->id);
    }

    public function test_3_self_topup_permission_enabled_per_employee_independently(): void
    {
        $sharedRole = Role::query()->create(['name' => 'field_ops_shared', 'label' => 'عمليات ميدانية']);
        $sharedRole->permissions()->sync(
            Permission::query()->whereIn('key', ['expenses.create', 'expenses.view'])->pluck('id')
        );

        $haithamUser = $this->makeUser('هيثم', $this->haitham->id, [], [], $sharedRole);
        $karimUser = $this->makeUser('كريم', $this->otherEmployee->id, [], [], $sharedRole);

        // Admin enables petty_cash.self_topup ONLY for Haitham (via StaffController)
        Sanctum::actingAs($this->admin);
        $this->putJson("/api/staff/{$haithamUser->id}", [
            'direct_permission_keys' => ['petty_cash.self_topup'],
        ])->assertOk()
            ->assertJsonPath('data.direct_permission_keys.0', 'petty_cash.self_topup');

        // Haitham logs in and adds 10,000 to his own custody
        Sanctum::actingAs($haithamUser->fresh());
        $this->getJson('/api/me')
            ->assertOk()
            ->assertJsonFragment(['petty_cash.self_topup']);

        $topupRes = $this->postJson('/api/petty-cash/self-topup', [
            'amount' => 10000,
            'moved_on' => now()->toDateString(),
            'notes' => 'استلام عهدة من الخزنة',
        ])->assertCreated();

        $topupRes->assertJsonPath('data.account.balance', 10000)
            ->assertJsonPath('data.movement.performed_by', $haithamUser->id)
            ->assertJsonPath('data.movement.source_type', 'self_topup')
            ->assertJsonPath('data.movement.balance_before', 0)
            ->assertJsonPath('data.movement.balance_after', 10000);

        $haithamAccount = PettyCashAccount::query()->where('employee_id', $this->haitham->id)->firstOrFail();

        // Admin creates Karim's account too
        Sanctum::actingAs($this->admin);
        $this->postJson('/api/petty-cash', [
            'employee_id' => $this->otherEmployee->id,
            'balance' => 3000,
        ])->assertCreated();
        $karimAccount = PettyCashAccount::query()->where('employee_id', $this->otherEmployee->id)->firstOrFail();

        // Haitham sees ONLY his own account in /petty-cash and gets 403 on Karim's (IDOR protection)
        Sanctum::actingAs($haithamUser->fresh());
        $list = $this->getJson('/api/petty-cash')->assertOk();
        $this->assertCount(1, $list->json('data'));
        $this->assertSame($haithamAccount->id, $list->json('data.0.id'));
        $this->getJson("/api/petty-cash/{$haithamAccount->id}")->assertOk();
        $this->getJson("/api/petty-cash/{$karimAccount->id}")->assertForbidden();

        // Haitham cannot manage/return/adjust
        $this->postJson("/api/petty-cash/{$haithamAccount->id}/move", [
            'type' => 'return',
            'amount' => 500,
        ])->assertForbidden();

        // Karim (SAME role, no direct grant) gets 403 on self-topup!
        Sanctum::actingAs($karimUser->fresh());
        $this->postJson('/api/petty-cash/self-topup', [
            'amount' => 10000,
        ])->assertForbidden();
    }

    public function test_4_exact_db_balance_1900_plus_13000_equals_14900_and_no_drift(): void
    {
        Sanctum::actingAs($this->admin);

        // Start with 1900
        $this->postJson('/api/petty-cash', [
            'employee_id' => $this->haitham->id,
            'balance' => 1900,
        ])->assertCreated()
            ->assertJsonPath('data.balance', 1900);

        $account = PettyCashAccount::query()->where('employee_id', $this->haitham->id)->firstOrFail();

        // Add 13000 (even passed as numeric string "13000") -> must equal EXACTLY 14900
        $this->postJson("/api/petty-cash/{$account->id}/move", [
            'type' => 'topup',
            'amount' => '13000',
            'notes' => 'تغذية جديدة',
        ], ['Idempotency-Key' => 'topup-13000-key'])->assertOk()
            ->assertJsonPath('data.account.balance', 14900);

        // Replaying the same Idempotency-Key must NOT add another 13000
        $this->postJson("/api/petty-cash/{$account->id}/move", [
            'type' => 'topup',
            'amount' => '13000',
            'notes' => 'تغذية جديدة',
        ], ['Idempotency-Key' => 'topup-13000-key'])->assertOk()
            ->assertHeader('Idempotency-Replayed', 'true');

        $this->assertSame(14900, (int) $account->fresh()->balance);

        // Spend 100 -> 14800
        $expRes = $this->postJson('/api/expenses', [
            'title' => 'بنزين',
            'scope' => 'general',
            'amount' => 100,
            'spent_on' => now()->toDateString(),
            'from_petty_cash' => true,
            'employee_id' => $this->haitham->id,
        ])->assertCreated();
        $expenseId = (int) $expRes->json('data.id');
        $this->assertSame(14800, (int) $account->fresh()->balance);

        // Edit the expense from 100 to 250 -> reversal must have known user (NOT null) and balance must be 14650
        $this->putJson("/api/expenses/{$expenseId}", [
            'title' => 'بنزين معدل',
            'scope' => 'general',
            'amount' => 250,
            'spent_on' => now()->toDateString(),
            'from_petty_cash' => true,
            'employee_id' => $this->haitham->id,
        ])->assertOk();

        $this->assertSame(14650, (int) $account->fresh()->balance);
        $reversal = PettyCashMovement::query()
            ->where('petty_cash_account_id', $account->id)
            ->where('type', 'reversal')
            ->first();
        $this->assertNotNull($reversal);
        $this->assertSame($this->admin->id, (int) $reversal->performed_by);

        // Create >12 small movements on the same day (crossing movement IDs 9->10->13) to verify numeric sorting
        for ($i = 1; $i <= 12; $i++) {
            $this->postJson('/api/expenses', [
                'title' => "مصروف صغير #{$i}",
                'scope' => 'general',
                'amount' => 10,
                'spent_on' => now()->toDateString(),
                'from_petty_cash' => true,
                'employee_id' => $this->haitham->id,
            ])->assertCreated();
        }

        // Expected: 14650 - (12 * 10) = 14530
        $this->assertSame(14530, (int) $account->fresh()->balance);
        $dossier = $this->getJson("/api/petty-cash/{$account->id}")->assertOk();
        $dossier->assertJsonPath('data.summary.balance', 14530)
            ->assertJsonPath('data.summary.total_topup', 14900)
            ->assertJsonPath('data.summary.total_spent', 370)
            ->assertJsonPath('data.summary.opening_balance', 0);

        // Verify newest ledger row has exact final running balance = 14530
        $this->assertSame(14530, $dossier->json('data.ledger.0.running_balance'));
    }

    public function test_5_audit_log_records_who_when_amount_type_before_after_and_blocks_anonymous(): void
    {
        // Service layer MUST refuse null / unknown actor
        $pettyService = app(PettyCashService::class);
        $expenseService = app(ExpenseService::class);

        try {
            $pettyService->openOrTopup($this->haitham->id, 1000, 0, null);
            $this->fail('Expected DomainException for null userId in PettyCashService');
        } catch (DomainException $e) {
            $this->assertStringContainsString('بدون مستخدم معروف', $e->getMessage());
        }

        try {
            $expenseService->create([
                'title' => 'مصروف مجهول',
                'amount' => 10,
                'spent_on' => now()->toDateString(),
                'from_petty_cash' => false,
            ], null);
            $this->fail('Expected DomainException for null userId in ExpenseService');
        } catch (DomainException $e) {
            $this->assertStringContainsString('بدون مستخدم معروف', $e->getMessage());
        }

        // Now run real authenticated operations and verify complete AuditLog entries
        Sanctum::actingAs($this->admin);
        $this->postJson('/api/petty-cash', [
            'employee_id' => $this->haitham->id,
            'balance' => 1900,
        ])->assertCreated();

        $this->postJson('/api/expenses', [
            'title' => 'موقف سيارة',
            'scope' => 'general',
            'amount' => 10,
            'spent_on' => now()->toDateString(),
            'from_petty_cash' => true,
            'employee_id' => $this->haitham->id,
        ])->assertCreated();

        $spendAudit = AuditLog::query()
            ->where('action', 'petty_cash_spend')
            ->latest('id')
            ->first();
        $this->assertNotNull($spendAudit);
        $this->assertSame($this->admin->id, (int) $spendAudit->user_id);
        $this->assertSame(1900, (int) ($spendAudit->before['balance'] ?? -1));
        $this->assertSame(1890, (int) ($spendAudit->after['balance'] ?? -1));
        $this->assertSame(10, (int) ($spendAudit->after['amount'] ?? -1));
        $this->assertSame('spend', $spendAudit->after['type'] ?? null);

        $expAudit = AuditLog::query()
            ->where('action', 'expense_created')
            ->latest('id')
            ->first();
        $this->assertNotNull($expAudit);
        $this->assertSame($this->admin->id, (int) $expAudit->user_id);
        $this->assertSame(10, (int) ($expAudit->after['amount'] ?? -1));

        // Ensure NO petty cash movement was created with performed_by = null
        $this->assertSame(0, PettyCashMovement::query()->whereNull('performed_by')->count());
    }

    public function test_6_manager_employee_expense_report_filters_by_employee_and_date(): void
    {
        Sanctum::actingAs($this->admin);

        $d1 = now()->subDays(5)->toDateString();
        $d2 = now()->subDays(2)->toDateString();
        $today = now()->toDateString();

        // Setup Haitham custody + movements across dates (including small 10 EGP spend)
        $this->postJson('/api/petty-cash', [
            'employee_id' => $this->haitham->id,
            'balance' => 1900,
            'moved_on' => $d1,
        ])->assertCreated();

        $this->postJson('/api/expenses', [
            'title' => 'وقود قديم',
            'scope' => 'general',
            'amount' => 200,
            'spent_on' => $d1,
            'from_petty_cash' => true,
            'employee_id' => $this->haitham->id,
        ])->assertCreated();

        $this->postJson('/api/expenses', [
            'title' => 'باركنج صغير',
            'scope' => 'general',
            'amount' => 10,
            'spent_on' => $d2,
            'from_petty_cash' => true,
            'employee_id' => $this->haitham->id,
        ])->assertCreated();

        $this->postJson('/api/expenses', [
            'title' => 'غسيل',
            'scope' => 'vehicle',
            'vehicle_id' => $this->vehicle->id,
            'amount' => 100,
            'spent_on' => $today,
            'from_petty_cash' => true,
            'employee_id' => $this->haitham->id,
        ])->assertCreated();

        // Setup Karim custody separately
        $this->postJson('/api/petty-cash', [
            'employee_id' => $this->otherEmployee->id,
            'balance' => 5000,
            'moved_on' => $d1,
        ])->assertCreated();
        $this->postJson('/api/expenses', [
            'title' => 'كارتة طريق',
            'scope' => 'general',
            'amount' => 50,
            'spent_on' => $today,
            'from_petty_cash' => true,
            'employee_id' => $this->otherEmployee->id,
        ])->assertCreated();

        // 1) Overview shows both employees individually (NOT mixed together)
        $overview = $this->getJson('/api/reports/employee-expenses')->assertOk();
        $employees = collect($overview->json('data.employees'));
        $haithamRow = $employees->firstWhere('employee_id', $this->haitham->id);
        $karimRow = $employees->firstWhere('employee_id', $this->otherEmployee->id);

        $this->assertNotNull($haithamRow);
        $this->assertSame(1900, $haithamRow['total_topup']);
        $this->assertSame(310, $haithamRow['total_spent']);
        $this->assertSame(1590, $haithamRow['remaining_balance']);

        $this->assertNotNull($karimRow);
        $this->assertSame(5000, $karimRow['total_topup']);
        $this->assertSame(50, $karimRow['total_spent']);
        $this->assertSame(4950, $karimRow['remaining_balance']);

        // 2) Single employee (Haitham) + date filter [d2 .. today]
        // Before d2: 1900 - 200 = 1700 opening_balance
        // In [d2..today]: spends = 10 + 100 = 110 -> remaining = 1700 - 110 = 1590
        $detail = $this->getJson("/api/reports/employee-expenses?employee_id={$this->haitham->id}&from={$d2}&to={$today}")
            ->assertOk();

        $detail->assertJsonPath('data.selected.employee.id', $this->haitham->id)
            ->assertJsonPath('data.selected.summary.opening_balance', 1700)
            ->assertJsonPath('data.selected.summary.total_topup', 0)
            ->assertJsonPath('data.selected.summary.total_spent', 110)
            ->assertJsonPath('data.selected.summary.remaining_balance', 1590)
            ->assertJsonPath('data.selected.summary.current_balance', 1590);

        $records = collect($detail->json('data.selected.records'));
        $this->assertCount(2, $records);
        $tenEgp = $records->firstWhere('amount', 10);
        $this->assertNotNull($tenEgp);
        $this->assertSame('محمد المدير', $tenEgp['performed_by_name']);
        $this->assertStringContainsString('مصروف #', (string) $tenEgp['source_label']);

        // 3) Expenses index also supports employee_id + date filter + custody summary cards
        $expList = $this->getJson("/api/expenses?employee_id={$this->haitham->id}&from={$d2}&to={$today}")
            ->assertOk();
        // كروت الملخص من رصيد العهدة الكامل (زي صفحة العهدة)، والفلتر الزمني يخص القائمة فقط
        $expList->assertJsonPath('summary.count', 2)
            ->assertJsonPath('summary.total_topup', 1900)
            ->assertJsonPath('summary.total_spent', 310)
            ->assertJsonPath('summary.balance', 1590);
    }

    public function test_expenses_index_summary_matches_custody_cards(): void
    {
        Sanctum::actingAs($this->admin);
        $this->postJson('/api/petty-cash', [
            'employee_id' => $this->haitham->id,
            'balance' => 1000,
        ])->assertCreated();
        $this->postJson('/api/petty-cash', [
            'employee_id' => $this->otherEmployee->id,
            'balance' => 500,
        ])->assertCreated();

        $this->postJson('/api/expenses', [
            'title' => 'بنزين',
            'scope' => 'general',
            'amount' => 200,
            'spent_on' => now()->toDateString(),
            'from_petty_cash' => true,
            'employee_id' => $this->haitham->id,
        ])->assertCreated();

        $all = $this->getJson('/api/expenses')->assertOk();
        $all->assertJsonPath('summary.total_topup', 1500)
            ->assertJsonPath('summary.total_spent', 200)
            ->assertJsonPath('summary.balance', 1300)
            ->assertJsonPath('summary.is_aggregated', true)
            ->assertJsonPath('summary.list_spent', 200)
            ->assertJsonPath('summary.count', 1);

        $one = $this->getJson("/api/expenses?employee_id={$this->haitham->id}")->assertOk();
        $one->assertJsonPath('summary.total_topup', 1000)
            ->assertJsonPath('summary.total_spent', 200)
            ->assertJsonPath('summary.balance', 800)
            ->assertJsonPath('summary.is_aggregated', false)
            ->assertJsonPath('summary.employee_name', $this->haitham->name)
            ->assertJsonPath('summary.list_spent', 200);
    }

    public function test_7_petty_cash_has_no_ceiling_even_with_legacy_limit_amount(): void
    {
        $legacyAccount = PettyCashAccount::query()->create([
            'employee_id' => $this->haitham->id,
            'limit_amount' => 4000,
            'balance' => 1900,
            'is_active' => true,
        ]);

        // Admin topup exceeding legacy limit_amount succeeds cleanly (1900 + 13000 = 14900)
        Sanctum::actingAs($this->admin);
        $this->postJson("/api/petty-cash/{$legacyAccount->id}/move", [
            'type' => 'topup',
            'amount' => 13000,
            'notes' => 'تغذية بلا حد',
        ])->assertOk()
            ->assertJsonPath('data.account.balance', 14900);

        // Employee self-topup also succeeds without any limit ceiling (14900 + 10000 = 24900)
        $haithamUser = $this->makeUser('هيثم', $this->haitham->id, [], ['petty_cash.self_topup']);
        Sanctum::actingAs($haithamUser);
        $this->postJson('/api/petty-cash/self-topup', [
            'amount' => 10000,
            'notes' => 'عهدة إضافية بلا حد',
        ])->assertCreated()
            ->assertJsonPath('data.account.balance', 24900);
    }
}
