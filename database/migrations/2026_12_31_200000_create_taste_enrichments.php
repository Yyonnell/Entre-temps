<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Analyse de Charles gardée dans le profil gustatif (décision 0096), à côté des déductions, jamais à leur place. Migration
 * ADDITIVE. Elle appartient à un invité ou à un hôte, et disparaît avec lui. `analysed_at` : évaluation déjà comprise dans une
 * analyse demandée par l'invité ; seule une évaluation nouvelle en permet une autre.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('taste_enrichments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('guest_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('host_id')->nullable()->constrained('hosts')->cascadeOnDelete();
            // Profil analysé : « global », « whisky » ou « whisky/islay ».
            $table->string('scope', 120);
            $table->json('data');
            // Avis sur lesquels elle repose : retirés ou inversés, elle n'est plus justifiée.
            $table->json('proofs');
            $table->timestamps();
            $table->unique(['guest_id', 'scope']);
            $table->unique(['host_id', 'scope']);
        });
        Schema::table('guest_tastings', fn (Blueprint $table) => $table->timestamp('analysed_at')->nullable());
    }

    public function down(): void
    {
        Schema::table('guest_tastings', fn (Blueprint $table) => $table->dropColumn('analysed_at'));
        Schema::dropIfExists('taste_enrichments');
    }
};
