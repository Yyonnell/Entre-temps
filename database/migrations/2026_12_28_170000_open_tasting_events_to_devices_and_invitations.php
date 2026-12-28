<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Dégustations organisées (décision 0062) : participation par QR sans compte ni accès à la carte, invitations
 * choisies par l'hôte, accès révocable pour tous ou par personne. Migration additive.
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
            // Sans compte : aucun invité rattaché, seulement un prénom facultatif.
            $table->unsignedBigInteger('guest_id')->nullable()->change();
            $table->timestamp('joined_at')->nullable()->change();
            $table->string('display_name', 60)->nullable();
            $table->timestamp('invited_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            // Participation commencée sans compte : ses verres entrent dans le carnet comme souvenirs privés.
            $table->boolean('from_device')->default(false);
        });

        Schema::table('tasting_event_ratings', function (Blueprint $table) {
            $table->unsignedBigInteger('guest_id')->nullable()->change();
            // Renseigné pour une participation sans compte ; sinon l'appréciation appartient à l'invité.
            $table->foreignId('participant_id')->nullable()->constrained('tasting_event_participants')->cascadeOnDelete();
            $table->unique(['tasting_event_bottle_id', 'participant_id'], 'event_ratings_bottle_participant_unique');
        });

        // Appareils admis à un événement : seule l'empreinte du cookie est gardée ; table jamais exportée.
        Schema::create('tasting_event_sessions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('participant_id')->constrained('tasting_event_participants')->cascadeOnDelete();
            $table->string('session_hash', 64);
            $table->timestamp('expires_at');
            $table->timestamps();
            $table->unique(['session_hash', 'participant_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tasting_event_sessions');
        Schema::table('tasting_event_ratings', function (Blueprint $table) {
            $table->dropForeign(['participant_id']);
            $table->dropUnique('event_ratings_bottle_participant_unique');
            $table->dropColumn('participant_id');
        });
        Schema::table('tasting_event_participants', fn (Blueprint $table) => $table->dropColumn(['display_name', 'invited_at', 'revoked_at', 'from_device']));
        Schema::table('tasting_events', fn (Blueprint $table) => $table->dropColumn('access_closed_at'));
    }
};
