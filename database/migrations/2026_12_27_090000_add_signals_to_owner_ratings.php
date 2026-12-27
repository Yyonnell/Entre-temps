<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Évaluation rapide (mandat du 27.12, lot 7b) : appréciations positives et négatives facultatives, sous forme
 * de signaux choisis dans une liste fermée (App\Advice\TastingSignals). Additif : les évaluations existantes
 * (note sur 100, détail sur 20) ne changent pas.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('owner_ratings', function (Blueprint $table) {
            $table->json('liked_signals')->nullable()->after('value_for_money');
            $table->json('disliked_signals')->nullable()->after('liked_signals');
        });
    }

    public function down(): void
    {
        Schema::table('owner_ratings', function (Blueprint $table) {
            $table->dropColumn(['liked_signals', 'disliked_signals']);
        });
    }
};
