<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\PayrollRun;
use App\Models\Role;
use App\Models\TenantSetting;
use App\Models\User;
use App\Services\Accounting\AccountingService;
use App\Support\PermissionCatalog;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PayrollOpenMonthTest extends TestCase
{
    use RefreshDatabase;

    private Employee $employee;

    protected function setUp(): void
    {
        parent::setUp();
        $frozen = CarbonImmutable::parse('2026-12-16 12:00:00', 'Africa/Cairo');
        Carbon::setTestNow($frozen);
        CarbonImmutable::setTestNow($frozen);
        PermissionCatalog::ensureSeeded();
        app(AccountingService::class)->ensureChartOfAccounts();
        TenantSetting::query()->create(['center_name' => 'اختبار', 'feature_flags' => [], 'operational' => []]);
        $admin = Role::query()->where('name', 'super_admin')->firstOrFail();
        Sanctum::actingAs(User::factory()->create(['role_id' => $admin->id, 'is_active' => true]));

        $this->employee = Employee::query()->create([
            'name' => 'محمد عصام',
            'base_salary' => 8000,
            'status' => 'active',
        ]);
    }

    public function test_current_month_payroll_can_be_drafted_but_not_approved(): void
    {
        $runId = $this->postJson('/api/payroll/draft', ['year' => 2026, 'month' => 12])
            ->assertCreated()
            ->json('data.id');

        $this->postJson("/api/payroll/{$runId}/approve")->assertStatus(422);
        $this->assertSame('draft', PayrollRun::query()->find($runId)?->status);
    }

    public function test_advance_in_open_month_is_accepted_even_if_that_month_was_approved_early(): void
    {
        $run = PayrollRun::query()->create([
            'year' => 2026,
            'month' => 12,
            'status' => 'approved',
            'total_amount' => 8000,
            'approved_at' => now(),
        ]);
        $run->lines()->create([
            'employee_id' => $this->employee->id,
            'base_salary' => 8000,
            'allowances' => 0,
            'deductions' => 0,
            'net_amount' => 8000,
        ]);

        $this->postJson('/api/salary-advances', [
            'employee_id' => $this->employee->id,
            'amount' => 500,
            'advanced_on' => '2026-12-13',
            'method' => 'cash',
        ])->assertCreated();

        $this->assertSame(7500, (int) $run->fresh()->lines()->first()->net_amount);

        $this->artisan('payroll:reopen-premature-approvals', ['--apply' => true, '--force' => true])
            ->assertSuccessful();

        $this->assertSame('draft', $run->fresh()->status);
    }


    public function test_advance_in_open_month_is_accepted_even_if_lines_show_paid_amount(): void
    {
        $run = PayrollRun::query()->create([
            'year' => 2026,
            'month' => 12,
            'status' => 'approved',
            'total_amount' => 8000,
            'approved_at' => now(),
        ]);
        $run->lines()->create([
            'employee_id' => $this->employee->id,
            'base_salary' => 8000,
            'allowances' => 0,
            'deductions' => 0,
            'net_amount' => 8000,
            'paid_amount' => 2000,
        ]);

        $this->postJson('/api/salary-advances', [
            'employee_id' => $this->employee->id,
            'amount' => 500,
            'advanced_on' => '2026-12-17',
            'method' => 'cash',
        ])->assertCreated();

        $this->assertSame(7500, (int) $run->fresh()->lines()->first()->net_amount);
    }

    public function test_advance_is_blocked_after_an_ended_month_is_approved(): void
    {
        $run = $this->postJson('/api/payroll/draft', ['year' => 2026, 'month' => 11])
            ->assertCreated()
            ->json('data');
        $this->postJson("/api/payroll/{$run['id']}/approve")->assertOk();

        $this->postJson('/api/salary-advances', [
            'employee_id' => $this->employee->id,
            'amount' => 500,
            'advanced_on' => '2026-11-20',
        ])->assertStatus(422)
            ->assertJsonPath('message', 'كشف رواتب هذا الشهر معتمد — سجّل السلفة على الشهر التالي.');
    }
}
