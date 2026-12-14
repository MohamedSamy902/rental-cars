<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * قيود CHECK دفاعية على MySQL/MariaDB فقط، وتُضاف **فقط إن لم يوجد صف مخالف حالياً** (ك٫١ — لا تعديل ولا حذف):
 * - journal_lines: سطر القيد إما مدين أو دائن (ليس الاثنين معاً).
 * - payments: المبلغ أكبر من صفر.
 * أي فشل في الإضافة يُتجاهل بدل إفشال النشر؛ فحص accounting:audit-integrity يبقى خط الدفاع الأول.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            return;
        }

        $this->addCheck(
            'journal_lines',
            'journal_lines_one_sided',
            'NOT (debit > 0 AND credit > 0)',
            'SELECT COUNT(*) AS n FROM journal_lines WHERE debit > 0 AND credit > 0',
        );
        $this->addCheck(
            'payments',
            'payments_amount_positive',
            'amount > 0',
            'SELECT COUNT(*) AS n FROM payments WHERE amount <= 0',
        );
    }

    public function down(): void
    {
        if (! in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            return;
        }
        foreach ([['journal_lines', 'journal_lines_one_sided'], ['payments', 'payments_amount_positive']] as [$table, $name]) {
            try {
                DB::statement(DB::getDriverName() === 'mariadb'
                    ? "ALTER TABLE `{$table}` DROP CONSTRAINT `{$name}`"
                    : "ALTER TABLE `{$table}` DROP CHECK `{$name}`");
            } catch (Throwable) {
                // غير موجود.
            }
        }
    }

    private function addCheck(string $table, string $name, string $expression, string $violationSql): void
    {
        if (! Schema::hasTable($table)) {
            return;
        }
        try {
            if ((int) (DB::selectOne($violationSql)->n ?? 0) > 0) {
                return;
            }
            DB::statement("ALTER TABLE `{$table}` ADD CONSTRAINT `{$name}` CHECK ({$expression})");
        } catch (Throwable) {
            // إصدار قاعدة لا يدعم CHECK أو القيد موجود — لا يفشل النشر.
        }
    }
};
