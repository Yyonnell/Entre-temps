<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Invités sans compte (mandat du 28.12, décision 0056) : inscription confirmée par l'e-mail de bienvenue et avis
 * anonymes. Migration additive.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('guests', function (Blueprint $table) {
            $table->string('first_name', 60)->nullable();
        });

        Schema::table('guest_login_links', function (Blueprint $table) {
            // Inscription en attente de confirmation : effacée avec le lien (purge quotidienne).
            $table->string('first_name', 60)->nullable();
            $table->string('password')->nullable();
            $table->char('card_session_hash', 64)->nullable();
        });

        Schema::create('anonymous_reviews', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('bottle_id')->nullable()->constrained()->nullOnDelete();
            $table->string('bottle_name', 200);
            $table->date('tasted_on');
            $table->unsignedTinyInteger('rating')->nullable();
            $table->text('comment')->nullable();
            $table->json('flavors')->nullable();
            // Clé de l'appareil (envoi répété sans doublon) et empreinte du secret qui permet de modifier ou retirer l'avis.
            $table->uuid('client_key')->unique();
            $table->char('secret_hash', 64);
            $table->timestamps();
            $table->index('tasted_on');
        });

        Schema::table('guest_tastings', function (Blueprint $table) {
            // Dégustation déjà transmise anonymement : jamais montrée aux hôtes avec l'identité de l'invité.
            $table->boolean('shared_anonymously')->default(false);
            $table->foreignId('anonymous_review_id')->nullable()->unique()->constrained('anonymous_reviews')->nullOnDelete();
            // Souvenir gardé sur l'appareil avant l'inscription : visible de l'invité seul.
            $table->boolean('is_private')->default(false);
        });

        Schema::table('guest_favorites', function (Blueprint $table) {
            $table->boolean('is_private')->default(false);
            // Identifiant connu de l'appareil : rattachement répété sans doublon, même pour une bouteille sortie de la carte.
            $table->uuid('client_key')->nullable();
            $table->unique(['guest_id', 'client_key']);
        });
    }

    public function down(): void
    {
        Schema::table('guest_favorites', function (Blueprint $table) {
            $table->dropUnique(['guest_id', 'client_key']);
            $table->dropColumn(['is_private', 'client_key']);
        });
        Schema::table('guest_tastings', function (Blueprint $table) {
            $table->dropConstrainedForeignId('anonymous_review_id');
            $table->dropColumn(['shared_anonymously', 'is_private']);
        });
        Schema::dropIfExists('anonymous_reviews');
        Schema::table('guest_login_links', fn (Blueprint $table) => $table->dropColumn(['first_name', 'password', 'card_session_hash']));
        Schema::table('guests', fn (Blueprint $table) => $table->dropColumn('first_name'));
    }
};
