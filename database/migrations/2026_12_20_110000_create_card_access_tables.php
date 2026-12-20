<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Accès invités à la carte : un lien stable (imprimable en QR) et les sessions
 * ouvertes à partir de ce lien. Révoquer le lien invalide toutes ses sessions.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('card_access_links', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->string('label', 120);
            // Empreinte SHA-256 du jeton : seule valeur utilisée pour la recherche.
            $table->char('token_hash', 64)->unique();
            // Jeton chiffré (APP_KEY) pour pouvoir réafficher et réimprimer le QR.
            $table->text('token_encrypted');
            $table->timestamp('revoked_at')->nullable()->index();
            $table->foreignId('replaced_by_id')->nullable()->constrained('card_access_links')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('card_sessions', function (Blueprint $table) {
            $table->id();
            $table->char('session_hash', 64)->unique();
            $table->foreignId('card_access_link_id')->constrained()->cascadeOnDelete();
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamp('expires_at')->index();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('card_sessions');
        Schema::dropIfExists('card_access_links');
    }
};
