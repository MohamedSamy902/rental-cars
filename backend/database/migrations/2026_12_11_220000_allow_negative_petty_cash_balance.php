<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * المصروف من العهدة بعد تصفية برصيد صفر يحتاج رصيداً سالباً مسموحاً في المعايير.
 * العمود كان unsigned فيجعل التحديث يفشل على MySQL/MariaDB.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('petty_cash_accounts') || ! Schema::hasColumn('petty_cash_accounts', 'balance')) {
            return;
        }

        $driver = Schema::getConnection()->getDriverName();
        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            DB::statement('ALTER TABLE petty_cash_accounts MODIFY balance INT NOT NULL DEFAULT 0');

            return;
        }

        // sqlite وغيره: لا قيد unsigned فعلي يحتاج تعديلاً.
    }

    public function down(): void
    {
        if (! Schema::hasTable('petty_cash_accounts') || ! Schema::hasColumn('petty_cash_accounts', 'balance')) {
            return;
        }

        $driver = Schema::getConnection()->getDriverName();
        if (! in_array($driver, ['mysql', 'mariadb'], true)) {
            return;
        }

        // لا نرجع unsigned إن وُجدت أرصدة سالبة (ك٫١ — لا نكسر البيانات).
        $min = (int) DB::table('petty_cash_accounts')->min('balance');
        if ($min < 0) {
            return;
        }

        DB::statement('ALTER TABLE petty_cash_accounts MODIFY balance INT UNSIGNED NOT NULL DEFAULT 0');
    }
};
