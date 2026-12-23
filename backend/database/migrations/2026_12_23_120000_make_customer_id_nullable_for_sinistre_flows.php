<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Sinistre slice 3 — les flux financiers d'un sinistre n'ont pas de client :
 *  - invoices : la facture de recouvrement (invoice_kind =
 *    recovery_third_party) est adressée au tiers responsable ;
 *  - payments : l'indemnité assureur (insurer_reimbursement) et le
 *    règlement du tiers (third_party_recovery) viennent de l'extérieur.
 *
 * customer_id était NOT NULL sur les deux tables d'origine : l'émission
 * échouait sur la contrainte. On l'ouvre à NULL.
 *
 * Idempotent : ne touche une colonne que si elle est encore NOT NULL.
 * Pas de rollback vers NOT NULL : des lignes sans client peuvent exister.
 */
return new class extends Migration {
    public function up(): void
    {
        foreach (['invoices', 'payments'] as $tableName) {
            if (! Schema::hasTable($tableName) || ! Schema::hasColumn($tableName, 'customer_id')) {
                continue;
            }

            $column = collect(Schema::getColumns($tableName))->firstWhere('name', 'customer_id');
            if (($column['nullable'] ?? false) === true) {
                continue;
            }

            Schema::table($tableName, function (Blueprint $table) {
                $table->uuid('customer_id')->nullable()->change();
            });
        }
    }

    public function down(): void
    {
        // Volontairement vide (voir docblock).
    }
};
