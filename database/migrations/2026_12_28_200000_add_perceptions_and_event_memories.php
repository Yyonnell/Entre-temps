<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Historique des dégustations organisées et échelles aromatiques communes (décision 0067). Migration additive : les
 * lignes existantes restent sans intensité perçue ni origine.
 */
return new class extends Migration
{
    /** Tables d'appréciations, invités et hôtes : même forme partout, {axe: 0 à 5} ; axe non renseigné = absent. */
    private const RATINGS = ['guest_tastings', 'anonymous_reviews', 'tasting_event_ratings', 'tasting_event_device_ratings', 'owner_ratings'];

    public function up(): void
    {
        foreach (self::RATINGS as $name) {
            Schema::table($name, fn (Blueprint $table) => $table->json('perceptions')->nullable()->after('comment'));
        }
        foreach (['tasting_event_ratings', 'tasting_event_device_ratings'] as $name) {
            // Verre non goûté, ou souvenir supprimé par l'invité : il n'entre pas (ou plus) dans son carnet.
            Schema::table($name, fn (Blueprint $table) => $table->boolean('kept_out')->default(false));
        }
        Schema::table('tasting_event_participants', function (Blueprint $table) {
            // Venu pendant la dégustation, et carnet déjà complété à la fin (une seule fois).
            $table->timestamp('present_at')->nullable();
            $table->timestamp('noted_at')->nullable();
        });
        Schema::table('guest_tastings', function (Blueprint $table) {
            // Verre d'une dégustation organisée : empreinte stable, sans clé étrangère, avec le titre figé de la soirée.
            $table->uuid('event_glass')->nullable();
            $table->string('event_title', 120)->nullable();
            // Avis ajouté après coup : sa date, distincte du jour dégusté ; clé de l'envoi qui a complété l'entrée.
            $table->timestamp('reviewed_at')->nullable();
            $table->uuid('completion_key')->nullable();
            // « Autre dégustation », voulue distincte : jamais reprise par une soirée du même jour.
            $table->boolean('separate')->default(false);
            $table->unique(['guest_id', 'event_glass']);
        });
    }

    public function down(): void
    {
        Schema::table('guest_tastings', function (Blueprint $table) {
            // La clé étrangère garde son index habituel (guest_id, tasted_on).
            $table->dropUnique(['guest_id', 'event_glass']);
            $table->dropColumn(['event_glass', 'event_title', 'reviewed_at', 'completion_key', 'separate']);
        });
        Schema::table('tasting_event_participants', fn (Blueprint $table) => $table->dropColumn(['present_at', 'noted_at']));
        foreach (['tasting_event_ratings', 'tasting_event_device_ratings'] as $name) {
            Schema::table($name, fn (Blueprint $table) => $table->dropColumn('kept_out'));
        }
        foreach (self::RATINGS as $name) {
            Schema::table($name, fn (Blueprint $table) => $table->dropColumn('perceptions'));
        }
    }
};
