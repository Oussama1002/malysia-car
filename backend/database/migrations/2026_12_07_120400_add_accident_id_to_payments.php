<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Sinistre slice 1 — rattache un paiement à un accident (franchise retenue,
 * indemnité assureur, recouvrement tiers). `payment_type` reste un string(50)
 * libre côté DB : les nouvelles valeurs (deductible_withholding,
 * insurer_reimbursement, third_party_recovery) sont validées côté
 * PaymentController (slice 3).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('payments')) {
            return;
        }

        Schema::table('payments', function (Blueprint $table) {
            if (! Schema::hasColumn('payments', 'accident_id')) {
                // vehicle_accidents.id est bigint → unsignedBigInteger, pas uuid.
                $table->unsignedBigInteger('accident_id')->nullable()->index();
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('payments')) {
            return;
        }

        Schema::table('payments', function (Blueprint $table) {
            if (Schema::hasColumn('payments', 'accident_id')) {
                $table->dropColumn('accident_id');
            }
        });
    }
};
