<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Décision 0069 : verre en cours et résultats montrés, choisis par l'hôte. Colonnes ajoutées seulement. */
return new class extends Migration
{
    public function up(): void
    {
        // Verre en cours : le dernier choisi. Suit la bouteille si l'ordre change.
        Schema::table('tasting_event_bottles', fn (Blueprint $table) => $table->timestamp('current_at')->nullable()->after('revealed_at'));
        // Null : résultats montrés aux invités à la fin, comme jusqu'ici.
        Schema::table('tasting_events', fn (Blueprint $table) => $table->boolean('results_shown')->nullable()->after('access_closed_at'));
    }

    public function down(): void
    {
        Schema::table('tasting_events', fn (Blueprint $table) => $table->dropColumn('results_shown'));
        Schema::table('tasting_event_bottles', fn (Blueprint $table) => $table->dropColumn('current_at'));
    }
};
