<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lot 6e-1 (CDC v0.17 §6) : dégustations organisées, côté gestion. Un événement a sa sélection
 * ordonnée de bouteilles et un mode (classique, à l'aveugle, à révélation progressive). Le nom de
 * chaque bouteille est figé dans l'événement : une bouteille terminée ou supprimée ne casse pas
 * l'historique.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tasting_events', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->string('title', 120);
            $table->date('held_on')->nullable();
            $table->string('theme', 300)->nullable();
            $table->string('level', 20)->nullable();
            $table->string('mode', 20)->default('classique');
            $table->string('status', 20)->default('brouillon')->index();
            $table->text('notes')->nullable();
            $table->timestamps();
        });

        Schema::create('tasting_event_bottles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tasting_event_id')->constrained()->cascadeOnDelete();
            $table->foreignId('bottle_id')->nullable()->constrained()->nullOnDelete();
            $table->string('bottle_name', 200);
            $table->unsignedSmallInteger('position');
            $table->timestamp('revealed_at')->nullable();
            $table->unique(['tasting_event_id', 'bottle_id']);
            $table->index(['tasting_event_id', 'position']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tasting_event_bottles');
        Schema::dropIfExists('tasting_events');
    }
};
