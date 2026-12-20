<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Catégorie « Vermouths et apéritifs » (revue ChatGPT du 20.12.2026 ; ETIF 1.2) :
 * ajoutée aux bases existantes, sans toucher aux autres catégories.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('categories')->where('slug', 'vermouths-et-aperitifs')->exists() || ! DB::table('categories')->exists()) {
            return; // déjà présente, ou base vide (le seeder de référence la crée)
        }
        DB::table('categories')->insert([
            'name' => 'Vermouths et apéritifs', 'slug' => 'vermouths-et-aperitifs',
            'sort_order' => (int) DB::table('categories')->whereNull('parent_id')->max('sort_order') + 1,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        // Additive : une catégorie peut déjà contenir des bouteilles ; elle n'est pas retirée.
    }
};
