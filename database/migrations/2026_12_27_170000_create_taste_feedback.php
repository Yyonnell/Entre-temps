<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Mandat ergonomie du 27.12 (Mon sommelier › Mes goûts) : retour explicite de l'hôte sur une conclusion
 * de son profil (« juste » ou « à corriger »), par auteur. Migration ADDITIVE. Les évaluations
 * historiques ne sont ni modifiées ni réinterprétées ; l'énoncé jugé est gardé tel qu'il était affiché.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('taste_feedback', function (Blueprint $table) {
            $table->id();
            $table->foreignId('host_id')->constrained('hosts')->restrictOnDelete();
            // Profil jugé (« global », « whisky », « whisky/islay ») et conclusion (« axe:fume », « famille:fruite »…).
            $table->string('scope', 120);
            $table->string('conclusion', 120);
            $table->string('statement', 300);
            $table->string('verdict', 8);
            $table->text('comment')->nullable();
            $table->timestamps();
            $table->unique(['host_id', 'scope', 'conclusion']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('taste_feedback');
    }
};
