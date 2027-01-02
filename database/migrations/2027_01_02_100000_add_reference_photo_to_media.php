<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Photo publiée par le producteur ou une source citée (décision 0105) : gardée en privé à côté de l'original. Additive. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('media', fn (Blueprint $t) => $t->enum('kind', ['original', 'harmonized', 'label', 'back_label', 'reference'])->change());
    }

    public function down(): void
    {
        DB::table('media')->where('kind', 'reference')->delete();
        Schema::table('media', fn (Blueprint $t) => $t->enum('kind', ['original', 'harmonized', 'label', 'back_label'])->change());
    }
};
