<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lot 2a : socle de la saisie assistée (décision 0017). Migration additive.
 * - ai_jobs : demandes d'analyse d'une bouteille (file, statut, tentatives, coûts estimé et réel) ;
 * - ai_proposals : valeurs proposées champ par champ, avec source et confiance, jamais appliquées sans Lionel ;
 * - ai_tokens : jeton de la tâche externe (haché), à portée « propositions » seulement.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_jobs', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('bottle_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 30);
            $table->string('status', 20)->default('en_attente')->index();
            $table->string('provider', 30);
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->decimal('estimated_cost_chf', 8, 4)->default(0);
            $table->decimal('actual_cost_chf', 8, 4)->nullable();
            $table->string('error', 500)->nullable();
            $table->timestamp('dispatched_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
            $table->index(['bottle_id', 'kind', 'status']);
        });

        Schema::create('ai_proposals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ai_job_id')->constrained()->cascadeOnDelete();
            $table->foreignId('bottle_id')->constrained()->cascadeOnDelete();
            $table->string('field', 40);
            $table->json('value');
            $table->string('source_label', 200);
            $table->string('source_url', 500)->nullable();
            $table->decimal('confidence', 3, 2);
            $table->boolean('is_estimate')->default(true);
            $table->string('status', 20)->default('proposee');
            $table->timestamps();
            $table->unique(['ai_job_id', 'field']);
        });

        Schema::create('ai_tokens', function (Blueprint $table) {
            $table->id();
            $table->string('name', 80);
            $table->char('token_hash', 64)->unique();
            $table->timestamp('last_used_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_tokens');
        Schema::dropIfExists('ai_proposals');
        Schema::dropIfExists('ai_jobs');
    }
};
