<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Coût mesuré d'un appel (décision 0070) : indicatif, à côté de la réservation qu'il n'abaisse jamais.
 * Migration additive.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ai_ledger', function (Blueprint $table) {
            $table->decimal('measured_chf', 8, 4)->nullable()->after('amount_chf');
        });
    }

    public function down(): void
    {
        Schema::table('ai_ledger', function (Blueprint $table) {
            $table->dropColumn('measured_chf');
        });
    }
};
