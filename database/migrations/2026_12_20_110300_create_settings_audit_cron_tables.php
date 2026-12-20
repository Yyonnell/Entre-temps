<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('settings', function (Blueprint $table) {
            $table->string('key', 80)->primary();
            $table->json('value');
            $table->timestamps();
        });

        // Notes et commentaires de Lionel masqués par défaut (CDC §2).
        DB::table('settings')->insert([
            ['key' => 'show_owner_scores', 'value' => 'false', 'created_at' => now(), 'updated_at' => now()],
            ['key' => 'show_owner_comments', 'value' => 'false', 'created_at' => now(), 'updated_at' => now()],
        ]);

        Schema::create('audit_log', function (Blueprint $table) {
            $table->id();
            $table->string('action', 80)->index();
            $table->string('target_type', 80)->nullable();
            $table->string('target_id', 64)->nullable();
            $table->timestamp('created_at')->useCurrent();
        });

        Schema::create('cron_probe_runs', function (Blueprint $table) {
            $table->id();
            $table->timestamp('started_at');
            $table->unsignedInteger('duration_ms');
            $table->string('max_execution_time', 20)->nullable();
            $table->string('memory_limit', 20)->nullable();
            $table->string('php_version', 20);
            $table->string('result', 40);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cron_probe_runs');
        Schema::dropIfExists('audit_log');
        Schema::dropIfExists('settings');
    }
};
