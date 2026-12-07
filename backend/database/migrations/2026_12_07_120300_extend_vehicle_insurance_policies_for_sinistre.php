<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Sinistre slice 1 — franchise contractuelle, couvertures, courtier.
 *
 * Déviation spec §2.4 : la table `vehicle_insurance_policies` existe déjà
 * (migration 2026_05_01_120000) avec insurer_name, policy_number, start/end
 * dates, premium_amount, status, document_file_id. On garde ce qui est là
 * et on étend seulement ce qui manque (franchise contractuelle, couvertures,
 * courtier).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('vehicle_insurance_policies')) {
            return;
        }

        Schema::table('vehicle_insurance_policies', function (Blueprint $table) {
            if (! Schema::hasColumn('vehicle_insurance_policies', 'contractual_deductible_mad')) {
                $table->decimal('contractual_deductible_mad', 12, 2)->default(0);
            }
            if (! Schema::hasColumn('vehicle_insurance_policies', 'coverages')) {
                // ex. ["rc","bris_glace","dta","vol","vat"]
                $table->json('coverages')->nullable();
            }
            if (! Schema::hasColumn('vehicle_insurance_policies', 'broker_name')) {
                $table->string('broker_name', 150)->nullable();
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('vehicle_insurance_policies')) {
            return;
        }

        Schema::table('vehicle_insurance_policies', function (Blueprint $table) {
            foreach (['contractual_deductible_mad', 'coverages', 'broker_name'] as $col) {
                if (Schema::hasColumn('vehicle_insurance_policies', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};
