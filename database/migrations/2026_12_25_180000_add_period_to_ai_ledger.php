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
        // Écritures existantes : mois de leur réservation (ou, à défaut, de leur date).
        foreach (DB::table('ai_ledger')->select('id', 'job_uuid', 'created_at')->orderBy('id')->get() as $row) {
            $reservedAt = DB::table('ai_ledger')->where('job_uuid', $row->job_uuid)->where('entry', 'reservation')->min('created_at') ?? $row->created_at;
            DB::table('ai_ledger')->where('id', $row->id)->update(['period' => date('Y-m-01', strtotime((string) $reservedAt))]);
        }
    }

    public function down(): void
    {
        Schema::table('ai_ledger', function (Blueprint $table) {
            $table->dropColumn('period');
        });
    }
};
