<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Sinistre slice 1 — journal des transitions d'état d'un sinistre.
 *
 * Déviation spec §2.1 : `vehicle_accidents.id` est un bigint auto-incrément
 * (migration 2026_04_26_200010), donc `accident_id` ne peut pas être un uuid.
 * On garde l'UUID sur `id` (cohérent avec contract_history) mais on utilise
 * unsignedBigInteger pour la clé étrangère.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('accident_history')) {
            return;
        }

        Schema::create('accident_history', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->unsignedBigInteger('accident_id')->index();
            $table->string('from_status', 30)->nullable();
            $table->string('to_status', 30);
            $table->timestamp('at');
            $table->char('actor_id', 36)->nullable()->index();
            $table->string('note', 500)->nullable();
            $table->timestamps();

            $table->index(['accident_id', 'at']);
            $table->foreign('accident_id')->references('id')->on('vehicle_accidents')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('accident_history');
    }
};
