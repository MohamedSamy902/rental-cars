<?php

namespace App\Console\Commands;

use App\Services\Operations\PettyExpenseMirrorDeduper;
use Illuminate\Console\Command;

/**
 *   php artisan expenses:dedupe-petty-mirrors --dry-run
 *   php artisan expenses:dedupe-petty-mirrors --apply --force
 */
class DedupePettyExpenseMirrorsCommand extends Command
{
    protected $signature = 'expenses:dedupe-petty-mirrors
        {--dry-run : معاينة بلا كتابة}
        {--apply : تنفيذ إعادة الربط والحذف الناعم}
        {--force : بلا سؤال تأكيد}';

    protected $description = 'إزالة مرآة مصروف العهدة المكررة مع الإبقاء على الصف الأصلي وقيده (ك٫١)';

    public function handle(PettyExpenseMirrorDeduper $deduper): int
    {
        $apply = (bool) $this->option('apply');
        $pairs = $deduper->candidates();

        if ($pairs === []) {
            $this->info('لا مرايا مصروف مكررة.');

            return self::SUCCESS;
        }

        $this->table(
            ['mirror_id', 'original_id', 'movement_id', 'amount', 'spent_on'],
            array_map(fn (array $p) => [$p['mirror_id'], $p['original_id'], $p['movement_id'], $p['amount'], $p['spent_on']], $pairs),
        );
        $this->info('أزواج: '.count($pairs).' · مجموع: '.array_sum(array_column($pairs, 'amount')));

        if (! $apply || $this->option('dry-run')) {
            $this->warn('وضع معاينة — لا كتابة. شغّل --apply --force للتنفيذ.');

            return self::SUCCESS;
        }

        if (app()->environment('production') && ! $this->option('force')) {
            $this->error('على الإنتاج استخدم --apply --force بعد المراجعة.');

            return self::FAILURE;
        }

        $result = $deduper->apply(null);
        $this->info("تم ربط {$result['pairs']} حركة وحذف المرآة المكررة حذفاً ناعماً · مجموع {$result['amount']}.");

        return self::SUCCESS;
    }
}
