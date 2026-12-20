<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Mission 1b-A : modèle de fiche complet, aligné sur le format d'import ETIF.
 * Migration ADDITIVE uniquement (nouvelles colonnes nullables, nouvelles tables).
 * Tout champ ajouté est privé tant que PublicBottleResource ne l'expose pas
 * explicitement (avec un test).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bottles', function (Blueprint $table) {
            $table->foreignId('subcategory_id')->nullable()->after('category_id')->constrained('categories')->nullOnDelete();
            $table->char('country_code', 2)->nullable()->after('country');
            $table->enum('bottler_type', ['official', 'independent', 'unknown'])->nullable()->after('bottler');
            $table->unsignedSmallInteger('bottled_year')->nullable()->after('vintage');
            $table->string('story_title', 160)->nullable()->after('story_text');
            // Caractéristiques propres au type (botaniques du gin, agave, tourbe…),
            // décrites et filtrées par App\Support\CategoryFields.
            $table->json('type_details')->nullable()->after('finish');
        });

        // Niveau de confiance d'un axe (la certitude existe déjà). 0 = absent, null = inconnu.
        Schema::table('bottle_axis_values', function (Blueprint $table) {
            $table->enum('confidence', ['high', 'medium', 'low'])->nullable()->after('certainty');
        });

        // Un descripteur peut être rattaché à une famille aromatique (signature).
        Schema::table('tags', function (Blueprint $table) {
            $table->foreignId('aroma_family_id')->nullable()->after('label')->constrained()->nullOnDelete();
        });

        Schema::table('media', function (Blueprint $table) {
            $table->boolean('is_primary')->default(false)->after('guest_visible');
            $table->enum('origin', ['owner_photo', 'external', 'derived'])->nullable()->after('is_primary');
            // Image publiable (kind = harmonized) : comment elle a été obtenue.
            $table->enum('processing_method', ['segmentation_composite', 'generative_edit', 'manual_retouch', 'none'])->nullable()->after('origin');
            $table->foreignId('derived_from_id')->nullable()->after('processing_method')->constrained('media')->nullOnDelete();
            $table->string('rights_holder', 160)->nullable()->after('derived_from_id');
            $table->string('rights_license', 120)->nullable()->after('rights_holder');
        });

        Schema::table('acquisitions', function (Blueprint $table) {
            $table->enum('acquired_on_precision', ['day', 'month', 'year'])->nullable()->after('acquired_on');
        });

        Schema::create('sources', function (Blueprint $table) {
            $table->id();
            $table->foreignId('bottle_id')->constrained()->cascadeOnDelete();
            $table->enum('type', ['official', 'specialist', 'merchant', 'database', 'label', 'owner', 'other']);
            $table->string('title', 200);
            $table->string('url', 2048)->nullable();
            $table->string('publisher', 160)->nullable();
            $table->string('language', 8)->nullable();
            $table->date('retrieved_at')->nullable();
            $table->string('excerpt', 300)->nullable();
            // Remarque interne : jamais publiée.
            $table->text('notes')->nullable();
            $table->boolean('is_demo')->default(false)->index();
            $table->timestamps();
        });

        // Origine et fiabilité champ par champ (ex. `identity.abv`, `tasting.nose`, `axes.fume`).
        Schema::create('field_provenance', function (Blueprint $table) {
            $table->id();
            $table->foreignId('bottle_id')->constrained()->cascadeOnDelete();
            $table->string('field', 60);
            $table->enum('certainty', ['unknown', 'estimated', 'sourced', 'verified_by_owner'])->default('unknown');
            $table->enum('confidence', ['high', 'medium', 'low'])->nullable();
            $table->string('note', 300)->nullable();
            $table->timestamps();
            $table->unique(['bottle_id', 'field']);
        });

        Schema::create('field_provenance_source', function (Blueprint $table) {
            $table->foreignId('field_provenance_id')->constrained('field_provenance')->cascadeOnDelete();
            $table->foreignId('source_id')->constrained()->cascadeOnDelete();
            $table->primary(['field_provenance_id', 'source_id']);
        });

        Schema::create('external_ratings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('bottle_id')->constrained()->cascadeOnDelete();
            $table->decimal('score', 5, 1);
            $table->decimal('scale_max', 5, 1);
            $table->string('reviewer', 120)->nullable();
            $table->string('publication', 160)->nullable();
            $table->date('rated_on')->nullable();
            $table->foreignId('source_id')->nullable()->constrained()->nullOnDelete();
            $table->boolean('is_demo')->default(false)->index();
            $table->timestamps();
        });

        // Données privées de Lionel par référence (favori, intention de racheter, notes).
        Schema::create('owner_bottle_notes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('bottle_id')->unique()->constrained()->cascadeOnDelete();
            $table->boolean('favorite')->default(false);
            $table->enum('repurchase_intent', ['yes', 'maybe', 'no'])->nullable();
            $table->text('notes')->nullable();
            $table->boolean('is_demo')->default(false)->index();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('owner_bottle_notes');
        Schema::dropIfExists('external_ratings');
        Schema::dropIfExists('field_provenance_source');
        Schema::dropIfExists('field_provenance');
        Schema::dropIfExists('sources');
        Schema::table('acquisitions', fn (Blueprint $t) => $t->dropColumn('acquired_on_precision'));
        Schema::table('media', function (Blueprint $t) {
            $t->dropConstrainedForeignId('derived_from_id');
            $t->dropColumn(['is_primary', 'origin', 'processing_method', 'rights_holder', 'rights_license']);
        });
        Schema::table('tags', fn (Blueprint $t) => $t->dropConstrainedForeignId('aroma_family_id'));
        Schema::table('bottle_axis_values', fn (Blueprint $t) => $t->dropColumn('confidence'));
        Schema::table('bottles', function (Blueprint $t) {
            $t->dropConstrainedForeignId('subcategory_id');
            $t->dropColumn(['country_code', 'bottler_type', 'bottled_year', 'story_title', 'type_details']);
        });
    }
};
