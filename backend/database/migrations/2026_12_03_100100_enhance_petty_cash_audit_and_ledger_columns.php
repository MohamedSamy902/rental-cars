<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('petty_cash_accounts', function (Blueprint $table) {
            if (! Schema::hasColumn('petty_cash_accounts', 'opening_balance')) {
                $table->integer('opening_balance')->default(0)->after('limit_amount');
            }
        });

        Schema::table('petty_cash_movements', function (Blueprint $table) {
            if (! Schema::hasColumn('petty_cash_movements', 'expense_id')) {
                $table->foreignId('expense_id')->nullable()->after('work_order_id')->constrained('expenses')->nullOnDelete();
            }
            if (! Schema::hasColumn('petty_cash_movements', 'source_type')) {
                $table->string('source_type', 40)->nullable()->after('type');
            }
            if (! Schema::hasColumn('petty_cash_movements', 'balance_before')) {
                $table->integer('balance_before')->nullable()->after('amount');
            }
            if (! Schema::hasColumn('petty_cash_movements', 'balance_after')) {
                $table->integer('balance_after')->nullable()->after('balance_before');
            }
            $table->index(['petty_cash_account_id', 'moved_on', 'id'], 'pcm_account_moved_id_idx');
        });
    }

    public function down(): void
    {
        Schema::table('petty_cash_movements', function (Blueprint $table) {
            $table->dropIndex('pcm_account_moved_id_idx');
            if (Schema::hasColumn('petty_cash_movements', 'expense_id')) {
                $table->dropConstrainedForeignId('expense_id');
            }
            foreach (['source_type', 'balance_before', 'balance_after'] as $col) {
                if (Schema::hasColumn('petty_cash_movements', $col)) {
                    $table->dropColumn($col);
                }
            }
        });

        Schema::table('petty_cash_accounts', function (Blueprint $table) {
            if (Schema::hasColumn('petty_cash_accounts', 'opening_balance')) {
                $table->dropColumn('opening_balance');
            }
        });
    }
};
