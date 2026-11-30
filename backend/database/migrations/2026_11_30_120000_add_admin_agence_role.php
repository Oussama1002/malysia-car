<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Nouveau rôle ADMIN_AGENCE : administrateur d'une agence.
 *
 * - L'ADMIN (système) gère toute la structure (toutes les agences, les
 *   rôles, les paramètres globaux).
 * - L'ADMIN_AGENCE pilote une seule agence : création/édition des comptes
 *   staff rattachés à SA branche, suivi complet de l'activité (flotte,
 *   contrats, finance, GPS, notifications, audit, documents), mais il ne
 *   peut PAS toucher au catalogue des rôles, créer/supprimer des agences,
 *   ni modifier les paramètres système globaux.
 *
 * Le périmètre « par agence » est déjà porté par l'affectation
 * users.branch_id / user_branches : il suffit de rattacher ce rôle à une
 * seule agence pour que les listes et drawers restent filtrés.
 *
 * Idempotent : crée le rôle s'il manque et insère les paires manquantes.
 * Rollback : retire les permissions, les affectations, puis le rôle.
 */
return new class extends Migration {
    private const CODE = 'ADMIN_AGENCE';
    private const NAME = "Administrateur d'agence";

    /** Permissions refusées à l'ADMIN_AGENCE — tout le reste lui est accordé. */
    private function denied(): array
    {
        return [
            // Catalogue global des rôles / permissions : réservé à l'ADMIN
            'manage_roles',
            'roles.manage',
            'roles.sync_permissions',
            // Création / suppression d'agences — un admin d'agence ne gère
            // que la sienne, il ne peut pas en créer d'autres.
            'manage_branches',
            'branches.manage',
            // Paramètres système globaux (SMTP, GPS provider, numérotation…)
            'manage_settings',
        ];
    }

    public function up(): void
    {
        $now = now();

        $this->ensureRole(self::CODE, self::NAME, $now);

        $allCodes = DB::table('permissions')->pluck('code')->all();
        $granted = array_values(array_diff($allCodes, $this->denied()));
        $this->grant(self::CODE, $granted);
    }

    public function down(): void
    {
        $roleId = DB::table('roles')->where('code', self::CODE)->value('id');
        if (! $roleId) {
            return;
        }
        DB::table('role_permissions')->where('role_id', $roleId)->delete();
        DB::table('user_roles')->where('role_id', $roleId)->delete();
        DB::table('roles')->where('id', $roleId)->delete();
    }

    private function ensureRole(string $code, string $name, $now): void
    {
        if (DB::table('roles')->where('code', $code)->exists()) {
            return;
        }
        DB::table('roles')->insert([
            'code' => $code,
            'name' => $name,
            'is_system_role' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    private function grant(string $roleCode, array $codes): void
    {
        $roleId = DB::table('roles')->where('code', $roleCode)->value('id');
        if (! $roleId) {
            return;
        }
        $permIds = DB::table('permissions')->whereIn('code', $codes)->pluck('id')->all();
        foreach ($permIds as $permId) {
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
};
