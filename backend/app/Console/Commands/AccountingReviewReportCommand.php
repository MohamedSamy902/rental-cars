<?php

namespace App\Console\Commands;

use App\Services\Accounting\AccountingReviewService;
use Illuminate\Console\Command;

/**
 * تقرير مراجعة محاسبي — قراءة فقط (ك٫١): لا يكتب ولا يعدّل ولا يعيد احتساب أي سجل.
 */
class AccountingReviewReportCommand extends Command
{
    protected $signature = 'accounting:review-report
        {--month= : شهر للمقارنة بين الشاشات بصيغة YYYY-MM}
        {--json : مخرجات JSON}';

    protected $description = 'مراجعة محاسبية شاملة: يقيس حجم كل ملاحظة ويقارن أرقام الشهر بين الشاشات (قراءة فقط)';

    public function handle(AccountingReviewService $review): int
    {
        $checks = $review->checks();
        $month = (string) $this->option('month');
        $comparison = [];
        if ($month !== '') {
            if (! preg_match('/^(\d{4})-(\d{2})$/', $month, $m) || (int) $m[2] < 1 || (int) $m[2] > 12) {
                $this->error('صيغة الشهر YYYY-MM.');

                return self::INVALID;
            }
            $comparison = $review->monthComparison((int) $m[1], (int) $m[2]);
        }

        if ($this->option('json')) {
            $this->line((string) json_encode(['checks' => $checks, 'month_comparison' => $comparison], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));

            return self::SUCCESS;
        }

        $this->info('== المراجعة المحاسبية (قراءة فقط) ==');
        $this->table(
            ['القسم', 'الفحص', 'العدد', 'المبلغ', 'أمثلة (id)'],
            array_map(fn (array $c) => [$c['group'], $c['title'], $c['count'], $c['amount'], implode(',', $c['samples'])], $checks),
        );

        if ($comparison !== []) {
            $this->info("== مقارنة أرقام {$month} بين الشاشات ==");
            $this->table(['البند', 'المصدر', 'القيمة'], array_map(fn (array $r) => [$r['concept'], $r['source'], $r['value']], $comparison));
        }

        $flagged = count(array_filter($checks, fn (array $c) => $c['count'] > 0));
        $this->line("النتيجة: {$flagged} فحص فيه حالات. لم يُعدَّل أي سجل.");

        return self::SUCCESS;
    }
}
