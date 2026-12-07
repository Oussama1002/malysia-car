<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Sinistre slice 1 — permissions finance & polices d'assurance.
 *
 * 1) Enregistre les codes manquants (`accidents.finance`,
 *    `insurance_policies.view`, `insurance_policies.manage`).
 * 2) Les associe aux rôles décrits dans la spec §3, sans doubler les lignes
 *    déjà présentes.
 *
 * Idempotent : la relance ne crée rien en double, et le rollback retire
 * uniquement les paires que cette migration a insérées.
 */
return new class extends Migration {
    /**
     * @var array<int, array{code: string, module_name: string, action_name: string, description: string}>
     *
     * La table `permissions` (migration 2026_04_23_100000) utilise les
     * colonnes `module_name` + `action_name` — pas `module` comme supposé
     * dans le premier jet. `action_name` est NOT NULL, donc on dérive la
     * valeur du suffixe du code (`accidents.finance` → `finance`).
     */
    private const PERMISSIONS = [
        ['code' => 'accidents.finance', 'module_name' => 'fleet', 'action_name' => 'finance', 'description' => 'Enregistrer franchise / indemnité / recouvrement sinistre'],
        ['code' => 'insurance_policies.view', 'module_name' => 'fleet', 'action_name' => 'view', 'description' => "Voir les polices d'assurance véhicule"],
        ['code' => 'insurance_policies.manage', 'module_name' => 'fleet', 'action_name' => 'manage', 'description' => "Gérer les polices d'assurance véhicule"],
    ];

    /** @var array<string, array<int, string>> */
    private const ROLE_GRANTS = [
        'ADMIN' => ['accidents.finance', 'insurance_policies.view', 'insurance_policies.manage'],
        'ADMIN_AGENCE' => ['accidents.finance', 'insurance_policies.view', 'insurance_policies.manage'],
        'DIRECTEUR' => ['accidents.finance', 'insurance_policies.view', 'insurance_policies.manage'],
        'COMPTABLE' => ['accidents.finance', 'insurance_policies.view'],
        'GESTIONNAIRE_FLOTTE' => ['insurance_policies.view', 'insurance_policies.manage'],
    ];

    public function up(): void
    {
        foreach (self::PERMISSIONS as $perm) {
            $existing = DB::table('permissions')->where('code', $perm['code'])->value('id');
            if ($existing) {
                continue;
            }
            DB::table('permissions')->insert([
                'code' => $perm['code'],
                'module_name' => $perm['module_name'],
                'action_name' => $perm['action_name'],
                'description' => $perm['description'],
            ]);
        }

        foreach (self::ROLE_GRANTS as $roleCode => $codes) {
            $roleId = DB::table('roles')->where('code', $roleCode)->value('id');
            if (! $roleId) {
                continue;
            }
            foreach ($codes as $code) {
                $permId = DB::table('permissions')->where('code', $code)->value('id');
                if (! $permId) {
                    continue;
                }
                $exists = DB::table('role_permissions')
                    ->where('role_id', $roleId)
                    ->where('permission_id', $permId)
                    ->exists();
                if ($exists) {
                    continue;
                }
                DB::table('role_permissions')->insert([
                    'role_id' => $roleId,
                    'permission_id' => $permId,
                ]);
            }
        }
    }

    public function down(): void
    {
        $codes = array_column(self::PERMISSIONS, 'code');
        $permIds = DB::table('permissions')->whereIn('code', $codes)->pluck('id')->all();
        if ($permIds === []) {
            return;
        }
        DB::table('role_permissions')->whereIn('permission_id', $permIds)->delete();
        DB::table('permissions')->whereIn('id', $permIds)->delete();
    }
};
