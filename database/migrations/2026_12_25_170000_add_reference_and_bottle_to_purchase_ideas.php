<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Liste d'envies (lot 4c, décision 0026) : lien de référence saisi par Lionel (jamais consulté par
 * l'application) et fiche de collection créée à partir de l'envie.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('purchase_ideas', function (Blueprint $table) {
            $table->string('reference_url', 500)->nullable()->after('note');
            $table->foreignId('bottle_id')->nullable()->after('status')->constrained('bottles')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('purchase_ideas', function (Blueprint $table) {
            $table->dropConstrainedForeignId('bottle_id');
            $table->dropColumn('reference_url');
        });
    }
};
