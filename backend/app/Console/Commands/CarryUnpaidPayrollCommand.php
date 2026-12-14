<?php

namespace App\Console\Commands;

use App\Services\Operations\PayrollService;
use Illuminate\Console\Command;

/**
 * ترحيل رواتب معتمدة لم تُصرف ولم تُرحَّل (قبل إصلاح الاعتماد). الافتراضي معاينة فقط (ك٫١).
 */
class CarryUnpaidPayrollCommand extends Command
{
    protected $signature = 'payroll:carry-unpaid
        {--apply : تنفيذ فعلي (الافتراضي معاينة فقط)}
        {--force : تأكيد التنفيذ مع --apply}';

    protected $description = 'ترحيل رواتب معتمدة غير مصروفة لكشف الشهر التالي (معاينة افتراضياً · بلا مساس بكشف معتمد)';

    public function handle(PayrollService $payroll): int
    {
        $apply = (bool) $this->option('apply');
        if ($apply && ! $this->option('force')) {
            $this->error('أضف --force مع --apply بعد مراجعة المعاينة.');

            return self::FAILURE;
        }

        $result = $payroll->carryUnpaidApprovedLines($apply);

        $this->info(($apply ? 'نُفِّذ ترحيل' : 'معاينة ترحيل').': '.count($result['carried']).' بند · '.array_sum(array_column($result['carried'], 'amount')).' ج.م');
        foreach ($result['carried'] as $row) {
            $this->line("  بند {$row['line_id']}: {$row['amount']}");
        }
        if ($result['lost'] !== []) {
            $this->warn('بنود ضاعت لوجود كشف لاحق معتمد (تحتاج قراراً يدوياً — لم تُعدَّل): '.count($result['lost']).' · '.array_sum(array_column($result['lost'], 'amount')).' ج.م');
            foreach ($result['lost'] as $row) {
                $this->line("  بند {$row['line_id']}: {$row['amount']}");
            }
        }

        return self::SUCCESS;
    }
}
