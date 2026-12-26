<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Sinistre slice 8 — rapport « sinistralité par conducteur » (spec §4.4) :
 * données personnelles, derrière une permission dédiée `reports.sensitive`.
 * Accordée au DIRECTEUR (ADMIN passe toutes les permissions).
 *
 * Idempotent ; le rollback retire la permission et ses attributions.
 */
return new class extends Migration {
    private const CODE = 'reports.sensitive';

    private const ROLES = ['DIRECTEUR'];

    public function up(): void
    {
        $permId = DB::table('permissions')->where('code', self::CODE)->value('id');
        if (! $permId) {
            $permId = DB::table('permissions')->insertGetId([
                'code' => self::CODE,
                'module_name' => 'reports',
                'action_name' => 'sensitive',
                'description' => 'Voir les rapports contenant des données personnelles (sinistralité par conducteur)',
            ]);
        }

        foreach (self::ROLES as $roleCode) {
            $roleId = DB::table('roles')->where('code', $roleCode)->value('id');
            if (! $roleId) {
                continue;
            }
            $exists = DB::table('role_permissions')
                ->where('role_id', $roleId)
                ->where('permission_id', $permId)
                ->exists();
            if (! $exists) {
                DB::table('role_permissions')->insert(['role_id' => $roleId, 'permission_id' => $permId]);
            }
        }
    }

    public function down(): void
    {
        $permId = DB::table('permissions')->where('code', self::CODE)->value('id');
        if (! $permId) {
            return;
        }
        DB::table('role_permissions')->where('permission_id', $permId)->delete();
        DB::table('permissions')->where('id', $permId)->delete();
    }
};
