<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Jauges ajustables des hôtes (décision 0098) : niveau de 1 à 5 fixé à la main pour un axe, par auteur et par profil.
 * Migration ADDITIVE : les retours « juste » et « à corriger » déjà enregistrés gardent leur sens, aucun n'est converti.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('taste_feedback', function (Blueprint $table) {
            $table->unsignedTinyInteger('level')->nullable()->after('verdict');
        });
    }

    public function down(): void
    {
        Schema::table('taste_feedback', fn (Blueprint $table) => $table->dropColumn('level'));
    }
};
