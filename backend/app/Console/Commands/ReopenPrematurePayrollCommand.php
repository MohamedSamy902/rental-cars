<?php

namespace App\Console\Commands;

use App\Services\Operations\PayrollService;
use Illuminate\Console\Command;

/**
 * إرجاع كشف شهر لم ينتهِ اعتُمد مبكراً وبلا صرف إلى مسودة (ك٫١ — بلا مساس بالصرف).
 *
 *   php artisan payroll:reopen-premature-approvals
 *   php artisan payroll:reopen-premature-approvals --apply --force
 */
class ReopenPrematurePayrollCommand extends Command
{
    protected $signature = 'payroll:reopen-premature-approvals
        {--apply : تنفيذ الإرجاع}
        {--force : بلا سؤال تأكيد}';

    protected $description = 'إرجاع اعتماد رواتب شهر لم ينتهِ وبلا صرف إلى مسودة';

    public function handle(PayrollService $payroll): int
    {
        $apply = (bool) $this->option('apply');
        $rows = $payroll->reopenPrematureApprovals($apply);
        if ($rows === []) {
            $this->info('لا كشوف معتمدة لشهر لم ينتهِ.');

            return self::SUCCESS;
        }

        foreach ($rows as $row) {
            $this->line(sprintf(
                '%04d-%02d #%d — %s',
                $row['year'],
                $row['month'],
                $row['id'],
                $row['reason'],
            ));
        }

        return self::SUCCESS;
    }
}
