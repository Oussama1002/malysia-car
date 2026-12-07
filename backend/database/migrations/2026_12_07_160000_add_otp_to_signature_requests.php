<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Ajoute un OTP SMS au flux public de signature : l'ancienne page
 * `/sign/<token>` acceptait n'importe quel nom + dessin. On l'adosse
 * désormais à un code à 6 chiffres envoyé au signer_phone (ou
 * signer_email à défaut). La migration est additive : les anciennes
 * lignes restent exploitables, le contrôleur public gère le cas
 * "pas d'OTP vérifié" en demandant l'envoi avant de rendre la zone
 * de signature.
 *
 * Idempotente : chaque colonne est testée avec `hasColumn` avant ajout.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('signature_requests', function (Blueprint $t) {
            if (! Schema::hasColumn('signature_requests', 'otp_code')) {
                $t->string('otp_code', 10)->nullable()->after('signer_phone');
            }
            if (! Schema::hasColumn('signature_requests', 'otp_expires_at')) {
                $t->timestamp('otp_expires_at')->nullable()->after('otp_code');
            }
            if (! Schema::hasColumn('signature_requests', 'otp_last_sent_at')) {
                $t->timestamp('otp_last_sent_at')->nullable()->after('otp_expires_at');
            }
            if (! Schema::hasColumn('signature_requests', 'otp_verified_at')) {
                $t->timestamp('otp_verified_at')->nullable()->after('otp_last_sent_at');
            }
            if (! Schema::hasColumn('signature_requests', 'otp_attempts')) {
                $t->unsignedTinyInteger('otp_attempts')->default(0)->after('otp_verified_at');
            }
            // Nouveau document : PDF du contrat signé (signature apposée).
            // Distinct de document_id (contrat vierge envoyé au client) et
            // de contract_signatures.proof_document_id (certificat de preuve).
            if (! Schema::hasColumn('signature_requests', 'signed_document_id')) {
                $t->uuid('signed_document_id')->nullable()->after('document_id');
            }
        });
    }

    public function down(): void
    {
        Schema::table('signature_requests', function (Blueprint $t) {
            foreach (['otp_code', 'otp_expires_at', 'otp_last_sent_at', 'otp_verified_at', 'otp_attempts', 'signed_document_id'] as $col) {
                if (Schema::hasColumn('signature_requests', $col)) {
                    $t->dropColumn($col);
                }
            }
        });
    }
};
