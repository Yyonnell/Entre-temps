<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Identité invitée pour Mon carnet (lot 3b, décision 0020), distincte de l'accès à la carte.
 * - Un invité n'existe qu'après avoir ouvert un lien reçu par e-mail (adresse vérifiée).
 * - Liens et sessions : seules leurs empreintes SHA-256 sont stockées.
 * - Clés d'accès des invités : table séparée de celle de l'administrateur.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('guests', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->string('email', 254)->unique();
            $table->timestamp('last_login_at')->nullable();
            $table->timestamps();
        });

        Schema::create('guest_login_links', function (Blueprint $table) {
            $table->id();
            $table->string('email', 254)->index();
            $table->char('token_hash', 64)->unique();
            $table->timestamp('expires_at')->index();
            $table->timestamp('used_at')->nullable();
            $table->timestamps();
        });

        Schema::create('guest_sessions', function (Blueprint $table) {
            $table->id();
            $table->char('session_hash', 64)->unique();
            $table->foreignId('guest_id')->constrained()->cascadeOnDelete();
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamp('expires_at')->index();
            $table->timestamps();
        });

        Schema::create('guest_passkeys', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('guest_id')->constrained()->cascadeOnDelete();
            $table->string('name', 60);
            $table->string('credential_id', 1024);
            $table->char('credential_hash', 64)->unique();
            $table->json('credential');
            $table->timestamp('last_used_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('guest_passkeys');
        Schema::dropIfExists('guest_sessions');
        Schema::dropIfExists('guest_login_links');
        Schema::dropIfExists('guests');
    }
};
