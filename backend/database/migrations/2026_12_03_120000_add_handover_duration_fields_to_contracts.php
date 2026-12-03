<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * عقود جديدة بمدة بالأيام تُحسب من لحظة التسليم (٢٤ ساعة لليوم).
 * أعمدة إضافية فقط — العقود الحالية تبقى بقيمها (NULL) وبقاعدة أيامها دون أي تعديل.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('contracts', function (Blueprint $table) {
            $table->unsignedSmallInteger('booked_days')->nullable()->after('approved_days');
            $table->dateTime('scheduled_starts_at')->nullable()->after('starts_at');
            $table->unsignedInteger('late_fee_amount')->nullable()->after('other_fees_description');
        });
    }

    public function down(): void
    {
        Schema::table('contracts', function (Blueprint $table) {
            $table->dropColumn(['booked_days', 'scheduled_starts_at', 'late_fee_amount']);
        });
    }
};
