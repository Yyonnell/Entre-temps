<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Lot 8b (mandat du 27.12) : deux hôtes, une même collection. Migration ADDITIVE (expand) :
 * - `hosts` : un hôte par compte de gestion, nom d'affichage choisi, propriétaire historique marqué ;
 * - `owner_ratings.host_id` : NULL = propriétaire historique (toutes les évaluations existantes, sans copie
 *   ni réécriture) ; renseigné pour les évaluations d'un autre hôte ;
 * - `host_bottle_notes` : favori, intention de racheter et notes personnelles d'un AUTRE hôte. Ceux du
 *   propriétaire historique restent dans `owner_bottle_notes`, sans déplacement ni perte.
 * Aucune colonne n'est supprimée ni modifiée.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('hosts', function (Blueprint $table) {
            $table->id();
            // Lien au compte de connexion. Les comptes (secrets) ne sont jamais exportés : après une restauration,
            // un lien orphelin est remis à NULL et le propriétaire historique est rattaché au premier compte.
            $table->foreignId('user_id')->nullable()->unique()->constrained('users')->nullOnDelete();
            $table->string('display_name', 60)->nullable();
            $table->boolean('is_owner')->default(false);
            $table->timestamps();
        });

        Schema::table('owner_ratings', function (Blueprint $table) {
            // Jamais nullOnDelete : la disparition d'un hôte ne doit pas transformer ses évaluations en historique principal.
            $table->foreignId('host_id')->nullable()->after('bottle_id')->constrained('hosts')->restrictOnDelete();
        });

        Schema::create('host_bottle_notes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('host_id')->constrained('hosts')->restrictOnDelete();
            $table->foreignId('bottle_id')->constrained()->cascadeOnDelete();
            $table->boolean('favorite')->default(false);
            $table->string('repurchase_intent', 8)->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
            $table->unique(['host_id', 'bottle_id']);
        });

        // Propriétaire historique : rattaché au compte existant (le plus ancien), sans nom réel dans le dépôt.
        DB::table('hosts')->insert([
            'user_id' => DB::table('users')->orderBy('id')->value('id'),
            'display_name' => null,
            'is_owner' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        Schema::table('owner_ratings', function (Blueprint $table) {
            $table->dropConstrainedForeignId('host_id');
        });
        Schema::dropIfExists('host_bottle_notes');
        Schema::dropIfExists('hosts');
    }
};
