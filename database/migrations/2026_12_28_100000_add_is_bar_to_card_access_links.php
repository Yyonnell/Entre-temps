<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * QR du bar désigné explicitement (décision 0055) : seul ce lien s'affiche sans confirmation récente. Aucun lien
 * existant n'est désigné d'office, même d'après son nom. Migration additive.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('card_access_links', fn (Blueprint $table) => $table->boolean('is_bar')->default(false));
    }

    public function down(): void
    {
        Schema::table('card_access_links', fn (Blueprint $table) => $table->dropColumn('is_bar'));
    }
};
