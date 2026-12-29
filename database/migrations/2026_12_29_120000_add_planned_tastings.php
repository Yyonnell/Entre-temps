<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Verres notés dans Mon carnet dès le début d'une dégustation (décision 0076). Migration additive. */
return new class extends Migration
{
    public function up(): void
    {
        // Prévu dans une dégustation organisée, pas encore goûté : jamais compté comme dégusté. Les entrées existantes le sont.
        Schema::table('guest_tastings', fn (Blueprint $table) => $table->boolean('planned')->default(false));
        // Verre réellement servi, noté au moment où l'hôte y passe et gardé quel que soit l'ordre ensuite.
        Schema::table('tasting_event_bottles', fn (Blueprint $table) => $table->timestamp('served_at')->nullable());
        // Vrai si le service a été suivi jusqu'à la fin. Faux : dégustation terminée avant cette version, service inconnu.
        Schema::table('tasting_events', fn (Blueprint $table) => $table->boolean('service_tracked')->default(false));
        // Dégustation en cours pendant la mise à jour : le parcours fait jusqu'ici n'est connu que par la position.
        foreach (DB::table('tasting_events')->where('status', 'en_cours')->pluck('id') as $event) {
            $reached = DB::table('tasting_event_bottles')->where('tasting_event_id', $event)->whereNotNull('current_at')->max('position');
            $reached !== null && DB::table('tasting_event_bottles')->where('tasting_event_id', $event)->where('position', '<=', $reached)->update(['served_at' => now()]);
        }
    }

    public function down(): void
    {
        Schema::table('tasting_events', fn (Blueprint $table) => $table->dropColumn('service_tracked'));
        Schema::table('tasting_event_bottles', fn (Blueprint $table) => $table->dropColumn('served_at'));
        Schema::table('guest_tastings', fn (Blueprint $table) => $table->dropColumn('planned'));
    }
};
