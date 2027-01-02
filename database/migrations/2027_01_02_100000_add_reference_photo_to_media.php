<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Photo publiée par le producteur ou une source citée (décision 0105), gardée en privé à côté de l'original. Une colonne
 * seulement : la ligne porte le type privé « label », que le code précédent ne montre ni ne remplace jamais.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('media', fn (Blueprint $t) => $t->boolean('is_reference')->default(false)->after('kind'));
    }

    public function down(): void
    {
        Schema::table('media', fn (Blueprint $t) => $t->dropColumn('is_reference'));
    }
};
