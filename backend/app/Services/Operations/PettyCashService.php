<?php

namespace App\Services\Operations;

use App\Models\AuditLog;
use App\Models\Employee;
use App\Models\Expense;
use App\Models\PettyCashAccount;
use App\Models\PettyCashMovement;
use App\Models\User;
use App\Services\Accounting\AccountingService;
use App\Services\Notifications\SuperAdminActivityNotifier;
use App\Support\CivilDate;
use App\Support\PettyCashSpendGuard;
use DomainException;
use Illuminate\Support\Facades\DB;

class PettyCashService
{
    public function __construct(
        private readonly AccountingService $accounting,
        private readonly SuperAdminActivityNotifier $superAdminAlerts,
    ) {}

    public function assertKnownActor(?int $userId): User
    {
        if (! $userId || $userId < 1) {
            throw new DomainException('لا يمكن تسجيل عملية مالية بدون مستخدم معروف.');
        }

        $actor = User::query()->find($userId);
        if (! $actor || ! $actor->is_active) {
            throw new DomainException('لا يمكن تسجيل عملية مالية بدون مستخدم معروف ونشط.');
        }

        return $actor;
    }

    /**
     * Compute exact integer balance directly from DB movements + opening balance.
     */
    public function calculateBalanceFromDb(int $accountId, int $openingBalance = 0): int
    {
        $rows = PettyCashMovement::query()
            ->where('petty_cash_account_id', $accountId)
            ->orderBy('moved_on')
            ->orderBy('id')
            ->get(['id', 'type', 'amount']);

        $running = $openingBalance;
        foreach ($rows as $row) {
            $amount = (int) $row->amount;
            $type = (string) $row->type;
            if ($type === 'topup' || $type === 'reversal') {
                $running += $amount;
            } elseif ($type === 'spend' || $type === 'return') {
                $running -= $amount;
            } elseif ($type === 'adjust') {
                $running = $amount;
            } elseif ($type === 'clearance') {
                // تصفية: الرصيد يصبح صفراً وتبدأ فترة عدّ جديدة بعده.
                $running = 0;
            }
        }

        return $running;
    }

    /**
     * Summarize one or more accounts directly from DB movements in a single query.
     *
     * @param  list<PettyCashAccount>  $accounts
     * @return array<int, array{opening_balance:int,total_topup:int,total_spent:int,total_returned:int,movements_net:int,balance:int,last_cleared_on:?string,last_clearance_movement_id:?int}>
     */
    public function summarizeAccountsFromDb(array $accounts): array
    {
        if ($accounts === []) {
            return [];
        }

        $ids = array_map(fn (PettyCashAccount $a) => (int) $a->id, $accounts);
        $grouped = PettyCashMovement::query()
            ->whereIn('petty_cash_account_id', $ids)
            ->orderBy('moved_on')
            ->orderBy('id')
            ->get(['id', 'petty_cash_account_id', 'type', 'amount', 'moved_on'])
            ->groupBy('petty_cash_account_id');

        $out = [];
        foreach ($accounts as $account) {
            $rows = $grouped->get($account->id, collect());
            $opening = (int) ($account->opening_balance ?? 0);
            $running = $opening;
            $totalTopup = 0;
            $totalSpent = 0;
            $totalReturned = 0;
            $lastClearedOn = null;
            $lastClearanceId = null;
            $periodOpening = $opening;

            foreach ($rows as $row) {
                $amount = (int) $row->amount;
                $type = (string) $row->type;
                if ($type === 'topup') {
                    $totalTopup += $amount;
                    $running += $amount;
                } elseif ($type === 'reversal') {
                    $totalSpent -= $amount;
                    $running += $amount;
                } elseif ($type === 'spend') {
                    $totalSpent += $amount;
                    $running -= $amount;
                } elseif ($type === 'return') {
                    $totalReturned += $amount;
                    $running -= $amount;
                } elseif ($type === 'adjust') {
                    $delta = $amount - $running;
                    if ($delta >= 0) {
                        $totalTopup += $delta;
                    } else {
                        $totalReturned += abs($delta);
                    }
                    $running = $amount;
                } elseif ($type === 'clearance') {
                    // فترة جديدة: الملخص الظاهر يُصفَّر ويُعاد العدّ من بعد التصفية.
                    $totalTopup = 0;
                    $totalSpent = 0;
                    $totalReturned = 0;
                    $running = 0;
                    $periodOpening = 0;
                    $lastClearedOn = $row->moved_on?->toDateString() ?? (string) $row->moved_on;
                    $lastClearanceId = (int) $row->id;
                }
            }

            // Live-data safety: if a legacy account has unrecorded opening variance (before opening_balance column),
            // preserve stored balance transparently without mutating DB on read.
            $stored = (int) $account->balance;
            $effectiveOpening = $opening;
            if ($lastClearanceId === null) {
                if ($opening === 0 && $rows->isEmpty() && $stored !== 0) {
                    $effectiveOpening = $stored;
                    $running = $stored;
                    $periodOpening = $stored;
                } elseif ($opening === 0 && $stored !== $running) {
                    $effectiveOpening = $stored - $running;
                    $running = $stored;
                    $periodOpening = $effectiveOpening;
                }
            } else {
                // بعد التصفية: الرصيد المعروض هو ناتج الفترة الحالية فقط (من صفر).
                $effectiveOpening = $periodOpening;
            }

            $out[(int) $account->id] = [
                'opening_balance' => $effectiveOpening,
                'total_topup' => $totalTopup,
                'total_spent' => max(0, $totalSpent),
                'total_returned' => $totalReturned,
                'movements_net' => $running - $effectiveOpening,
                'balance' => $running,
                'last_cleared_on' => $lastClearedOn,
                'last_clearance_movement_id' => $lastClearanceId,
            ];
        }

        return $out;
    }

    public function openOrTopup(
        int $employeeId,
        int $amount,
        ?int $limitAmount,
        ?int $userId,
        ?string $movedOn = null,
        ?string $notes = null,
        string $sourceType = 'manual_topup',
    ): PettyCashAccount {
        $actor = $this->assertKnownActor($userId);
        if ($amount < 0) {
            throw new DomainException('مبلغ التغذية لا يمكن أن يكون سالباً.');
        }

        $day = $this->resolveMovementDate($movedOn);
        $this->accounting->ensureChartOfAccounts();

        return DB::transaction(function () use ($employeeId, $amount, $limitAmount, $actor, $day, $notes, $sourceType) {
            $employee = Employee::query()->findOrFail($employeeId);
            $existing = PettyCashAccount::query()
                ->where('employee_id', $employeeId)
                ->lockForUpdate()
                ->first();

            if ($existing) {
                $opening = $this->resolveOpeningBalanceForWrite($existing);
                $beforeBalance = $this->calculateBalanceFromDb($existing->id, $opening);
                $nextLimit = $limitAmount !== null ? $limitAmount : (int) $existing->limit_amount;

                $movement = null;
                if ($amount > 0) {
                    $movement = PettyCashMovement::query()->create([
                        'petty_cash_account_id' => $existing->id,
                        'type' => 'topup',
                        'source_type' => $sourceType,
                        'amount' => $amount,
                        'balance_before' => $beforeBalance,
                        'balance_after' => $beforeBalance + $amount,
                        'moved_on' => $day,
                        'performed_by' => $actor->id,
                        'notes' => $notes ?: ($sourceType === 'self_topup' ? 'إضافة عهدة ذاتية' : 'تغذية عهدة'),
                    ]);
                }

                $afterBalance = $this->calculateBalanceFromDb($existing->id, $opening);
                $existing->update([
                    'limit_amount' => $nextLimit,
                    'balance' => $afterBalance,
                    'is_active' => true,
                ]);

                if ($movement) {
                    $this->accounting->postCustodyMovement(
                        'petty_topup:'.$movement->id,
                        'in',
                        $amount,
                        $day,
                        $actor->id,
                    );
                    $this->notifyCustodyChange(
                        $actor->id,
                        $existing->id,
                        $sourceType === 'self_topup' ? 'إضافة عهدة من الموظف' : 'تغذية عهدة',
                        $employee->name,
                        $amount,
                        $beforeBalance,
                        $afterBalance,
                        $day,
                        $movement->notes,
                    );

                    $this->writeAudit(
                        $actor->id,
                        $sourceType === 'self_topup' ? 'petty_cash_self_topup' : 'petty_cash_topup',
                        $existing->id,
                        ['balance' => $beforeBalance, 'employee_id' => $employee->id, 'employee_name' => $employee->name],
                        [
                            'balance' => $afterBalance,
                            'amount' => $amount,
                            'type' => 'topup',
                            'source_type' => $sourceType,
                            'movement_id' => $movement->id,
                            'moved_on' => $day,
                            'employee_id' => $employee->id,
                            'employee_name' => $employee->name,
                            'notes' => $movement->notes,
                        ],
                    );
                }

                return $existing->fresh('employee') ?? $existing;
            }

            $created = PettyCashAccount::query()->create([
                'employee_id' => $employeeId,
                'limit_amount' => (int) ($limitAmount ?? 0),
                'opening_balance' => 0,
                'balance' => 0,
                'is_active' => true,
            ]);

            $movement = null;
            if ($amount > 0) {
                $movement = PettyCashMovement::query()->create([
                    'petty_cash_account_id' => $created->id,
                    'type' => 'topup',
                    'source_type' => $sourceType,
                    'amount' => $amount,
                    'balance_before' => 0,
                    'balance_after' => $amount,
                    'moved_on' => $day,
                    'performed_by' => $actor->id,
                    'notes' => $notes ?: ($sourceType === 'self_topup' ? 'إضافة عهدة ذاتية' : 'تغذية عهدة'),
                ]);
            }

            $afterBalance = $this->calculateBalanceFromDb($created->id, 0);
            $created->update(['balance' => $afterBalance]);

            if ($movement) {
                $this->accounting->postCustodyMovement(
                    'petty_topup:'.$movement->id,
                    'in',
                    $amount,
                    $day,
                    $actor->id,
                );
            }

            $this->notifyCustodyChange(
                $actor->id,
                $created->id,
                $sourceType === 'self_topup' ? 'إضافة عهدة من الموظف' : 'فتح عهدة',
                $employee->name,
                $amount,
                0,
                $afterBalance,
                $day,
                $movement?->notes,
            );

            $this->writeAudit(
                $actor->id,
                $sourceType === 'self_topup' ? 'petty_cash_self_topup' : 'petty_cash_opened',
                $created->id,
                ['balance' => 0, 'employee_id' => $employee->id, 'employee_name' => $employee->name],
                [
                    'balance' => $afterBalance,
                    'amount' => $amount,
                    'type' => 'topup',
                    'source_type' => $sourceType,
                    'movement_id' => $movement?->id,
                    'moved_on' => $day,
                    'employee_id' => $employee->id,
                    'employee_name' => $employee->name,
                    'notes' => $movement?->notes,
                ],
            );

            return $created->fresh('employee') ?? $created;
        });
    }

    /**
     * Self-topup by an employee with `petty_cash.self_topup` permission onto their own custody account.
     *
     * @return array{account: PettyCashAccount, movement: PettyCashMovement}
     */
    public function selfTopup(User $actor, int $amount, ?string $movedOn = null, ?string $notes = null): array
    {
        $actor = $this->assertKnownActor($actor->id);
        $employeeId = (int) ($actor->employee_id ?? 0);
        if ($employeeId < 1) {
            throw new DomainException('حسابك غير مرتبط بسجل موظف — لا يمكن إضافة عهدة ذاتية.');
        }
        if ($amount < 1) {
            throw new DomainException('مبلغ العهدة يجب أن يكون أكبر من صفر.');
        }

        $note = trim((string) ($notes ?? ''));
        $finalNotes = $note !== '' ? $note : 'إضافة عهدة ذاتية بواسطة '.$actor->displayName();

        $account = $this->openOrTopup(
            $employeeId,
            $amount,
            null,
            $actor->id,
            $movedOn,
            $finalNotes,
            'self_topup',
        );

        $movement = PettyCashMovement::query()
            ->where('petty_cash_account_id', $account->id)
            ->latest('id')
            ->firstOrFail();

        return ['account' => $account, 'movement' => $movement];
    }

    /**
     * @return array{account: PettyCashAccount, movement: PettyCashMovement}
     */
    public function move(
        PettyCashAccount $account,
        string $type,
        int $amount,
        ?int $userId,
        ?string $movedOn = null,
        ?string $notes = null,
        ?string $sourceType = null,
    ): array {
        $actor = $this->assertKnownActor($userId);

        if ($type === 'spend') {
            throw new DomainException('صرف العهدة يتم عبر تسجيل مصروف أو أمر صيانة من العهدة — وليس من حركة مباشرة.');
        }
        if (! in_array($type, ['topup', 'return', 'adjust'], true)) {
            throw new DomainException('نوع حركة العهدة غير صالح.');
        }
        if ($amount < 1 && $type !== 'adjust') {
            throw new DomainException('مبلغ الحركة يجب أن يكون أكبر من صفر.');
        }
        if ($amount < 0) {
            throw new DomainException('مبلغ الحركة لا يمكن أن يكون سالباً.');
        }

        $day = $this->resolveMovementDate($movedOn);
        $this->accounting->ensureChartOfAccounts();

        return DB::transaction(function () use ($account, $type, $amount, $actor, $day, $notes, $sourceType) {
            $locked = PettyCashAccount::query()
                ->with('employee:id,name')
                ->whereKey($account->id)
                ->lockForUpdate()
                ->firstOrFail();

            $opening = $this->resolveOpeningBalanceForWrite($locked);
            $beforeBalance = $this->calculateBalanceFromDb($locked->id, $opening);

            $expectedAfter = $beforeBalance;
            if ($type === 'topup') {
                $expectedAfter = $beforeBalance + $amount;
            } elseif ($type === 'return') {
                if ($amount > $beforeBalance) {
                    throw new DomainException('رصيد العهدة غير كافٍ.');
                }
                $expectedAfter = $beforeBalance - $amount;
            } else {
                $expectedAfter = $amount;
            }

            $resolvedSource = $sourceType ?? match ($type) {
                'topup' => 'manual_topup',
                'return' => 'return',
                'adjust' => 'adjust',
            };

            $movement = PettyCashMovement::query()->create([
                'petty_cash_account_id' => $locked->id,
                'type' => $type,
                'source_type' => $resolvedSource,
                'amount' => $amount,
                'balance_before' => $beforeBalance,
                'balance_after' => $expectedAfter,
                'moved_on' => $day,
                'performed_by' => $actor->id,
                'notes' => $notes,
            ]);

            $afterBalance = $this->calculateBalanceFromDb($locked->id, $opening);
            $locked->update(['balance' => $afterBalance]);

            if ($type === 'topup') {
                $this->accounting->postCustodyMovement('petty_topup:'.$movement->id, 'in', $amount, $day, $actor->id);
            } elseif ($type === 'return') {
                $this->accounting->postCustodyMovement('petty_return:'.$movement->id, 'out', $amount, $day, $actor->id);
            } elseif ($type === 'adjust') {
                $delta = $afterBalance - $beforeBalance;
                if ($delta > 0) {
                    $this->accounting->postCustodyMovement('petty_adjust_in:'.$movement->id, 'in', $delta, $day, $actor->id);
                } elseif ($delta < 0) {
                    $this->accounting->postCustodyMovement('petty_adjust_out:'.$movement->id, 'out', abs($delta), $day, $actor->id);
                }
            }

            $auditAction = match ($resolvedSource) {
                'self_topup' => 'petty_cash_self_topup',
                default => match ($type) {
                    'topup' => 'petty_cash_topup',
                    'return' => 'petty_cash_return',
                    'adjust' => 'petty_cash_adjust',
                },
            };

            $moveTitle = match ($type) {
                'topup' => 'تغذية عهدة',
                'return' => 'مرتجع عهدة',
                default => 'تعديل رصيد العهدة',
            };
            $this->notifyCustodyChange(
                $actor->id,
                $locked->id,
                $moveTitle,
                (string) ($locked->employee?->name ?? ''),
                $type === 'adjust' ? abs($afterBalance - $beforeBalance) : $amount,
                $beforeBalance,
                $afterBalance,
                $day,
                $notes,
            );

            $this->writeAudit(
                $actor->id,
                $auditAction,
                $locked->id,
                [
                    'balance' => $beforeBalance,
                    'employee_id' => $locked->employee_id,
                    'employee_name' => $locked->employee?->name,
                ],
                [
                    'balance' => $afterBalance,
                    'amount' => $type === 'adjust' ? abs($afterBalance - $beforeBalance) : $amount,
                    'type' => $type,
                    'source_type' => $resolvedSource,
                    'movement_id' => $movement->id,
                    'moved_on' => $day,
                    'employee_id' => $locked->employee_id,
                    'employee_name' => $locked->employee?->name,
                    'notes' => $notes,
                ],
            );

            return [
                'movement' => $movement,
                'account' => $locked->fresh('employee') ?? $locked,
            ];
        });
    }

    /**
     * تصفية العهدة: تغلق فترة العدّ الحالية وتبدأ فترة جديدة من تاريخ التصفية.
     * افتراضياً يبقى المتبقي مع الموظف (بدون استلام للصندوق). يمكن تحديد `balanceAfter`
     * ليصير الرصيد بعد التصفية = المتبقي أو أقل (استلام فرق للصندوق) أو أكثر (تغذية إضافية في نفس الخطوة).
     * السجل السابق لا يُمسح (ك٫١).
     *
     * @return array{
     *   account: PettyCashAccount,
     *   movement: PettyCashMovement,
     *   settled_amount: int,
     *   carried_amount: int,
     *   topup_amount: int,
     *   balance_after: int
     * }
     */
    public function clearAccount(
        PettyCashAccount $account,
        ?int $userId,
        ?string $movedOn = null,
        ?string $notes = null,
        ?int $balanceAfter = null,
    ): array {
        $actor = $this->assertKnownActor($userId);
        $day = $this->resolveMovementDate($movedOn);
        $this->accounting->ensureChartOfAccounts();

        return DB::transaction(function () use ($account, $actor, $day, $notes, $balanceAfter) {
            $locked = PettyCashAccount::query()
                ->with('employee:id,name')
                ->whereKey($account->id)
                ->lockForUpdate()
                ->firstOrFail();

            $opening = $this->resolveOpeningBalanceForWrite($locked);
            $beforeBalance = $this->calculateBalanceFromDb($locked->id, $opening);

            if ($beforeBalance < 0) {
                throw new DomainException(
                    'لا يمكن تصفية العهدة والرصيد سالب ('.$beforeBalance.'). سدّد العجز أو عدّل الرصيد أولاً.'
                );
            }

            // الافتراضي: إبقاء المتبقي معه — مش لازم تصفير ثم تغذية منفصلة.
            $desiredAfter = $balanceAfter === null ? $beforeBalance : $balanceAfter;
            if ($desiredAfter < 0) {
                throw new DomainException('الرصيد بعد التصفية لا يمكن أن يكون سالباً.');
            }

            $returnedAmount = max(0, $beforeBalance - $desiredAfter);
            $carriedAmount = min($beforeBalance, $desiredAfter);
            $extraTopup = max(0, $desiredAfter - $beforeBalance);

            $noteText = trim((string) ($notes ?? ''));
            if ($noteText === '') {
                if ($desiredAfter === 0 && $beforeBalance > 0) {
                    $noteText = 'تصفية عهدة — استلام المتبقي '.$beforeBalance.' وبدء فترة من الصفر';
                } elseif ($extraTopup > 0) {
                    $noteText = 'تصفية عهدة — إبقاء '.$carriedAmount.' معه + تغذية إضافية '.$extraTopup;
                } elseif ($returnedAmount > 0) {
                    $noteText = 'تصفية عهدة — استلام '.$returnedAmount.' وإبقاء '.$carriedAmount.' معه';
                } elseif ($carriedAmount > 0) {
                    $noteText = 'تصفية عهدة — إبقاء المتبقي '.$carriedAmount.' معه وبدء فترة جديدة';
                } else {
                    $noteText = 'تصفية عهدة — بدء فترة جديدة من الصفر';
                }
            }

            $movement = PettyCashMovement::query()->create([
                'petty_cash_account_id' => $locked->id,
                'type' => 'clearance',
                'source_type' => 'clearance',
                'amount' => $beforeBalance,
                'balance_before' => $beforeBalance,
                'balance_after' => 0,
                'moved_on' => $day,
                'performed_by' => $actor->id,
                'notes' => $noteText,
            ]);

            if ($returnedAmount > 0) {
                $this->accounting->postCustodyMovement(
                    'petty_clearance:'.$movement->id,
                    'out',
                    $returnedAmount,
                    $day,
                    $actor->id,
                );
            }

            $carryMovement = null;
            if ($carriedAmount > 0) {
                $carryMovement = PettyCashMovement::query()->create([
                    'petty_cash_account_id' => $locked->id,
                    'type' => 'topup',
                    'source_type' => 'clearance_carry',
                    'amount' => $carriedAmount,
                    'balance_before' => 0,
                    'balance_after' => $carriedAmount,
                    'moved_on' => $day,
                    'performed_by' => $actor->id,
                    'notes' => 'متبقي مع الموظف بعد التصفية',
                ]);
                // بلا قيد صندوق: الفلوس أصلاً معه ولم تُستلم.
            }

            $topupMovement = null;
            if ($extraTopup > 0) {
                $topupBefore = $carriedAmount;
                $topupMovement = PettyCashMovement::query()->create([
                    'petty_cash_account_id' => $locked->id,
                    'type' => 'topup',
                    'source_type' => 'clearance_topup',
                    'amount' => $extraTopup,
                    'balance_before' => $topupBefore,
                    'balance_after' => $topupBefore + $extraTopup,
                    'moved_on' => $day,
                    'performed_by' => $actor->id,
                    'notes' => 'تغذية مع التصفية',
                ]);
                $this->accounting->postCustodyMovement(
                    'petty_clearance_topup:'.$topupMovement->id,
                    'in',
                    $extraTopup,
                    $day,
                    $actor->id,
                );
            }

            $afterBalance = $this->calculateBalanceFromDb($locked->id, $opening);
            if ($afterBalance !== $desiredAfter) {
                throw new DomainException(
                    'فشل ضبط رصيد ما بعد التصفية (محسوب '.$afterBalance.' · مطلوب '.$desiredAfter.').'
                );
            }
            $locked->update(['balance' => $afterBalance]);

            $this->notifyCustodyChange(
                $actor->id,
                $locked->id,
                'تصفية عهدة',
                (string) ($locked->employee?->name ?? ''),
                $returnedAmount,
                $beforeBalance,
                $afterBalance,
                $day,
                $noteText,
            );

            $this->writeAudit(
                $actor->id,
                'petty_cash_clearance',
                $locked->id,
                [
                    'balance' => $beforeBalance,
                    'employee_id' => $locked->employee_id,
                    'employee_name' => $locked->employee?->name,
                ],
                [
                    'balance' => $afterBalance,
                    'amount' => $returnedAmount,
                    'carried_amount' => $carriedAmount,
                    'topup_amount' => $extraTopup,
                    'balance_after' => $afterBalance,
                    'type' => 'clearance',
                    'source_type' => 'clearance',
                    'movement_id' => $movement->id,
                    'carry_movement_id' => $carryMovement?->id,
                    'topup_movement_id' => $topupMovement?->id,
                    'moved_on' => $day,
                    'employee_id' => $locked->employee_id,
                    'employee_name' => $locked->employee?->name,
                    'notes' => $noteText,
                ],
            );

            return [
                'movement' => $movement,
                'account' => $locked->fresh('employee') ?? $locked,
                'settled_amount' => $returnedAmount,
                'carried_amount' => $carriedAmount,
                'topup_amount' => $extraTopup,
                'balance_after' => $afterBalance,
            ];
        });
    }

    /**
     * Debit custody for an expense, work order, or inventory purchase.
     */
    public function debit(
        int $employeeId,
        int $amount,
        string $movedOn,
        string $notes,
        ?int $userId,
        string $sourceType = 'expense',
        ?int $expenseId = null,
        ?int $workOrderId = null,
        ?string $insufficientMessage = null,
        bool $allowNegativeBalance = false,
    ): PettyCashMovement {
        $actor = $this->assertKnownActor($userId);
        if ($amount < 1) {
            throw new DomainException('مبلغ العهدة غير صالح.');
        }

        PettyCashSpendGuard::assertMayCharge($actor, $employeeId);

        return DB::transaction(function () use (
            $employeeId,
            $amount,
            $movedOn,
            $notes,
            $actor,
            $sourceType,
            $expenseId,
            $workOrderId,
            $insufficientMessage,
            $allowNegativeBalance,
        ) {
            // مصروف/صيانة: نفتح العهدة تلقائياً إن لم تكن، ونسمح بالرصيد السالب.
            $mayGoNegative = $allowNegativeBalance
                || in_array($sourceType, ['expense', 'work_order'], true);

            $account = PettyCashAccount::query()
                ->with('employee:id,name')
                ->where('employee_id', $employeeId)
                ->lockForUpdate()
                ->first();

            if (! $account) {
                if (! $mayGoNegative) {
                    throw new DomainException('لا توجد عهدة نشطة لهذا الموظف.');
                }
                $employee = Employee::query()->findOrFail($employeeId);
                $account = PettyCashAccount::query()->create([
                    'employee_id' => $employeeId,
                    'limit_amount' => 0,
                    'opening_balance' => 0,
                    'balance' => 0,
                    'is_active' => true,
                ]);
                $account->setRelation('employee', $employee);
                $this->writeAudit(
                    $actor->id,
                    'petty_cash_auto_opened',
                    $account->id,
                    [],
                    [
                        'balance' => 0,
                        'employee_id' => $employee->id,
                        'employee_name' => $employee->name,
                        'source_type' => $sourceType,
                        'reason' => 'auto_open_on_spend',
                    ],
                );
            } elseif (! $account->is_active) {
                if (! $mayGoNegative) {
                    throw new DomainException('لا توجد عهدة نشطة لهذا الموظف.');
                }
                $account->update(['is_active' => true]);
                $this->writeAudit(
                    $actor->id,
                    'petty_cash_reactivated',
                    $account->id,
                    ['is_active' => false, 'employee_id' => $account->employee_id, 'employee_name' => $account->employee?->name],
                    [
                        'is_active' => true,
                        'employee_id' => $account->employee_id,
                        'employee_name' => $account->employee?->name,
                        'source_type' => $sourceType,
                        'reason' => 'reactivate_on_spend',
                    ],
                );
            }

            $opening = $this->resolveOpeningBalanceForWrite($account);
            $beforeBalance = $this->calculateBalanceFromDb($account->id, $opening);
            if (! $mayGoNegative && $amount > $beforeBalance) {
                throw new DomainException($insufficientMessage ?: 'رصيد العهدة غير كافٍ.');
            }

            $movement = PettyCashMovement::query()->create([
                'petty_cash_account_id' => $account->id,
                'type' => 'spend',
                'source_type' => $sourceType,
                'amount' => $amount,
                'balance_before' => $beforeBalance,
                'balance_after' => $beforeBalance - $amount,
                'moved_on' => $movedOn,
                'expense_id' => $expenseId,
                'work_order_id' => $workOrderId,
                'performed_by' => $actor->id,
                'notes' => $notes,
            ]);

            $afterBalance = $this->calculateBalanceFromDb($account->id, $opening);
            $account->update(['balance' => $afterBalance]);

            $this->writeAudit(
                $actor->id,
                'petty_cash_spend',
                $account->id,
                [
                    'balance' => $beforeBalance,
                    'employee_id' => $account->employee_id,
                    'employee_name' => $account->employee?->name,
                ],
                [
                    'balance' => $afterBalance,
                    'amount' => $amount,
                    'type' => 'spend',
                    'source_type' => $sourceType,
                    'movement_id' => $movement->id,
                    'expense_id' => $expenseId,
                    'work_order_id' => $workOrderId,
                    'moved_on' => $movedOn,
                    'employee_id' => $account->employee_id,
                    'employee_name' => $account->employee?->name,
                    'notes' => $notes,
                ],
            );

            return $movement;
        });
    }

    /**
     * Reverse a previous expense custody debit when the expense is updated — always with a known actor and type=reversal.
     */
    public function reverseExpenseDebit(Expense $expense, ?int $userId): ?PettyCashMovement
    {
        if (! $expense->from_petty_cash || ! $expense->employee_id) {
            return null;
        }

        $actor = $this->assertKnownActor($userId);

        return DB::transaction(function () use ($expense, $actor) {
            $account = PettyCashAccount::query()
                ->with('employee:id,name')
                ->where('employee_id', $expense->employee_id)
                ->lockForUpdate()
                ->first();

            if (! $account) {
                return null;
            }

            $opening = $this->resolveOpeningBalanceForWrite($account);
            $beforeBalance = $this->calculateBalanceFromDb($account->id, $opening);
            $amount = (int) $expense->amount;
            $movedOn = $expense->spent_on?->toDateString() ?? $this->todayDate();
            $notes = 'عكس تعديل مصروف #'.$expense->id;

            $movement = PettyCashMovement::query()->create([
                'petty_cash_account_id' => $account->id,
                'type' => 'reversal',
                'source_type' => 'expense_reversal',
                'amount' => $amount,
                'balance_before' => $beforeBalance,
                'balance_after' => $beforeBalance + $amount,
                'moved_on' => $movedOn,
                'expense_id' => $expense->id,
                'performed_by' => $actor->id,
                'notes' => $notes,
            ]);

            $afterBalance = $this->calculateBalanceFromDb($account->id, $opening);
            $account->update(['balance' => $afterBalance]);

            $this->writeAudit(
                $actor->id,
                'petty_cash_reversal',
                $account->id,
                [
                    'balance' => $beforeBalance,
                    'employee_id' => $account->employee_id,
                    'employee_name' => $account->employee?->name,
                ],
                [
                    'balance' => $afterBalance,
                    'amount' => $amount,
                    'type' => 'reversal',
                    'source_type' => 'expense_reversal',
                    'movement_id' => $movement->id,
                    'expense_id' => $expense->id,
                    'moved_on' => $movedOn,
                    'employee_id' => $account->employee_id,
                    'employee_name' => $account->employee?->name,
                    'notes' => $notes,
                ],
            );

            return $movement;
        });
    }

    public function notifyEmployeeCustodySpend(
        ?int $actorId,
        int $employeeId,
        int $amount,
        string $title,
        string $detail,
        ?string $movedOn = null,
    ): void {
        if ($this->superAdminAlerts->actorIsSuperAdmin($actorId) || $employeeId < 1) {
            return;
        }

        $account = PettyCashAccount::query()->with('employee:id,name')->where('employee_id', $employeeId)->first();
        $employeeName = (string) ($account?->employee?->name ?? '');
        $balance = $account ? (int) $account->balance : 0;
        $body = implode("\n", array_filter([
            'المنفّذ: '.$this->superAdminAlerts->actorLabel($actorId),
            'صاحب العهدة: '.($employeeName !== '' ? $employeeName : '—'),
            'المبلغ: '.$this->superAdminAlerts->money($amount),
            'رصيد العهدة الآن: '.$this->superAdminAlerts->money($balance),
            $movedOn ? 'التاريخ: '.$movedOn : null,
            $detail !== '' ? 'التفاصيل: '.$detail : null,
        ]));

        $this->superAdminAlerts->notify(
            $actorId,
            $title,
            $body,
            'petty_cash',
            $account?->id,
        );
    }

    private function notifyCustodyChange(
        int $actorId,
        int $accountId,
        string $title,
        string $employeeName,
        int $amount,
        int $beforeBalance,
        int $afterBalance,
        string $day,
        ?string $notes,
    ): void {
        if ($this->superAdminAlerts->actorIsSuperAdmin($actorId)) {
            return;
        }

        $body = implode("\n", array_filter([
            'المنفّذ: '.$this->superAdminAlerts->actorLabel($actorId),
            'صاحب العهدة: '.($employeeName !== '' ? $employeeName : '—'),
            'المبلغ: '.$this->superAdminAlerts->money($amount),
            'الرصيد قبل: '.$this->superAdminAlerts->money($beforeBalance),
            'الرصيد بعد: '.$this->superAdminAlerts->money($afterBalance),
            'التاريخ: '.$day,
            $notes ? 'ملاحظات: '.$notes : null,
        ]));

        $this->superAdminAlerts->notify($actorId, $title, $body, 'petty_cash', $accountId);
    }

    /**
     * Resolve immutable opening balance under row lock without destroying any legacy live-data gap.
     */
    private function resolveOpeningBalanceForWrite(PettyCashAccount $locked): int
    {
        $opening = (int) ($locked->opening_balance ?? 0);
        $hasMovements = PettyCashMovement::query()
            ->where('petty_cash_account_id', $locked->id)
            ->exists();

        if (! $hasMovements) {
            if ($opening === 0 && (int) $locked->balance !== 0) {
                $opening = (int) $locked->balance;
                $locked->update(['opening_balance' => $opening]);
            }

            return $opening;
        }

        if ($opening === 0) {
            $netFromZero = $this->calculateBalanceFromDb($locked->id, 0);
            $stored = (int) $locked->balance;
            if ($stored !== $netFromZero) {
                $opening = $stored - $netFromZero;
                $locked->update(['opening_balance' => $opening]);
            }
        }

        return $opening;
    }

    private function resolveMovementDate(?string $movedOn): string
    {
        $today = $this->todayDate();
        if (! $movedOn) {
            return $today;
        }
        $day = CivilDate::toDateString($movedOn);
        if ($day > $today) {
            throw new DomainException('لا يمكن تسجيل حركة عهدة بتاريخ مستقبلي.');
        }

        return $day;
    }

    private function todayDate(): string
    {
        return now()->timezone(config('app.timezone', 'Africa/Cairo'))->toDateString();
    }

    /**
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     */
    private function writeAudit(int $userId, string $action, int $accountId, array $before, array $after): void
    {
        AuditLog::query()->create([
            'user_id' => $userId,
            'action' => $action,
            'record_type' => PettyCashAccount::class,
            'record_id' => $accountId,
            'before' => $before,
            'after' => $after,
        ]);
    }
}
