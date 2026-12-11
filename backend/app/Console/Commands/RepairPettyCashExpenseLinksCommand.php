<?php

namespace App\Console\Commands;

use App\Models\Expense;
use App\Models\PettyCashAccount;
use App\Models\PettyCashMovement;
use App\Services\Operations\PettyCashService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * توضيح بيانات المصروفات/العهدة الموجودة:
 * - مصروف معلَّم «من العهدة» بلا حركة خصم = يتيم.
 * - الوضع الافتراضي: إلغاء علم العهدة (بلا تغيير رصيد — ك٫١).
 * - مع --debit-orphans: إنشاء حركة خصم ناقصة وإعادة حساب الرصيد.
 *
 *   php artisan petty-cash:repair-expense-links --dry-run
 *   php artisan petty-cash:repair-expense-links --apply --force
 *   php artisan petty-cash:repair-expense-links --apply --debit-orphans --force
 */
class RepairPettyCashExpenseLinksCommand extends Command
{
    protected $signature = 'petty-cash:repair-expense-links
        {--dry-run : معاينة بلا كتابة}
        {--apply : تنفيذ الإصلاح}
        {--force : بلا سؤال تأكيد}
        {--debit-orphans : إنشاء حركات خصم للمصروفات اليتيمة (يغيّر الأرصدة)}';

    protected $description = 'توضيح روابط مصروف↔عهدة: إلغاء علم «من العهدة» عن اليتيم أو خصمه فعلياً';

    public function handle(PettyCashService $pettyCash): int
    {
        $apply = (bool) $this->option('apply');
        $dryRun = (bool) $this->option('dry-run') || ! $apply;
        $debitOrphans = (bool) $this->option('debit-orphans');

        $orphans = Expense::query()
            ->with('employee:id,name')
            ->where('from_petty_cash', true)
            ->whereNotNull('employee_id')
            ->whereDoesntHave('pettyCashMovements')
            ->orderBy('id')
            ->get();

        if ($orphans->isEmpty()) {
            $this->info('لا مصروفات يتيمة معلَّمة من العهدة بلا حركة خصم.');

            return self::SUCCESS;
        }

        $rows = [];
        foreach ($orphans as $expense) {
            $account = PettyCashAccount::query()->where('employee_id', $expense->employee_id)->first();
            $rows[] = [
                $expense->id,
                $expense->employee?->name ?? ('#'.$expense->employee_id),
                $expense->title,
                (int) $expense->amount,
                $expense->spent_on?->toDateString() ?? '—',
                $account ? (int) $account->balance : '—',
                $debitOrphans ? 'خصم حركة ناقصة' : 'إلغاء علم العهدة',
            ];
        }

        $this->table(
            ['مصروف', 'الموظف', 'البند', 'المبلغ', 'التاريخ', 'رصيد العهدة', 'الإجراء'],
            $rows,
        );
        $this->info('العدد: '.$orphans->count().' · الوضع: '.($debitOrphans ? 'debit-orphans' : 'unmark (ك٫١ بلا تغيير رصيد)'));

        if ($dryRun) {
            $this->warn('معاينة فقط — أعد بـ --apply للتنفيذ.');

            return self::SUCCESS;
        }

        if (! $this->option('force') && ! $this->confirm('تنفيذ الإصلاح على '.$orphans->count().' مصروفاً؟', false)) {
            $this->warn('أُلغي.');

            return self::SUCCESS;
        }

        $done = 0;
        DB::transaction(function () use ($orphans, $debitOrphans, $pettyCash, &$done) {
            foreach ($orphans as $expense) {
                if ($debitOrphans) {
                    $account = PettyCashAccount::query()
                        ->where('employee_id', $expense->employee_id)
                        ->lockForUpdate()
                        ->first();
                    if (! $account) {
                        $account = PettyCashAccount::query()->create([
                            'employee_id' => (int) $expense->employee_id,
                            'limit_amount' => 0,
                            'opening_balance' => 0,
                            'balance' => 0,
                            'is_active' => true,
                        ]);
                    }

                    $opening = (int) ($account->opening_balance ?? 0);
                    $before = $pettyCash->calculateBalanceFromDb((int) $account->id, $opening);
                    $amount = (int) $expense->amount;
                    PettyCashMovement::query()->create([
                        'petty_cash_account_id' => $account->id,
                        'type' => 'spend',
                        'source_type' => 'expense',
                        'expense_id' => $expense->id,
                        'amount' => $amount,
                        'balance_before' => $before,
                        'balance_after' => $before - $amount,
                        'moved_on' => $expense->spent_on?->toDateString() ?? now()->toDateString(),
                        'performed_by' => $expense->recorded_by,
                        'notes' => 'إصلاح رابط: خصم مصروف يتيم #'.$expense->id,
                    ]);
                    $after = $pettyCash->calculateBalanceFromDb((int) $account->id, $opening);
                    $account->update(['balance' => $after, 'is_active' => true]);
                } else {
                    $expense->update([
                        'from_petty_cash' => false,
                        'payment_method' => $expense->payment_method === 'petty_cash' ? 'cash' : $expense->payment_method,
                        'notes' => trim(($expense->notes ? $expense->notes.' · ' : '').'أُزيل علم العهدة — لم تُسجَّل حركة خصم (إصلاح توضيح)'),
                    ]);
                }
                $done++;
            }
        });

        $this->info('تم إصلاح '.$done.' مصروفاً.');

        return self::SUCCESS;
    }
}
