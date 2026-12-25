<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Mot de passe des invités de Mon carnet (lot 3f, décision 0025). Table distincte de `guests` :
 * jamais exportée, vidée à la restauration (l'invité en choisit un nouveau par lien e-mail).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('guest_credentials', function (Blueprint $table) {
            $table->id();
            $table->foreignId('guest_id')->unique()->constrained('guests')->cascadeOnDelete();
            $table->string('password');
            $table->timestamps();
        });

        Schema::table('guest_sessions', function (Blueprint $table) {
            // Fenêtre ouverte par un lien e-mail : choix ou remplacement du mot de passe sans l'ancien.
            $table->timestamp('password_until')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('guest_sessions', fn (Blueprint $table) => $table->dropColumn('password_until'));
        Schema::dropIfExists('guest_credentials');
    }
};
