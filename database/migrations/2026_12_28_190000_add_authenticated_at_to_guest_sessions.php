<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Dernière preuve du mot de passe sur cette connexion (décision 0066) : elle dispense de le ressaisir peu après. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('guest_sessions', function (Blueprint $table) {
            $table->timestamp('authenticated_at')->nullable()->after('password_until');
        });
    }

    public function down(): void
    {
        Schema::table('guest_sessions', function (Blueprint $table) {
            $table->dropColumn('authenticated_at');
        });
    }
};
