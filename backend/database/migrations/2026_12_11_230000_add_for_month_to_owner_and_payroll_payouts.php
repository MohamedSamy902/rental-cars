<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('owner_payouts') && ! Schema::hasColumn('owner_payouts', 'for_month')) {
            Schema::table('owner_payouts', function (Blueprint $table) {
                $table->string('for_month', 7)->nullable()->after('paid_on');
                $table->string('kind', 20)->nullable()->after('for_month');
                $table->index('for_month');
            });
            // Backfill: existing rows keep cash-month attribution until remediation reassigns.
            DB::table('owner_payouts')->orderBy('id')->chunkById(200, function ($rows) {
                foreach ($rows as $row) {
                    $paidOn = (string) ($row->paid_on ?? '');
                    $ym = strlen($paidOn) >= 7 ? substr($paidOn, 0, 7) : null;
                    if ($ym === null || ! preg_match('/^\d{4}-\d{2}$/', $ym)) {
                        continue;
                    }
                    DB::table('owner_payouts')->where('id', $row->id)->update([
                        'for_month' => $ym,
                        'kind' => 'legacy',
                    ]);
                }
            });
        }

        if (Schema::hasTable('payroll_payouts') && ! Schema::hasColumn('payroll_payouts', 'for_month')) {
            Schema::table('payroll_payouts', function (Blueprint $table) {
                $table->string('for_month', 7)->nullable()->after('paid_on');
                $table->string('kind', 20)->nullable()->after('for_month');
                $table->index('for_month');
            });
            DB::table('payroll_payouts')->orderBy('id')->chunkById(200, function ($rows) {
                foreach ($rows as $row) {
                    $paidOn = (string) ($row->paid_on ?? '');
                    $ym = strlen($paidOn) >= 7 ? substr($paidOn, 0, 7) : null;
                    if ($ym === null || ! preg_match('/^\d{4}-\d{2}$/', $ym)) {
                        continue;
                    }
                    DB::table('payroll_payouts')->where('id', $row->id)->update([
                        'for_month' => $ym,
                        'kind' => 'legacy',
                    ]);
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('owner_payouts') && Schema::hasColumn('owner_payouts', 'for_month')) {
            Schema::table('owner_payouts', function (Blueprint $table) {
                $table->dropIndex(['for_month']);
                $table->dropColumn(['for_month', 'kind']);
            });
        }
        if (Schema::hasTable('payroll_payouts') && Schema::hasColumn('payroll_payouts', 'for_month')) {
            Schema::table('payroll_payouts', function (Blueprint $table) {
                $table->dropIndex(['for_month']);
                $table->dropColumn(['for_month', 'kind']);
            });
        }
    }
};
