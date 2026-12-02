<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Admin-defined login window per user. When both columns are set, logins
 * outside the [start, end] window route through the admin-approval flow
 * (createPending) instead of returning a token immediately.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('users')) {
            return;
        }
        Schema::table('users', function (Blueprint $table) {
            if (! Schema::hasColumn('users', 'login_window_start')) {
                $table->time('login_window_start')->nullable()->after('locale');
            }
            if (! Schema::hasColumn('users', 'login_window_end')) {
                $table->time('login_window_end')->nullable()->after('login_window_start');
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('users')) {
            return;
        }
        Schema::table('users', function (Blueprint $table) {
            if (Schema::hasColumn('users', 'login_window_end')) {
                $table->dropColumn('login_window_end');
            }
            if (Schema::hasColumn('users', 'login_window_start')) {
                $table->dropColumn('login_window_start');
            }
        });
    }
};
