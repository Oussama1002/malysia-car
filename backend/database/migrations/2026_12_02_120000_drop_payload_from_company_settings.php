<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The `payload` JSON column on `company_settings` is dead weight: the model
 * uses a row-per-key schema (group/key/value) and nothing writes to
 * `payload`. CompanyDefaults used to read it and always got NULL, falling
 * back to hardcoded defaults regardless of what the admin saved. Drop it.
 * Idempotent on re-apply: only touches the column when it exists.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('company_settings') && Schema::hasColumn('company_settings', 'payload')) {
            Schema::table('company_settings', function (Blueprint $table) {
                $table->dropColumn('payload');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('company_settings') && ! Schema::hasColumn('company_settings', 'payload')) {
            Schema::table('company_settings', function (Blueprint $table) {
                $table->json('payload')->nullable()->after('company_id');
            });
        }
    }
};
