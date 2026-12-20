<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Migration additive : contexte des événements de sécurité (connexions). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('audit_log', function (Blueprint $table) {
            $table->string('ip', 45)->nullable()->after('target_id');
            $table->string('user_agent', 255)->nullable()->after('ip');
            $table->json('context')->nullable()->after('user_agent');
        });
    }

    public function down(): void
    {
        Schema::table('audit_log', function (Blueprint $table) {
            $table->dropColumn(['ip', 'user_agent', 'context']);
        });
    }
};
