<?php

namespace App\Console\Commands;

use App\Support\PermissionCatalog;
use Illuminate\Console\Command;

/**
 * يثبّت كتالوج الصلاحيات على الإنتاج بلا بيانات عرض (ك٫١):
 * يضيف المفاتيح الجديدة ويضمن أن تعديل العقد يبقى للسوبر أدمن فقط.
 */
class EnsurePermissionsCommand extends Command
{
    protected $signature = 'permissions:ensure';

    protected $description = 'تثبيت كتالوج الصلاحيات · تعديل العقد للسوبر أدمن فقط';

    public function handle(): int
    {
        PermissionCatalog::ensureSeeded();
        $this->info('تم تثبيت الصلاحيات (تعديل العقد = سوبر أدمن فقط).');

        return self::SUCCESS;
    }
}
