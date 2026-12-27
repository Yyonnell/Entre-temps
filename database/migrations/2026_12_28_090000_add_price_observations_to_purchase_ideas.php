<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Lot 9E (décision 0052) : prix indicatifs suisses sourcés et datés d'une envie. Additive, nullable. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('purchase_ideas', function (Blueprint $table) {
            $table->json('price_observations')->nullable()->after('reference_url');
        });
    }

    public function down(): void
    {
        Schema::table('purchase_ideas', function (Blueprint $table) {
            $table->dropColumn('price_observations');
        });
    }
};
