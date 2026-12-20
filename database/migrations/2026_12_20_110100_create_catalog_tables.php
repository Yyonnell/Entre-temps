<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Catalogue : données susceptibles d'être projetées vers la carte des invités.
 * Aucun champ privé (prix, notes de Lionel) dans ces tables.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('categories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('parent_id')->nullable()->constrained('categories')->nullOnDelete();
            $table->string('name', 80);
            $table->string('slug', 80)->unique();
            $table->unsignedSmallInteger('sort_order')->default(0);
            // Champs pertinents pour la catégorie (ex. âge pour le whisky, pas pour le gin).
            $table->json('relevant_fields')->nullable();
            $table->timestamps();
        });

        Schema::create('bottles', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('category_id')->constrained()->restrictOnDelete();
            $table->enum('status', ['available', 'finished'])->default('available')->index();
            $table->string('name', 200);
            $table->string('brand', 120)->nullable();
            $table->string('expression', 160)->nullable();
            $table->string('producer', 160)->nullable();
            $table->string('distillery', 160)->nullable();
            $table->string('bottler', 160)->nullable();
            $table->string('country', 80)->nullable();
            $table->string('region', 120)->nullable();
            $table->decimal('abv', 4, 1)->nullable();
            $table->unsignedSmallInteger('age_years')->nullable();
            $table->string('age_statement', 60)->nullable();
            $table->unsignedSmallInteger('vintage')->nullable();
            $table->string('edition', 160)->nullable();
            $table->string('batch', 80)->nullable();
            $table->string('cask', 200)->nullable();
            $table->unsignedSmallInteger('volume_ml')->nullable();
            $table->text('description')->nullable();
            $table->string('character', 200)->nullable();
            $table->text('nose')->nullable();
            $table->text('palate')->nullable();
            $table->text('finish')->nullable();
            $table->text('story_text')->nullable();
            $table->timestamp('story_validated_at')->nullable();
            $table->timestamp('published_at')->nullable();
            $table->timestamp('archived_at')->nullable();
            $table->boolean('is_demo')->default(false)->index();
            $table->timestamps();
        });

        Schema::create('axes', function (Blueprint $table) {
            $table->id();
            $table->string('key', 40)->unique();
            $table->string('label', 60);
            $table->unsignedTinyInteger('sort_order');
        });

        Schema::create('bottle_axis_values', function (Blueprint $table) {
            $table->foreignId('bottle_id')->constrained()->cascadeOnDelete();
            $table->foreignId('axis_id')->constrained()->cascadeOnDelete();
            // 1 à 5 ; NULL = inconnu (jamais assimilé à « faible »).
            $table->unsignedTinyInteger('value')->nullable();
            $table->enum('certainty', ['unknown', 'estimated', 'sourced', 'verified_by_owner'])->default('unknown');
            $table->primary(['bottle_id', 'axis_id']);
        });

        Schema::create('aroma_families', function (Blueprint $table) {
            $table->id();
            $table->string('key', 40)->unique();
            $table->string('label', 60);
            $table->unsignedTinyInteger('sort_order');
        });

        Schema::create('bottle_aroma_family', function (Blueprint $table) {
            $table->foreignId('bottle_id')->constrained()->cascadeOnDelete();
            $table->foreignId('aroma_family_id')->constrained()->cascadeOnDelete();
            $table->primary(['bottle_id', 'aroma_family_id']);
        });

        Schema::create('tags', function (Blueprint $table) {
            $table->id();
            $table->string('label', 60)->unique();
            $table->timestamps();
        });

        Schema::create('bottle_tag', function (Blueprint $table) {
            $table->foreignId('bottle_id')->constrained()->cascadeOnDelete();
            $table->foreignId('tag_id')->constrained()->cascadeOnDelete();
            $table->primary(['bottle_id', 'tag_id']);
        });

        Schema::create('tag_synonyms', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tag_id')->constrained()->cascadeOnDelete();
            $table->string('term', 60)->index();
        });

        Schema::create('media', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('bottle_id')->constrained()->cascadeOnDelete();
            $table->enum('kind', ['original', 'harmonized', 'label', 'back_label']);
            $table->enum('variant', ['master', 'detail', 'thumb']);
            // Chemin relatif au disque privé (hors racine web).
            $table->string('path');
            $table->string('mime', 40);
            $table->unsignedSmallInteger('width')->nullable();
            $table->unsignedSmallInteger('height')->nullable();
            $table->char('sha256', 64);
            // Seules les variantes harmonisées peuvent être servies aux invités.
            $table->boolean('guest_visible')->default(false);
            $table->boolean('is_demo')->default(false)->index();
            $table->timestamps();
            $table->index(['bottle_id', 'kind', 'variant']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('media');
        Schema::dropIfExists('tag_synonyms');
        Schema::dropIfExists('bottle_tag');
        Schema::dropIfExists('tags');
        Schema::dropIfExists('bottle_aroma_family');
        Schema::dropIfExists('aroma_families');
        Schema::dropIfExists('bottle_axis_values');
        Schema::dropIfExists('axes');
        Schema::dropIfExists('bottles');
        Schema::dropIfExists('categories');
    }
};
