<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Sinistre slice 1 — champs tiers responsable + jalons assureur + finance.
 * Toutes additives, chaque colonne gated par hasColumn pour la relance.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('vehicle_accidents')) {
            return;
        }

        Schema::table('vehicle_accidents', function (Blueprint $table) {
            if (! Schema::hasColumn('vehicle_accidents', 'third_party_name')) {
                $table->string('third_party_name', 200)->nullable()->after('responsible_party');
            }
            if (! Schema::hasColumn('vehicle_accidents', 'third_party_cin')) {
                $table->string('third_party_cin', 50)->nullable()->after('third_party_name');
            }
            if (! Schema::hasColumn('vehicle_accidents', 'third_party_insurer')) {
                $table->string('third_party_insurer', 100)->nullable()->after('third_party_cin');
            }
            if (! Schema::hasColumn('vehicle_accidents', 'third_party_policy_number')) {
                $table->string('third_party_policy_number', 100)->nullable()->after('third_party_insurer');
            }
            if (! Schema::hasColumn('vehicle_accidents', 'third_party_license_plate')) {
                $table->string('third_party_license_plate', 30)->nullable()->after('third_party_policy_number');
            }
            if (! Schema::hasColumn('vehicle_accidents', 'declared_to_insurer_at')) {
                $table->timestamp('declared_to_insurer_at')->nullable();
            }
            if (! Schema::hasColumn('vehicle_accidents', 'expert_appointed_at')) {
                $table->timestamp('expert_appointed_at')->nullable();
            }
            if (! Schema::hasColumn('vehicle_accidents', 'expert_report_received_at')) {
                $table->timestamp('expert_report_received_at')->nullable();
            }
            if (! Schema::hasColumn('vehicle_accidents', 'insurer_decision')) {
                $table->string('insurer_decision', 20)->default('pending');
            }
            if (! Schema::hasColumn('vehicle_accidents', 'deductible_withheld_mad')) {
                $table->decimal('deductible_withheld_mad', 12, 2)->default(0);
            }
            if (! Schema::hasColumn('vehicle_accidents', 'reimbursement_received_mad')) {
                $table->decimal('reimbursement_received_mad', 12, 2)->default(0);
            }
            if (! Schema::hasColumn('vehicle_accidents', 'location_lat')) {
                $table->decimal('location_lat', 9, 6)->nullable();
            }
            if (! Schema::hasColumn('vehicle_accidents', 'location_lng')) {
                $table->decimal('location_lng', 9, 6)->nullable();
            }
            if (! Schema::hasColumn('vehicle_accidents', 'insurance_policy_id')) {
                // snapshot : la police d'assurance active à la date du sinistre
                $table->uuid('insurance_policy_id')->nullable()->index();
            }
            if (! Schema::hasColumn('vehicle_accidents', 'contractual_deductible_mad')) {
                // snapshot : franchise contractuelle au jour du sinistre
                $table->decimal('contractual_deductible_mad', 12, 2)->nullable();
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('vehicle_accidents')) {
            return;
        }

        Schema::table('vehicle_accidents', function (Blueprint $table) {
            foreach ([
                'third_party_name', 'third_party_cin', 'third_party_insurer',
                'third_party_policy_number', 'third_party_license_plate',
                'declared_to_insurer_at', 'expert_appointed_at', 'expert_report_received_at',
                'insurer_decision', 'deductible_withheld_mad', 'reimbursement_received_mad',
                'location_lat', 'location_lng', 'insurance_policy_id', 'contractual_deductible_mad',
            ] as $col) {
                if (Schema::hasColumn('vehicle_accidents', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};
