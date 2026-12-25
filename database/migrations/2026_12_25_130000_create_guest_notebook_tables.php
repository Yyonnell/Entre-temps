<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Mon carnet (lot 3c, décision 0021) : dégustations datées et favoris de chaque invité.
 * - Une dégustation est distincte des autres, même sur la même référence ; une note est facultative.
 * - `client_key` (fourni par l'appareil) évite les doublons lors de soumissions répétées.
 * - Le nom de la référence est conservé : une fiche supprimée reste lisible dans le carnet.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('guest_tastings', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('guest_id')->constrained()->cascadeOnDelete();
            $table->foreignId('bottle_id')->nullable()->constrained()->nullOnDelete();
            $table->string('bottle_name', 200);
            $table->date('tasted_on');
            $table->unsignedTinyInteger('rating')->nullable();
            $table->text('comment')->nullable();
            $table->json('flavors')->nullable();
            $table->uuid('client_key');
            $table->timestamps();
            $table->unique(['guest_id', 'client_key']);
            $table->index(['guest_id', 'tasted_on']);
        });

        Schema::create('guest_favorites', function (Blueprint $table) {
            $table->id();
            // Identifiant propre au favori : retrait possible même quand la référence a quitté la carte.
            $table->uuid('uuid')->unique();
            $table->foreignId('guest_id')->constrained()->cascadeOnDelete();
            $table->foreignId('bottle_id')->nullable()->constrained()->nullOnDelete();
            $table->string('bottle_name', 200);
            $table->timestamps();
            $table->unique(['guest_id', 'bottle_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('guest_favorites');
        Schema::dropIfExists('guest_tastings');
    }
};
