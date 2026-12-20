<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Historique des passages Disponible ⇄ Terminée et des suppressions définitives.
 * Migration additive. L'historique survit à la suppression de la référence
 * (bottle_id mis à null, uuid et nom conservés).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bottle_archive_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('bottle_id')->nullable()->constrained()->nullOnDelete();
            $table->uuid('bottle_uuid')->index();
            $table->string('bottle_name', 200);
            $table->enum('action', ['archived', 'restored', 'undone', 'deleted']);
            $table->timestamp('created_at')->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bottle_archive_events');
    }
};
