<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Chaque libération et chaque coût réel désigne la réservation (tentative) à laquelle il se rapporte,
 * pour le compte du jour et la période. Migration additive ; reprise des lignes existantes :
 * la n-ième libération d'une demande correspond à sa n-ième réservation, un coût réel à la dernière
 * réservation qui le précède.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ai_ledger', function (Blueprint $table) {
            $table->unsignedBigInteger('reservation_id')->nullable()->after('entry')->index();
        });
        foreach (DB::table('ai_ledger')->distinct()->pluck('job_uuid') as $uuid) {
            $rows = DB::table('ai_ledger')->where('job_uuid', $uuid)->orderBy('id')->get();
            $reservations = $rows->where('entry', 'reservation')->values();
            $released = 0;
            foreach ($rows as $row) {
                $target = match ($row->entry) {
                    'release' => $reservations[$released++] ?? null,
                    'actual' => $reservations->filter(fn ($r) => $r->id < $row->id)->last(),
                    default => null,
                };
                if ($target) {
                    DB::table('ai_ledger')->where('id', $row->id)->update(['reservation_id' => $target->id, 'period' => $target->period]);
                }
            }
        }
    }

    public function down(): void
    {
        Schema::table('ai_ledger', function (Blueprint $table) {
            $table->dropColumn('reservation_id');
        });
    }
};
