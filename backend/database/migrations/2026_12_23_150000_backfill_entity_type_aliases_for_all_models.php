<?php

use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The 2026-11-24 backfill only converted the 22 models then in the morph map.
 * Every model now has an alias (AppServiceProvider), so convert the remaining
 * legacy "App\Models\…" values in audit_logs / app_notifications too; the
 * audit filter only knows the short codes. Idempotent.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (Relation::morphMap() as $alias => $class) {
            foreach (['audit_logs', 'app_notifications'] as $table) {
                if (Schema::hasTable($table) && Schema::hasColumn($table, 'entity_type')) {
                    DB::table($table)->where('entity_type', $class)->update(['entity_type' => $alias]);
                }
            }
        }
    }

    public function down(): void
    {
        // Backfill only — reversing would re-introduce the two-encoding bug.
    }
};
