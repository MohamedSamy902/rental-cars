<?php

namespace App\Console\Commands;

use App\Models\Employee;
use App\Models\PayrollPayout;
use App\Models\PayrollRun;
use App\Services\Operations\PayrollService;
use Illuminate\Console\Command;

/**
 * معاينة تصحيح مسير رواتب ناقص أو معتمد قبل انتهاء الشهر.
 * الافتراضي قراءة فقط. --apply يعيد المسير غير المصروف إلى مسودة ويعيد بناء البنود، بلا صرف ولا قيد راتب.
 */
class PreviewPayrollMonthRepairCommand extends Command
{
    protected $signature = 'payroll:preview-month-repair
        {--year= : السنة (افتراضي: السنة الحالية)}
        {--month= : الشهر 1-12}
        {--apply : إعادة المسير غير المصروف إلى مسودة واستكمال الموظفين}
        {--force : بلا سؤال تأكيد}';

    protected $description = 'معاينة تصحيح مسير رواتب (بلا صرف تلقائي · ك٫١)';

    public function handle(PayrollService $payroll): int
    {
        $tz = config('app.timezone', 'Africa/Cairo');
        $now = now($tz);
        $year = (int) ($this->option('year') ?: $now->format('Y'));
        $month = (int) ($this->option('month') ?: 0);

        $targets = [];
        if ($month >= 1 && $month <= 12) {
            $targets[] = [$year, $month];
        } else {
            $prev = $now->copy()->startOfMonth()->subMonth();
            $targets[] = [(int) $prev->format('Y'), (int) $prev->format('n')];
            $targets[] = [(int) $now->format('Y'), (int) $now->format('n')];
        }

        $active = Employee::query()
            ->where('status', 'active')
            ->where('base_salary', '>', 0)
            ->orderBy('id')
            ->get(['id', 'name', 'base_salary']);

        foreach ($targets as [$y, $m]) {
            $this->previewOne($payroll, $y, $m, $active);
        }

        if (! $this->option('apply')) {
            $this->warn('وضع معاينة — لا كتابة ولا صرف ولا قيد راتب. للتنفيذ: --apply --force');

            return self::SUCCESS;
        }

        if (! $this->option('force') && ! $this->confirm('إعادة المسيرات غير المصروفة إلى مسودة؟')) {
            return self::FAILURE;
        }

        foreach ($targets as [$y, $m]) {
            $this->applyOne($payroll, $y, $m);
        }

        return self::SUCCESS;
    }

    /**
     * @param  \Illuminate\Support\Collection<int, Employee>  $active
     */
    private function previewOne(PayrollService $payroll, int $year, int $month, $active): void
    {
        $ym = sprintf('%04d-%02d', $year, $month);
        $run = PayrollRun::query()->with('lines')->where(compact('year', 'month'))->first();
        $ended = $payroll->monthHasEnded($year, $month);
        $this->info("مسير {$ym} · الشهر ".($ended ? 'منتهٍ' : 'ما زال مفتوحاً'));

        if (! $run) {
            $this->line('  لا يوجد مسير. المقترح: إعداد مسودة للمراجعة تشمل:');
            foreach ($active as $employee) {
                $this->line("  · {$employee->name} · {$employee->base_salary}");
            }

            return;
        }

        $paid = (int) $run->lines->sum('paid_amount');
        $payouts = PayrollPayout::query()->whereIn('payroll_line_id', $run->lines->pluck('id'))->count();
        $lineEmployeeIds = $run->lines->pluck('employee_id')->map(fn ($id) => (int) $id)->all();
        $missing = $active->filter(fn (Employee $e) => ! in_array((int) $e->id, $lineEmployeeIds, true)
            || (int) $run->lines->firstWhere('employee_id', $e->id)?->base_salary === 0 && (int) $e->base_salary > 0);

        $this->line("  الحالة: {$run->status} · الإجمالي {$run->total_amount} · المصروف {$paid} · دفعات {$payouts}");
        if ($run->status === 'approved' && ! $ended) {
            $this->warn('  اعتُمد قبل انتهاء الشهر.');
        }
        if ($missing->isNotEmpty()) {
            $this->warn('  موظفون نشطون براتب غير مدرجين أو براتب صفر في المسير:');
            foreach ($missing as $employee) {
                $this->line("  · {$employee->name} · {$employee->base_salary}");
            }
        } else {
            $this->line('  كل الموظفين النشطين ذوي الراتب مدرجون.');
        }
        if ($paid > 0 || $payouts > 0) {
            $this->warn('  يوجد صرف — لن يُعاد المسير ولن يُنشأ قيد جديد من هذا الأمر.');
        } elseif ($run->status === 'approved' || $missing->isNotEmpty()) {
            $this->line('  المقترح عند --apply: إعادة المسودة واستكمال البنود بلا اعتماد وبلا صرف.');
        }
    }

    private function applyOne(PayrollService $payroll, int $year, int $month): void
    {
        $ym = sprintf('%04d-%02d', $year, $month);
        $run = PayrollRun::query()->with('lines')->where(compact('year', 'month'))->first();
        if (! $run) {
            $payroll->reopenUnpaidToDraft($year, $month, null, 'مسودة مقترحة للمراجعة — بلا اعتماد');
            $this->info("أُنشئت مسودة {$ym} للمراجعة.");

            return;
        }

        $paid = (int) $run->lines->sum('paid_amount');
        $payouts = PayrollPayout::query()->whereIn('payroll_line_id', $run->lines->pluck('id'))->count();
        if ($paid > 0 || $payouts > 0) {
            $this->warn("تخطي {$ym}: المسير عليه صرف.");

            return;
        }

        $payroll->reopenUnpaidToDraft($year, $month, null, 'أُعيد للمسودة لاستكمال الموظفين — بلا صرف');
        $this->info("أُعيد مسير {$ym} إلى مسودة واستُكمل الموظفون. لم يُعتمد ولم يُصرف.");
    }
}
