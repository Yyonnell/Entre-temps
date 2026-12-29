<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Évaluations commencées et non enregistrées d'un hôte (décision 0073) : privées, chiffrées, jamais une évaluation. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('rating_drafts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('bottle_id')->constrained()->cascadeOnDelete();
            // 0 : nouvelle évaluation ; sinon l'évaluation en cours de modification (une clé unique ignore les NULL).
            $table->unsignedBigInteger('rating_id')->default(0);
            $table->text('payload');
            $table->timestamps();
            $table->unique(['user_id', 'bottle_id', 'rating_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('rating_drafts');
    }
};
