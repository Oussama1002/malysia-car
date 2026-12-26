<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Sinistre slice 5 — accès en lecture au module web Sinistres (spec §3).
 *
 * COMPTABLE détient déjà `accidents.finance` mais ne pouvait pas ouvrir la
 * liste ni la fiche (pas de `accidents.view`). AGENT_COMMERCIAL est dans la
 * liste spec pour la lecture.
 *
 * Idempotent ; le rollback retire uniquement les paires de cette migration.
 */
return new class extends Migration {
    /** @var array<string, array<int, string>> */
    private const ROLE_GRANTS = [
        'COMPTABLE' => ['accidents.view'],
        'AGENT_COMMERCIAL' => ['accidents.view'],
    ];

    public function up(): void
    {
        $permId = DB::table('permissions')->where('code', 'accidents.view')->value('id');
        if (! $permId) {
            $permId = DB::table('permissions')->insertGetId([
                'code' => 'accidents.view',
                'module_name' => 'fleet',
                'action_name' => 'view',
                'description' => 'Voir les sinistres',
            ]);
        }

        foreach (self::ROLE_GRANTS as $roleCode => $codes) {
            $roleId = DB::table('roles')->where('code', $roleCode)->value('id');
            if (! $roleId) {
                continue;
            }
            $exists = DB::table('role_permissions')
                ->where('role_id', $roleId)
                ->where('permission_id', $permId)
                ->exists();
            if (! $exists) {
                DB::table('role_permissions')->insert([
                    'role_id' => $roleId,
                    'permission_id' => $permId,
                ]);
            }
        }
    }

    public function down(): void
    {
        $permId = DB::table('permissions')->where('code', 'accidents.view')->value('id');
        if (! $permId) {
            return;
        }
        $roleIds = DB::table('roles')->whereIn('code', array_keys(self::ROLE_GRANTS))->pluck('id')->all();
        DB::table('role_permissions')
            ->where('permission_id', $permId)
            ->whereIn('role_id', $roleIds)
            ->delete();
    }
};
