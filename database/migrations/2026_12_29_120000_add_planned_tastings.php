<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Verres notés dans Mon carnet dès le début d'une dégustation (décision 0076). Migration additive. */
return new class extends Migration
{
    public function up(): void
    {
        // Prévu dans une dégustation organisée, pas encore goûté : jamais compté comme dégusté. Les entrées existantes le sont.
        Schema::table('guest_tastings', fn (Blueprint $table) => $table->boolean('planned')->default(false));
        // Verre réellement atteint quand la dégustation s'est terminée.
        Schema::table('tasting_event_bottles', fn (Blueprint $table) => $table->timestamp('served_at')->nullable());
    }

    public function down(): void
    {
        Schema::table('tasting_event_bottles', fn (Blueprint $table) => $table->dropColumn('served_at'));
        Schema::table('guest_tastings', fn (Blueprint $table) => $table->dropColumn('planned'));
    }
};
