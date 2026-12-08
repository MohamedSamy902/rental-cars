<?php

namespace App\Console\Commands;

use App\Services\Contracts\ContractAutoLateCloseCorrectionService;
use Illuminate\Console\Command;

/**
 * تصحيح جماعي لعقود مكتملة عليها رسوم/أيام تأخير تلقائية بالسياسة القديمة.
 *
 *   php artisan contracts:correct-auto-late-closes --dry-run
 *   php artisan contracts:correct-auto-late-closes --apply --surplus=credit
 */
class CorrectAutoLateClosesCommand extends Command
{
    protected $signature = 'contracts:correct-auto-late-closes
        {--dry-run : عرض المرشحين بلا كتابة}
        {--apply : تنفيذ التصحيح}
        {--force : تنفيذ بلا سؤال تأكيد (مع --apply)}
        {--surplus=credit : credit|refund لفائض المدفوع بعد التصحيح}
        {--contract= : رقم عقد واحد (مثل CNT-00100) أو id}';

    protected $description = 'تصحيح رسوم/أيام التأخير التلقائية على العقود المكتملة (ك٫١ — قيود تعويضية)';

    public function handle(ContractAutoLateCloseCorrectionService $service): int
    {
        $apply = (bool) $this->option('apply');
        $dryRun = (bool) $this->option('dry-run') || ! $apply;
        $surplus = (string) $this->option('surplus');
        if (! in_array($surplus, ['credit', 'refund'], true)) {
            $this->error('--surplus يجب أن يكون credit أو refund');

            return self::FAILURE;
        }

        $filter = trim((string) $this->option('contract'));
        $candidates = $service->candidates();
        if ($filter !== '') {
            $candidates = $candidates->filter(function ($c) use ($filter) {
                return (string) $c->number === $filter || (string) $c->id === $filter;
            })->values();
        }

        if ($candidates->isEmpty()) {
            $this->info('لا توجد عقود مطابقة لنمط التأخير التلقائي.');

            return self::SUCCESS;
        }

        $rows = [];
        $totalDelta = 0;
        foreach ($candidates as $contract) {
            $preview = $service->preview($contract);
            if (! $preview) {
                continue;
            }
            $totalDelta += (int) $preview['delta_final'];
            $rows[] = [
                $preview['number'],
                $preview['old_final_total'],
                $preview['new_final_total'],
                $preview['removed_auto_late_fee'],
                $preview['days_deflated'] ? 'نعم' : 'لا',
                $preview['delta_final'],
            ];
        }

        $this->table(
            ['العقد', 'إجمالي قديم', 'إجمالي جديد', 'رسوم تأخير أُزيلت', 'أيام خُفّضت', 'فرق'],
            $rows,
        );
        $this->info('عدد العقود: '.count($rows).' · إجمالي التخفيض: '.$totalDelta);

        if ($dryRun) {
            $this->warn('وضع معاينة فقط — أعد التشغيل بـ --apply للتنفيذ.');

            return self::SUCCESS;
        }

        if (! $this->option('force') && ! $this->confirm('تنفيذ التصحيح على '.count($rows).' عقداً؟', false)) {
            $this->warn('أُلغي.');

            return self::SUCCESS;
        }

        $ok = 0;
        foreach ($candidates as $contract) {
            try {
                $service->apply($contract, $surplus, null);
                $ok++;
                $this->line('✓ '.$contract->number);
            } catch (\Throwable $e) {
                $this->error('✗ '.$contract->number.': '.$e->getMessage());
            }
        }
        $this->info("تم تصحيح {$ok} / ".count($rows).' عقداً (فائض المدفوع → '.$surplus.').');

        return self::SUCCESS;
    }
}
