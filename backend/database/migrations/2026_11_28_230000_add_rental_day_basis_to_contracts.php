<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * ك٫١: عقود موجودة تُثبَّت على elapsed_24h دون إعادة حساب إيجار/قيود.
 * العقود الجديدة تُنشأ بـ calendar_inclusive (عدّ تقويمي شامل الطرفين).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('contracts', function (Blueprint $table) {
            $table->string('rental_day_basis', 32)
                ->default('elapsed_24h')
                ->after('approved_days');
        });

        // تثبيت صريح لكل الصفوف الحالية على القاعدة القديمة (لا لمس مبالغ).
        DB::table('contracts')->update(['rental_day_basis' => 'elapsed_24h']);
    }

    public function down(): void
    {
        Schema::table('contracts', function (Blueprint $table) {
            $table->dropColumn('rental_day_basis');
        });
    }
};
