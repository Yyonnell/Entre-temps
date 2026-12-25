<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Liste d'envies de Lionel (lot 4b, décision 0024) : bouteilles envisagées, avec l'analyse locale conservée
 * telle qu'elle a été faite (datée) et les critères saisis pour la refaire. Strictement privé.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('purchase_ideas', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->string('name', 200);
            $table->json('criteria');
            $table->json('analysis');
            $table->timestamp('analysed_at');
            $table->text('note')->nullable();
            $table->enum('status', ['envie', 'achetee', 'abandonnee'])->default('envie');
            $table->timestamps();
            $table->index(['status', 'updated_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('purchase_ideas');
    }
};
