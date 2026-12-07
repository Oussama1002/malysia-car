<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Sinistre slice 1 — captured_at + geoloc sur un document d'accident.
 * Utilisé pour les photos mobiles prises sur le parking.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('accident_documents')) {
            return;
        }

        Schema::table('accident_documents', function (Blueprint $table) {
            if (! Schema::hasColumn('accident_documents', 'captured_at')) {
                $table->timestamp('captured_at')->nullable();
            }
            if (! Schema::hasColumn('accident_documents', 'latitude')) {
                $table->decimal('latitude', 9, 6)->nullable();
            }
            if (! Schema::hasColumn('accident_documents', 'longitude')) {
                $table->decimal('longitude', 9, 6)->nullable();
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('accident_documents')) {
            return;
        }

        Schema::table('accident_documents', function (Blueprint $table) {
            foreach (['captured_at', 'latitude', 'longitude'] as $col) {
                if (Schema::hasColumn('accident_documents', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};
