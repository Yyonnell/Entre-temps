<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Clés d'accès (passkeys WebAuthn) de l'administrateur. Migration additive.
 * Le serveur ne conserve que l'identifiant de la clé et sa clé publique
 * (`credential`), jamais de donnée biométrique : celle-ci reste dans l'appareil.
 * Les passkeys des invités (lot 3) auront leur propre table, distincte.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('passkeys', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('name');
            $table->string('credential_id')->unique();
            $table->json('credential');
            $table->timestamp('last_used_at')->nullable();
            $table->timestamps();

            $table->index('user_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('passkeys');
    }
};
