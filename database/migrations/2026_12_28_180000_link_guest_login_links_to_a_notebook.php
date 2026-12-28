<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Lien envoyé par un hôte (décision 0064) : il désigne un carnet précis, même à une nouvelle adresse. Migration additive. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('guest_login_links', function (Blueprint $table) {
            $table->foreignId('guest_id')->nullable()->after('email')->constrained()->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('guest_login_links', fn (Blueprint $table) => $table->dropConstrainedForeignId('guest_id'));
    }
};
