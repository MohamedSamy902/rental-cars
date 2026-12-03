<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('permission_user')) {
            Schema::create('permission_user', function (Blueprint $table) {
                $table->foreignId('user_id')->constrained()->cascadeOnDelete();
                $table->foreignId('permission_id')->constrained()->cascadeOnDelete();
                $table->primary(['user_id', 'permission_id']);
            });
        }

        if (Schema::hasTable('permissions')) {
            $permId = DB::table('permissions')->where('key', 'petty_cash.self_topup')->value('id');
            if (! $permId) {
                $now = now();
                $permId = DB::table('permissions')->insertGetId([
                    'key' => 'petty_cash.self_topup',
                    'label' => 'العهدة · إضافة عهدة',
                    'module' => 'petty_cash',
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }

            if (Schema::hasTable('roles') && Schema::hasTable('permission_role')) {
                $superRoleId = DB::table('roles')->where('name', 'super_admin')->value('id');
                if ($superRoleId) {
                    $exists = DB::table('permission_role')
                        ->where('role_id', $superRoleId)
                        ->where('permission_id', $permId)
                        ->exists();
                    if (! $exists) {
                        DB::table('permission_role')->insert([
                            'role_id' => $superRoleId,
                            'permission_id' => $permId,
                        ]);
                    }
                }
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('permission_user');
    }
};
