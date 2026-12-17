<?php

namespace App\Console\Commands;

use App\Models\PettyCashAccount;
use App\Models\PettyCashMovement;
use App\Services\Operations\ExpenseService;
use App\Services\Operations\PettyExpenseMirrorDeduper;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * أي صرف عهدة بلا صف مصروف → إنشاء مرآة في /expenses وربط expense_id.
 * بلا خصم إضافي وبلا قيود جديدة (ك٫١ — ظهور فقط).
 *
 *   php artisan expenses:backfill-from-petty-spends --dry-run
 *   php artisan expenses:backfill-from-petty-spends --apply --force
 */
class BackfillExpensesFromPettySpendsCommand extends Command
{
    protected $signature = 'expenses:backfill-from-petty-spends
        {--dry-run : معاينة بلا كتابة}
        {--apply : تنفيذ المرآة}
        {--force : بلا سؤال تأكيد}';

    protected $description = 'مرآة حركات صرف العهدة اليتيمة كصفوف مصروفات ظاهرة في /expenses';

    public function handle(ExpenseService $expenses, PettyExpenseMirrorDeduper $deduper): int
    {
        $apply = (bool) $this->option('apply');
        $dryRun = (bool) $this->option('dry-run') || ! $apply;

        $orphans = PettyCashMovement::query()
            ->with('account:id,employee_id')
            ->where('type', 'spend')
            ->whereNull('expense_id')
            ->where('amount', '>', 0)
            ->orderBy('id')
            ->get();

        if ($orphans->isEmpty()) {
            $this->info('لا صرف عهدة بلا مصروف مرتبط.');

            return self::SUCCESS;
        }

        $rows = [];
        foreach ($orphans as $m) {
            $rows[] = [
                $m->id,
                $m->account?->employee_id ?? '—',
                $m->source_type ?: '(فارغ)',
                (int) $m->amount,
                $m->moved_on?->toDateString() ?? '—',
                mb_substr((string) ($m->notes ?? ''), 0, 40),
            ];
        }
        $this->table(
            ['movement_id', 'employee_id', 'source', 'amount', 'moved_on', 'notes'],
            $rows
        );
        $this->info('عدد الحركات: '.$orphans->count().' · مجموع: '.$orphans->sum('amount'));

        if ($dryRun) {
            $this->warn('وضع معاينة — لا كتابة. شغّل --apply --force للتنفيذ.');

            return self::SUCCESS;
        }

        if (! $this->option('force') && ! $this->confirm('إنشاء مصروفات مرآة وربطها؟', false)) {
            $this->warn('أُلغي.');

            return self::FAILURE;
        }

        $created = 0;
        DB::transaction(function () use ($orphans, $expenses, $deduper, &$created) {
            foreach ($orphans as $m) {
                $employeeId = (int) ($m->account?->employee_id
                    ?? PettyCashAccount::query()->whereKey($m->petty_cash_account_id)->value('employee_id'));
                if ($employeeId < 1) {
                    $this->warn('تخطّي حركة #'.$m->id.' — بلا موظف.');

                    continue;
                }

                $source = (string) ($m->source_type ?: '');
                $existingTitle = trim((string) ($m->notes ?? ''));
                if (str_starts_with($existingTitle, 'مصروف: ')) {
                    $existingTitle = trim(mb_substr($existingTitle, mb_strlen('مصروف: ')));
                }
                $spentOn = $m->moved_on?->toDateString() ?? now()->toDateString();
                $original = $existingTitle !== ''
                    ? $deduper->findUnlinkedOriginal($employeeId, (int) $m->amount, $spentOn, $existingTitle)
                    : null;
                if ($original) {
                    $m->expense_id = $original->id;
                    $m->save();

                    continue;
                }

                $category = match ($source) {
                    'work_order' => 'صيانة',
                    'inventory_batch' => 'مخزون',
                    default => 'تشغيل',
                };
                $title = trim((string) ($m->notes ?? ''));
                if ($title === '') {
                    $title = match ($source) {
                        'work_order' => 'صرف صيانة من العهدة #'.$m->id,
                        'inventory_batch' => 'شراء مخزون من العهدة #'.$m->id,
                        default => 'صرف من العهدة #'.$m->id,
                    };
                }

                $expense = $expenses->mirrorPettySpend([
                    'title' => $title,
                    'amount' => (int) $m->amount,
                    'spent_on' => $m->moved_on?->toDateString() ?? now()->toDateString(),
                    'employee_id' => $employeeId,
                    'category' => $category,
                    'vehicle_id' => null,
                    'work_order_id' => $m->work_order_id,
                    'notes' => 'مرآة تلقائية من حركة عهدة #'.$m->id,
                    'recorded_by' => $m->performed_by,
                ], $m->performed_by);

                $m->expense_id = $expense->id;
                if ($source === '') {
                    $m->source_type = 'expense';
                }
                $m->save();
                $created++;
            }
        });

        $this->info("تم إنشاء {$created} مصروف مرآة.");

        return self::SUCCESS;
    }
}
