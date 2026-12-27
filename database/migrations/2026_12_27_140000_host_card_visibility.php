<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lot 8b-2 : « L'avis des hôtes » sur la carte. Migration ADDITIVE :
 * - `hosts.card_*` : ce qu'un hôte NON propriétaire publie (notes, commentaires, favoris), privé par défaut.
 *   Le propriétaire historique garde ses réglages existants (`show_owner_scores`, `show_owner_comments`)
 *   et un nouveau réglage `show_owner_favorites`, tous faux par défaut ;
 * - `owner_ratings.hidden_from_card` : exclut une évaluation précise de la carte.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('hosts', function (Blueprint $table) {
            $table->boolean('card_scores')->default(false);
            $table->boolean('card_comments')->default(false);
            $table->boolean('card_favorites')->default(false);
        });
        Schema::table('owner_ratings', function (Blueprint $table) {
            $table->boolean('hidden_from_card')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('owner_ratings', fn (Blueprint $t) => $t->dropColumn('hidden_from_card'));
        Schema::table('hosts', fn (Blueprint $t) => $t->dropColumn(['card_scores', 'card_comments', 'card_favorites']));
    }
};
