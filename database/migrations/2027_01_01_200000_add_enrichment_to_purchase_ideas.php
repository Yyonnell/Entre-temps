<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Envie enrichie et photo privée (décision 0098). Additive, nullable. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('purchase_ideas', function (Blueprint $table) {
            $table->json('enrichment')->nullable()->after('analysed_at');
            $table->timestamp('enriched_at')->nullable()->after('enrichment');
            $table->string('photo_path')->nullable()->after('enriched_at');
            $table->string('cutout_path')->nullable()->after('photo_path');
        });
    }

    public function down(): void
    {
        Schema::table('purchase_ideas', function (Blueprint $table) {
            $table->dropColumn(['enrichment', 'enriched_at', 'photo_path', 'cutout_path']);
        });
    }
};
