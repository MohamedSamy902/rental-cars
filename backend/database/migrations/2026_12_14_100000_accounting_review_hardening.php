<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * إضافات غير مدمّرة فقط (ك٫١): أعمدة اختيارية بلا تعبئة ولا تعديل لأي صف قائم.
 * - contracts.total_locked_at: يُختم عند الإقفال الجديد فيصير الصفر المعتمد صفراً ولا يُعاد تسعيره.
 * - owner_payouts / payroll_payouts .actual_paid_on: تاريخ الصرف الفعلي بجانب تاريخ شهر التسوية.
 * - فريد (payroll_run_id, employee_id) يُضاف فقط إن لم توجد تكرارات حالية.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('contracts', 'total_locked_at')) {
            Schema::table('contracts', function (Blueprint $table) {
                $table->timestamp('total_locked_at')->nullable();
            });
        }

        foreach (['owner_payouts', 'payroll_payouts'] as $name) {
            if (Schema::hasTable($name) && ! Schema::hasColumn($name, 'actual_paid_on')) {
                Schema::table($name, function (Blueprint $table) {
                    $table->date('actual_paid_on')->nullable();
                });
            }
        }

        if (Schema::hasTable('payroll_lines')) {
            $duplicates = DB::table('payroll_lines')
                ->select('payroll_run_id', 'employee_id')
                ->groupBy('payroll_run_id', 'employee_id')
                ->havingRaw('COUNT(*) > 1')
                ->exists();
            if (! $duplicates) {
                try {
                    Schema::table('payroll_lines', function (Blueprint $table) {
                        $table->unique(['payroll_run_id', 'employee_id'], 'payroll_lines_run_employee_unique');
                    });
                } catch (Throwable) {
                    // الفهرس موجود مسبقاً أو غير مدعوم — لا يفشل النشر.
                }
            }
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('contracts', 'total_locked_at')) {
            Schema::table('contracts', function (Blueprint $table) {
                $table->dropColumn('total_locked_at');
            });
        }
        foreach (['owner_payouts', 'payroll_payouts'] as $name) {
            if (Schema::hasTable($name) && Schema::hasColumn($name, 'actual_paid_on')) {
                Schema::table($name, function (Blueprint $table) {
                    $table->dropColumn('actual_paid_on');
                });
            }
        }
    }
};
