<?php

namespace App\Services\Operations;

use App\Models\Account;
use App\Models\AuditLog;
use App\Models\Expense;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Models\PettyCashAccount;
use App\Models\PettyCashMovement;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\WorkOrder;
use App\Services\Accounting\AccountingService;
use App\Services\Accounting\PaymentMethodNormalizer;
use App\Support\CivilDate;
use App\Support\PettyCashSpendGuard;
use DomainException;
use Illuminate\Support\Facades\DB;

class ExpenseService
{
    public function __construct(
        private readonly AccountingService $accounting,
        private readonly PaymentMethodNormalizer $methods,
        private readonly PettyCashService $pettyCash,
        private readonly PettyCashPeriodService $periods,
    ) {}

    /**
     * صف مصروف مرآة لصرف عهدة موجود مسبقاً (صيانة/مخزون/حركة قديمة)
     * بلا خصم عهدة وبلا قيد يومية جديد — الخصم والترحيل حصلا بالفعل.
     *
     * @param  array{
     *   title: string,
     *   amount: int,
     *   spent_on: string,
     *   employee_id: int,
     *   category?: string,
     *   vehicle_id?: int|null,
     *   work_order_id?: int|null,
     *   notes?: string|null,
     *   recorded_by?: int|null
     * }  $data
     */
    public function mirrorPettySpend(array $data, ?int $userId = null): Expense
    {
        $amount = (int) ($data['amount'] ?? 0);
        if ($amount < 1) {
            throw new DomainException('مبلغ المصروف يجب أن يكون أكبر من صفر.');
        }
        $employeeId = (int) ($data['employee_id'] ?? 0);
        if ($employeeId < 1) {
            throw new DomainException('موظف العهدة مطلوب لمرآة المصروف.');
        }
        $spentOn = CivilDate::toDateString($data['spent_on'] ?? null);
        $recorderId = $data['recorded_by'] ?? $userId;
        if (! $recorderId) {
            $actor = $this->pettyCash->assertKnownActor($userId);
            $recorderId = $actor->id;
        }

        return Expense::query()->create([
            'title' => (string) ($data['title'] ?? 'صرف من العهدة'),
            'category' => (string) ($data['category'] ?? 'تشغيل'),
            'amount' => $amount,
            'spent_on' => $spentOn,
            'payment_method' => 'petty_cash',
            'vehicle_id' => isset($data['vehicle_id']) && $data['vehicle_id'] ? (int) $data['vehicle_id'] : null,
            'work_order_id' => isset($data['work_order_id']) && $data['work_order_id'] ? (int) $data['work_order_id'] : null,
            'employee_id' => $employeeId,
            'from_petty_cash' => true,
            'recorded_by' => (int) $recorderId,
            'notes' => $data['notes'] ?? null,
        ]);
    }

    public function create(array $data, ?int $userId = null, bool $canOverrideLockedPeriod = false): Expense
    {
        $actor = $this->pettyCash->assertKnownActor($userId);
        $spentOn = CivilDate::toDateString($data['spent_on'] ?? null);
        $this->assertSpentOnNotFuture($spentOn);
        [$year, $month] = CivilDate::yearAndMonth($spentOn);
        $this->accounting->assertMonthOpen($year, $month);
        $this->accounting->ensureChartOfAccounts();

        $normalized = $this->normalizeScopeAndLinks($data);
        $this->assertCategoryLinks($normalized);

        [$fromPetty, $employeeId] = $this->resolvePettyCashPolicy($normalized, $actor);
        if (! $fromPetty) {
            $this->assertDirectPaymentMethod($normalized['payment_method'] ?? null);
        }
        if ($fromPetty && $employeeId) {
            $this->assertNewExpenseNotInLockedPeriod((int) $employeeId, $spentOn, $canOverrideLockedPeriod);
        }

        return DB::transaction(function () use ($normalized, $actor, $spentOn, $fromPetty, $employeeId) {
            $amount = (int) $normalized['amount'];
            if ($amount < 1) {
                throw new DomainException('مبلغ المصروف يجب أن يكون أكبر من صفر.');
            }

            $expense = Expense::query()->create([
                'title' => $normalized['title'],
                'category' => (string) ($normalized['category'] ?? 'تشغيل'),
                'amount' => $amount,
                'spent_on' => $spentOn,
                'payment_method' => $fromPetty ? 'petty_cash' : ($normalized['payment_method'] ?? 'cash'),
                'vehicle_id' => $normalized['vehicle_id'],
                'work_order_id' => $normalized['work_order_id'],
                'employee_id' => $fromPetty ? $employeeId : ($normalized['employee_id'] ?? null),
                'from_petty_cash' => $fromPetty,
                'recorded_by' => $actor->id,
                'notes' => $normalized['notes'] ?? null,
            ]);

            if ($fromPetty) {
                $this->pettyCash->debit(
                    (int) $employeeId,
                    $amount,
                    (string) $spentOn,
                    'مصروف: '.($expense->title ?? ''),
                    $actor->id,
                    'expense',
                    $expense->id,
                    allowNegativeBalance: true,
                );
                $this->pettyCash->notifyEmployeeCustodySpend(
                    $actor->id,
                    (int) $employeeId,
                    $amount,
                    'صرف من العهدة',
                    'مصروف: '.($expense->title ?? '').($expense->notes ? ' · '.$expense->notes : ''),
                    (string) $spentOn,
                );
            }

            $this->postExpenseAccounting($expense, $actor->id);

            AuditLog::query()->create([
                'user_id' => $actor->id,
                'action' => 'expense_created',
                'record_type' => Expense::class,
                'record_id' => $expense->id,
                'before' => null,
                'after' => [
                    'expense_id' => $expense->id,
                    'title' => $expense->title,
                    'category' => $expense->category,
                    'amount' => $amount,
                    'spent_on' => $spentOn,
                    'scope' => $expense->vehicle_id ? 'vehicle' : 'general',
                    'vehicle_id' => $expense->vehicle_id,
                    'from_petty_cash' => $fromPetty,
                    'employee_id' => $expense->employee_id,
                    'payment_method' => $expense->payment_method,
                    'notes' => $expense->notes,
                ],
            ]);

            return $expense->load([
                'vehicle',
                'employee',
                'workOrder',
                'recorder:id,name,phone,email,role_id,employee_id',
                'recorder.role:id,name,label',
                'recorder.employee:id,name',
            ]);
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(Expense $expense, array $data, ?int $userId = null, bool $canOverrideLockedPeriod = false): Expense
    {
        $actor = $this->pettyCash->assertKnownActor($userId);
        $spentOn = CivilDate::toDateString($data['spent_on'] ?? $expense->spent_on?->toDateString());
        $this->assertSpentOnNotFuture($spentOn);
        $oldSpentOn = CivilDate::toDateString($expense->spent_on?->toDateString() ?? $spentOn);
        foreach ([$oldSpentOn, $spentOn] as $day) {
            [$year, $month] = CivilDate::yearAndMonth($day);
            $this->accounting->assertMonthOpen($year, $month);
        }
        $this->accounting->ensureChartOfAccounts();

        $normalized = $this->normalizeScopeAndLinks($data);
        $this->assertCategoryLinks($normalized);

        [$fromPetty, $employeeId] = $this->resolvePettyCashPolicy($normalized, $actor);
        if ($this->isMirrorExpense($expense)) {
            throw new DomainException('هذا المصروف مرآة لصرف عهدة على أمر صيانة أو شراء مخزون — يُعدَّل من مصدره لا من المصروفات.');
        }
        if (! $fromPetty) {
            $this->assertDirectPaymentMethod($normalized['payment_method'] ?? null);
        }
        $wasLocked = $this->periods->isExpenseInLockedPeriod($expense);
        $this->periods->assertExpenseEditable($expense, $actor, $canOverrideLockedPeriod);
        if ($fromPetty && $employeeId) {
            $this->assertNewExpenseNotInLockedPeriod((int) $employeeId, $spentOn, $canOverrideLockedPeriod);
        }

        return DB::transaction(function () use ($expense, $normalized, $actor, $spentOn, $fromPetty, $employeeId, $wasLocked, $canOverrideLockedPeriod) {
            $locked = Expense::query()->whereKey($expense->id)->lockForUpdate()->firstOrFail();

            $before = [
                'title' => $locked->title,
                'category' => $locked->category,
                'amount' => (int) $locked->amount,
                'spent_on' => $locked->spent_on?->toDateString(),
                'scope' => $locked->vehicle_id ? 'vehicle' : 'general',
                'vehicle_id' => $locked->vehicle_id,
                'from_petty_cash' => (bool) $locked->from_petty_cash,
                'employee_id' => $locked->employee_id,
                'payment_method' => $locked->payment_method,
                'notes' => $locked->notes,
            ];

            $amount = (int) $normalized['amount'];
            if ($amount < 1) {
                throw new DomainException('مبلغ المصروف يجب أن يكون أكبر من صفر.');
            }

            $this->voidExpenseSideEffects($locked, $actor->id);

            $locked->update([
                'title' => $normalized['title'],
                'category' => (string) ($normalized['category'] ?? 'تشغيل'),
                'amount' => $amount,
                'spent_on' => $spentOn,
                'payment_method' => $fromPetty ? 'petty_cash' : ($normalized['payment_method'] ?? 'cash'),
                'vehicle_id' => $normalized['vehicle_id'],
                'work_order_id' => $normalized['work_order_id'],
                'employee_id' => $fromPetty
                    ? $employeeId
                    : (array_key_exists('employee_id', $normalized) ? ($normalized['employee_id'] ?: null) : $locked->employee_id),
                'from_petty_cash' => $fromPetty,
                'notes' => $normalized['notes'] ?? null,
            ]);

            if ($fromPetty) {
                $this->pettyCash->debit(
                    (int) $employeeId,
                    $amount,
                    $spentOn,
                    'مصروف: '.($normalized['title'] ?? $locked->title),
                    $actor->id,
                    'expense',
                    $locked->id,
                    allowNegativeBalance: true,
                );
            }

            if ($before['from_petty_cash'] || $fromPetty) {
                $this->pettyCash->notifyEmployeeCustodySpend(
                    $actor->id,
                    (int) ($fromPetty ? $employeeId : ($before['employee_id'] ?? 0)),
                    $amount,
                    'تعديل صرف عهدة',
                    'المصروف: '.($normalized['title'] ?? $locked->title)
                        .' · قبل: '.number_format((int) $before['amount'], 0, '.', ',').' ج.م'
                        .' · بعد: '.number_format($amount, 0, '.', ',').' ج.م'
                        .' · تاريخ قبل: '.($before['spent_on'] ?? '—')
                        .' · تاريخ بعد: '.$spentOn,
                    $spentOn,
                );
            }

            $fresh = $locked->fresh() ?? $locked;
            $this->postExpenseAccounting($fresh, $actor->id);

            AuditLog::query()->create([
                'user_id' => $actor->id,
                'action' => $wasLocked && $canOverrideLockedPeriod ? 'expense_updated_locked_period' : 'expense_updated',
                'record_type' => Expense::class,
                'record_id' => $fresh->id,
                'before' => $before,
                'after' => [
                    'expense_id' => $fresh->id,
                    'title' => $fresh->title,
                    'category' => $fresh->category,
                    'amount' => (int) $fresh->amount,
                    'spent_on' => $fresh->spent_on?->toDateString(),
                    'scope' => $fresh->vehicle_id ? 'vehicle' : 'general',
                    'vehicle_id' => $fresh->vehicle_id,
                    'from_petty_cash' => (bool) $fresh->from_petty_cash,
                    'employee_id' => $fresh->employee_id,
                    'payment_method' => $fresh->payment_method,
                    'notes' => $fresh->notes,
                    'locked_period_override' => $wasLocked && $canOverrideLockedPeriod,
                ],
            ]);

            return $fresh->load([
                'vehicle',
                'employee',
                'workOrder',
                'recorder:id,name,phone,email,role_id,employee_id',
                'recorder.role:id,name,label',
                'recorder.employee:id,name',
            ]);
        });
    }

    /**
     * الفترة المقفولة = ما قبل لحظة آخر تصفية: أي يوم قبل يوم التصفية مرفوض؛
     * ويوم التصفية نفسه مقبول طالما التسجيل بعد وقت التصفية (ولو بثانية) فيدخل الفترة الجديدة.
     */
    private function assertNewExpenseNotInLockedPeriod(int $employeeId, string $spentOn, bool $canOverride): void
    {
        $account = PettyCashAccount::query()->where('employee_id', $employeeId)->first();
        if (! $account || $canOverride) {
            return;
        }
        $last = $this->periods->lastClearance($account);
        $clearedOn = $last?->moved_on?->toDateString();
        if (! $last || ! $clearedOn) {
            return;
        }

        $clearedAt = $last->created_at;
        $afterClearance = $clearedAt === null || now()->greaterThan($clearedAt);
        $lockedDay = $spentOn < $clearedOn || ($spentOn === $clearedOn && ! $afterClearance);
        if ($lockedDay) {
            $when = $clearedAt ? $clearedAt->timezone(config('app.timezone'))->format('Y-m-d H:i') : $clearedOn;
            throw new DomainException(
                'لا يمكن تسجيل/تعديل مصروف بتاريخ في فترة تصفية مقفولة (آخر تصفية '.$when.'). استخدم تاريخاً بعد التصفية أو صلاحية تعديل الفترة المقفولة.'
            );
        }
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function normalizeScopeAndLinks(array $data): array
    {
        $scope = isset($data['scope']) && is_string($data['scope']) ? trim($data['scope']) : null;
        $vehicleId = isset($data['vehicle_id']) && $data['vehicle_id'] ? (int) $data['vehicle_id'] : null;
        $workOrderId = isset($data['work_order_id']) && $data['work_order_id'] ? (int) $data['work_order_id'] : null;

        if ($scope === 'general') {
            $vehicleId = null;
            $workOrderId = null;
        } elseif ($scope === 'vehicle' && ! $vehicleId) {
            throw new DomainException('اختر العربية عند تسجيل مصروف عربيات.');
        }

        if ($vehicleId) {
            $vehicle = Vehicle::query()->find($vehicleId);
            if ($vehicle && ! $vehicle->is_active) {
                throw new DomainException('العربية غير نشطة ولا يُسجَّل عليها مصروف جديد.');
            }
        }

        $data['vehicle_id'] = $vehicleId;
        $data['work_order_id'] = $workOrderId;

        return $data;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{0: bool, 1: int|null}
     */
    private function resolvePettyCashPolicy(array $data, User $actor): array
    {
        $canChooseSource = PettyCashSpendGuard::isSuperAdmin($actor)
            || $actor->hasPermission('petty_cash.manage')
            || $actor->hasPermission('hr.custody');
        $fromPetty = $canChooseSource ? ! empty($data['from_petty_cash']) : true;

        if (! $fromPetty) {
            return [false, isset($data['employee_id']) && $data['employee_id'] ? (int) $data['employee_id'] : null];
        }

        $requestedEmployeeId = isset($data['employee_id']) && $data['employee_id']
            ? (int) $data['employee_id']
            : null;

        return [true, PettyCashSpendGuard::resolveEmployeeId($actor, $requestedEmployeeId)];
    }

    private function assertSpentOnNotFuture(string $spentOn): void
    {
        $today = now()->timezone(config('app.timezone', 'Africa/Cairo'))->toDateString();
        if ($spentOn > $today) {
            throw new DomainException('لا يمكن تسجيل مصروف بتاريخ مستقبلي.');
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function assertCategoryLinks(array $data): void
    {
        $category = (string) ($data['category'] ?? 'تشغيل');
        $workOrderId = isset($data['work_order_id']) && $data['work_order_id'] ? (int) $data['work_order_id'] : null;
        $vehicleId = isset($data['vehicle_id']) && $data['vehicle_id'] ? (int) $data['vehicle_id'] : null;

        if ($category === 'صيانة') {
            if (! $vehicleId) {
                throw new DomainException('العربية مطلوبة عند تصنيف المصروف كصيانة.');
            }
            if ($workOrderId) {
                $wo = WorkOrder::query()->find($workOrderId);
                if (! $wo || (int) $wo->vehicle_id !== $vehicleId) {
                    throw new DomainException('أمر الشغل غير مرتبط بهذه العربية.');
                }
            }
        }
    }

    /**
     * مصروف مرآة = صرف عهدة مربوط بأمر صيانة أو دفعة مخزون: قيده الأصلي تحت مفتاح آخر، فتعديله يضاعف القيد.
     */
    private function isMirrorExpense(Expense $expense): bool
    {
        return PettyCashMovement::query()
            ->where('expense_id', $expense->id)
            ->whereIn('source_type', ['work_order', 'inventory_batch'])
            ->exists();
    }

    private function assertDirectPaymentMethod(mixed $method): void
    {
        $value = trim((string) ($method ?? ''));
        if ($value === '') {
            return;
        }
        $canonical = app(PaymentMethodNormalizer::class)->canonical($value);
        if (! in_array($canonical, ['cash', 'transfer', 'card', 'wallet'], true)) {
            throw new DomainException('طريقة دفع المصروف المباشر: نقدي أو تحويل أو بطاقة أو محفظة (الصرف من العهدة له مساره).');
        }
    }

    private function voidExpenseSideEffects(Expense $expense, int $userId): void
    {
        $sources = [
            'expense:'.$expense->id,
            'custody_spend:expense:'.$expense->id,
        ];
        $entries = JournalEntry::query()->whereIn('source', $sources)->lockForUpdate()->get();
        foreach ($entries as $entry) {
            $entry->softDeleteReleasingSource();
        }

        $this->pettyCash->reverseExpenseDebit($expense, $userId);
    }

    private function postExpenseAccounting(Expense $expense, ?int $userId): void
    {
        $category = (string) $expense->category;
        $expenseCode = $category === 'صيانة' ? '5300' : '5100';
        $expenseName = $category === 'صيانة' ? 'مصروف صيانة وقطع' : 'مصروفات تشغيل';
        $expenseAcc = Account::query()->firstOrCreate(
            ['code' => $expenseCode],
            ['name' => $expenseName, 'type' => 'expense', 'is_system' => true, 'is_active' => true],
        );
        $spentOn = $expense->spent_on?->toDateString() ?? now()->toDateString();

        if ($expense->from_petty_cash) {
            $this->accounting->postCustodySpend(
                (int) $expense->amount,
                $expenseCode,
                $expense->vehicle_id,
                'مصروف من العهدة: '.$expense->title,
                $userId,
                $spentOn,
                'expense:'.$expense->id,
            );

            return;
        }

        $cashCode = $this->methods->cashAccountCode((string) ($expense->payment_method ?? 'cash'));
        $cash = Account::query()->where('code', $cashCode)->firstOrFail();
        $entry = JournalEntry::query()->create([
            'entry_date' => $spentOn,
            'narration' => 'مصروف: '.$expense->title,
            'source' => 'expense:'.$expense->id,
            'posted_by' => $userId,
        ]);
        JournalLine::query()->create([
            'journal_entry_id' => $entry->id,
            'account_id' => $expenseAcc->id,
            'debit' => $expense->amount,
            'credit' => 0,
            'vehicle_id' => $expense->vehicle_id,
        ]);
        JournalLine::query()->create([
            'journal_entry_id' => $entry->id,
            'account_id' => $cash->id,
            'debit' => 0,
            'credit' => $expense->amount,
        ]);
    }
}
