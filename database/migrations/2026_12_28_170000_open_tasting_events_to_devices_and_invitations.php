<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Dégustation par un seul scan (décision 0062) : participation d'un appareil sans compte, dans ses propres tables ;
 * personnes choisies par l'hôte ; accès révocable pour tous ou par personne. Migration additive : les tables des
 * participants et des appréciations de comptes gardent toutes leurs contraintes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tasting_events', function (Blueprint $table) {
            // Accès coupé pour tous les participants, réversible ; l'historique reste.
            $table->timestamp('access_closed_at')->nullable()->after('exclude_from_suggestions');
        });

        Schema::table('tasting_event_participants', function (Blueprint $table) {
            // Invitation de l'hôte pas encore ouverte : `joined_at` porte alors la date de l'invitation.
            $table->boolean('pending')->default(false);
            $table->timestamp('revoked_at')->nullable();
        });

        // Participation d'un appareil, sans compte : seulement un prénom facultatif, jamais reliée à un invité.
        Schema::create('tasting_event_devices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tasting_event_id')->constrained()->cascadeOnDelete();
            $table->string('display_name', 60)->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();
        });

        Schema::create('tasting_event_device_ratings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tasting_event_bottle_id')->constrained()->cascadeOnDelete();
            $table->foreignId('device_id')->constrained('tasting_event_devices')->cascadeOnDelete();
            $table->unsignedTinyInteger('rating')->nullable();
            $table->text('comment')->nullable();
            $table->timestamps();
            $table->unique(['tasting_event_bottle_id', 'device_id'], 'event_device_ratings_bottle_device_unique');
        });

        // Cookies admis à un événement : seule leur empreinte est gardée ; table jamais exportée.
        Schema::create('tasting_event_sessions', function (Blueprint $table) {
            $table->id();
            $table->string('session_hash', 64);
            $table->foreignId('device_id')->nullable()->constrained('tasting_event_devices')->cascadeOnDelete();
            $table->foreignId('participant_id')->nullable()->constrained('tasting_event_participants')->cascadeOnDelete();
            $table->timestamp('expires_at');
            $table->timestamps();
            $table->unique(['session_hash', 'device_id']);
            $table->unique(['session_hash', 'participant_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tasting_event_sessions');
        Schema::dropIfExists('tasting_event_device_ratings');
        Schema::dropIfExists('tasting_event_devices');
        Schema::table('tasting_event_participants', fn (Blueprint $table) => $table->dropColumn(['pending', 'revoked_at']));
        Schema::table('tasting_events', fn (Blueprint $table) => $table->dropColumn('access_closed_at'));
    }
};
