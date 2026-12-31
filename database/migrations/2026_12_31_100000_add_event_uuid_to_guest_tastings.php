<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Ramsey\Uuid\Uuid;

/**
 * Soirée d'origine d'une entrée du carnet (décision 0089) : regroupée par ce repère stable, jamais par son titre ni sa date.
 * Les entrées existantes sont retrouvées par la clé de leur verre ; une soirée déjà effacée reste sans repère.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('guest_tastings', fn (Blueprint $table) => $table->uuid('event_uuid')->nullable()->after('event_glass'));

        $glasses = DB::table('tasting_event_bottles')->join('tasting_events', 'tasting_events.id', '=', 'tasting_event_bottles.tasting_event_id')
            ->orderBy('tasting_event_bottles.id')->get(['tasting_event_bottles.id', 'tasting_events.uuid']);
        foreach ($glasses as $g) {
            DB::table('guest_tastings')->where('event_glass', Uuid::uuid5(Uuid::NAMESPACE_URL, "degustation-organisee/{$g->uuid}/{$g->id}")->toString())
                ->update(['event_uuid' => $g->uuid]);
        }
    }

    public function down(): void
    {
        Schema::table('guest_tastings', fn (Blueprint $table) => $table->dropColumn('event_uuid'));
    }
};
