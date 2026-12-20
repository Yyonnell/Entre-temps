<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Données privées de Lionel. Jamais lues par les contrôleurs de la carte, sauf
 * la note et le commentaire, et uniquement si les réglages globaux l'autorisent.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('acquisitions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('bottle_id')->constrained()->cascadeOnDelete();
            $table->decimal('price_chf', 10, 2)->nullable();
            $table->date('acquired_on')->nullable();
            $table->string('supplier', 160)->nullable();
            $table->text('comment')->nullable();
            $table->boolean('is_demo')->default(false)->index();
            $table->timestamps();
        });

        Schema::create('owner_ratings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('bottle_id')->constrained()->cascadeOnDelete();
            $table->date('rated_on');
            $table->unsignedTinyInteger('score_100')->nullable();
            $table->json('detail_20')->nullable();
            $table->unsignedTinyInteger('value_for_money')->nullable();
            $table->text('comment')->nullable();
            $table->boolean('is_demo')->default(false)->index();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('owner_ratings');
        Schema::dropIfExists('acquisitions');
    }
};
