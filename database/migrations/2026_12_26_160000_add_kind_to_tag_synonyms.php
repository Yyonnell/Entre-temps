<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lot 6d (CDC v0.17 §3.1) : un équivalent de mot-clé est soit un vrai synonyme (élargit la recherche),
 * soit une association aromatique (sert aux suggestions seulement). Migration additive : les lignes
 * existantes restent des synonymes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tag_synonyms', function (Blueprint $table) {
            $table->string('kind', 12)->default('synonym')->after('term');
        });
    }

    public function down(): void
    {
        Schema::table('tag_synonyms', function (Blueprint $table) {
            $table->dropColumn('kind');
        });
    }
};
