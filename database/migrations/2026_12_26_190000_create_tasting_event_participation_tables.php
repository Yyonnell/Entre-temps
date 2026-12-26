<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lot 6e-2 (CDC v0.17 §6) : participation des invités identifiés (Mon carnet) à une dégustation
 * organisée. Le lien de participation n'est conservé que par l'empreinte de son jeton, dans une
 * table jamais exportée. Les appréciations des invités restent distinctes des évaluations de Lionel.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tasting_events', function (Blueprint $table) {
            // Les bouteilles de l'événement sortent des suggestions faites aux invités pendant qu'il est en cours.
            $table->boolean('exclude_from_suggestions')->default(true)->after('notes');
        });

        Schema::create('tasting_event_links', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tasting_event_id')->constrained()->cascadeOnDelete();
            $table->string('token_hash', 64)->unique();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();
        });

        Schema::create('tasting_event_participants', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tasting_event_id')->constrained()->cascadeOnDelete();
            $table->foreignId('guest_id')->constrained()->cascadeOnDelete();
            $table->timestamp('joined_at');
            $table->unique(['tasting_event_id', 'guest_id']);
        });

        Schema::create('tasting_event_ratings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tasting_event_bottle_id')->constrained()->cascadeOnDelete();
            $table->foreignId('guest_id')->constrained()->cascadeOnDelete();
            $table->unsignedTinyInteger('rating')->nullable();
            $table->text('comment')->nullable();
            // Rattachement explicite au carnet de l'invité (une dégustation créée à sa demande).
            $table->foreignId('guest_tasting_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();
            $table->unique(['tasting_event_bottle_id', 'guest_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tasting_event_ratings');
        Schema::dropIfExists('tasting_event_participants');
        Schema::dropIfExists('tasting_event_links');
        Schema::table('tasting_events', fn (Blueprint $table) => $table->dropColumn('exclude_from_suggestions'));
    }
};
