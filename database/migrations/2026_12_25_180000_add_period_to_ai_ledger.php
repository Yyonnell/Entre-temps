<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Période de rattachement de chaque écriture du registre des coûts IA (préparation du moteur réel,
 * points reportés de la décision 0017) : une libération ou un coût réel saisi le mois suivant
 * s'impute au mois de la réservation, jamais au mois courant. Migration additive.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ai_ledger', function (Blueprint $table) {
            $table->date('period')->nullable()->after('amount_chf')->index();
        });
        // Écritures existantes : mois de leur date (libérations et coûts réels sont ensuite rattachés
        // à leur réservation par la migration suivante).
        foreach (DB::table('ai_ledger')->select('id', 'created_at')->orderBy('id')->get() as $row) {
            DB::table('ai_ledger')->where('id', $row->id)->update(['period' => date('Y-m-01', strtotime((string) $row->created_at))]);
        }
    }

    public function down(): void
    {
        Schema::table('ai_ledger', function (Blueprint $table) {
            $table->dropColumn('period');
        });
    }
};
