<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Profil gustatif facultatif de l'invité (lot 3d, décision 0022). Le profil lui-même est recalculé à
 * chaque lecture à partir de Mon carnet ; seuls l'activation et les corrections de l'invité sont gardées
 * (ses notes d'origine ne sont jamais modifiées).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('guest_profiles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('guest_id')->unique()->constrained()->cascadeOnDelete();
            $table->boolean('enabled')->default(false);
            $table->json('corrections')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('guest_profiles');
    }
};
