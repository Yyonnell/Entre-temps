<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Inscription immédiate et profil actif par défaut (décision 0061). Migration additive : les colonnes de
 * l'inscription en attente (`guest_login_links`) restent, sans être lues.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('guests', function (Blueprint $table) {
            // Adresse prouvée par l'ouverture d'un lien reçu par e-mail ; nulle après une inscription directe.
            $table->timestamp('email_verified_at')->nullable()->after('email');
        });
        // Jusqu'ici, un carnet n'existait qu'après l'ouverture d'un lien : ces adresses sont prouvées.
        DB::table('guests')->update(['email_verified_at' => DB::raw('COALESCE(created_at, CURRENT_TIMESTAMP)')]);

        Schema::table('guest_profiles', function (Blueprint $table) {
            // Visible des hôtes. Les profils déjà activés l'étaient en connaissance de cause.
            $table->boolean('shared')->default(true)->after('enabled');
        });
    }

    public function down(): void
    {
        Schema::table('guest_profiles', fn (Blueprint $table) => $table->dropColumn('shared'));
        Schema::table('guests', fn (Blueprint $table) => $table->dropColumn('email_verified_at'));
    }
};
