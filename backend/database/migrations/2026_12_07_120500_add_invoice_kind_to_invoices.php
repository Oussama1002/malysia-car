<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Sinistre slice 1 — distingue une facture standard d'une facture de
 * recouvrement (tiers responsable ou franchise client). String libre : la
 * valeur est vérifiée côté InvoiceController (slice 3).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('invoices')) {
            return;
        }

        Schema::table('invoices', function (Blueprint $table) {
            if (! Schema::hasColumn('invoices', 'invoice_kind')) {
                $table->string('invoice_kind', 30)->default('standard');
            }
            if (! Schema::hasColumn('invoices', 'accident_id')) {
                $table->unsignedBigInteger('accident_id')->nullable()->index();
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('invoices')) {
            return;
        }

        Schema::table('invoices', function (Blueprint $table) {
            foreach (['invoice_kind', 'accident_id'] as $col) {
                if (Schema::hasColumn('invoices', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};
