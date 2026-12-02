<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Ajoute la permission `payments.cheque_status` et la donne aux rôles
 * financiers (ADMIN, DIRECTEUR, COMPTABLE). Elle gouverne la nouvelle
 * route POST /v1/payments/{payment}/cheque-status qui permet à la
 * comptabilité de passer un chèque en « encaissé » ou « rejeté » (le
 * paiement est alors renversé — cf. PaymentController@updateChequeStatus).
 *
 * Sans cette permission les écrans Paiements remontent un 403 au premier
 * clic. Les tests `BouncedChequeTest` tombaient d'ailleurs sur une route
 * manquante avant ce lot.
 *
 * Idempotent : on n'insère la permission et la paire role_permission que
 * si elles n'existent pas déjà.
 */
return new class extends Migration {
    private const CODE = 'payments.cheque_status';

    private const MODULE = 'finance';

    private const LABEL = 'Mettre à jour le statut d\'un chèque (encaissé / rejeté)';

    private const ROLES = ['ADMIN', 'DIRECTEUR', 'COMPTABLE'];

    public function up(): void
    {
        $permId = DB::table('permissions')->where('code', self::CODE)->value('id');
        if (!$permId) {
            $permId = (string) Str::uuid();
            DB::table('permissions')->insert([
                'id' => $permId,
                'code' => self::CODE,
                'module_name' => self::MODULE,
                'action_name' => 'Payments cheque status',
                'description' => self::LABEL,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        foreach (self::ROLES as $code) {
            $roleId = DB::table('roles')->where('code', $code)->value('id');
            if (!$roleId) {
                continue;
            }
            $exists = DB::table('role_permissions')
                ->where('role_id', $roleId)
                ->where('permission_id', $permId)
                ->exists();
            if (!$exists) {
                DB::table('role_permissions')->insert([
                    'role_id' => $roleId,
                    'permission_id' => $permId,
                ]);
            }
        }
    }

    public function down(): void
    {
        $permId = DB::table('permissions')->where('code', self::CODE)->value('id');
        if (!$permId) {
            return;
        }
        DB::table('role_permissions')->where('permission_id', $permId)->delete();
        DB::table('permissions')->where('id', $permId)->delete();
    }
};
