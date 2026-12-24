<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lot 2b : brouillons créés par photo et décisions sur les propositions. Migration additive.
 * `bottles.draft_source` est privé (jamais dans PublicBottleResource).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bottles', function (Blueprint $table) {
            $table->string('draft_source', 20)->nullable()->after('import_quality');
        });
        Schema::table('ai_proposals', function (Blueprint $table) {
            $table->timestamp('decided_at')->nullable()->after('status');
        });
    }

    public function down(): void
    {
        Schema::table('ai_proposals', fn (Blueprint $t) => $t->dropColumn('decided_at'));
        Schema::table('bottles', fn (Blueprint $t) => $t->dropColumn('draft_source'));
    }
};
