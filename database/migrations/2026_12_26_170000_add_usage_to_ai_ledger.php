<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lot 6f (CDC v0.17 §7) : chaque écriture du registre des coûts porte son usage (enrichissement,
 * Mon sommelier, invités), pour les plafonds facultatifs par usage. Migration additive : les
 * écritures existantes viennent toutes de l'enrichissement des fiches.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ai_ledger', function (Blueprint $table) {
            $table->string('usage', 20)->default('enrichissement')->after('provider')->index();
        });
    }

    public function down(): void
    {
        Schema::table('ai_ledger', function (Blueprint $table) {
            $table->dropColumn('usage');
        });
    }
};
