<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lot 1c : import groupé ETIF. Migration additive.
 * - import_batches : un dossier envoyé (catalogue ou notes) ;
 * - import_items : une fiche du dossier, son analyse et la décision de Lionel ;
 * - import_changes : journal des écritures appliquées, pour l'annulation (90 jours).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('import_batches', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->uuid('package_id')->index();
            $table->enum('package_kind', ['catalogue', 'notes']);
            $table->string('format_version', 20);
            $table->string('title', 200);
            $table->string('producer_tool', 40)->nullable();
            $table->char('archive_sha256', 64)->nullable();
            $table->string('storage_path')->nullable();
            $table->enum('status', ['ready_for_review', 'partially_applied', 'applied', 'reverted', 'rejected'])->default('ready_for_review');
            $table->json('report')->nullable();
            $table->timestamp('applied_at')->nullable();
            $table->timestamp('revertible_until')->nullable();
            $table->timestamp('reverted_at')->nullable();
            $table->timestamps();
        });

        Schema::create('import_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('import_batch_id')->constrained()->cascadeOnDelete();
            $table->string('record_id', 120);
            $table->json('payload');
            $table->enum('status', ['blocked', 'draft', 'pending', 'validated', 'skipped', 'reverted'])->default('pending');
            $table->enum('decision', ['create', 'update', 'attach', 'skip'])->nullable();
            $table->foreignId('bottle_id')->nullable()->constrained()->nullOnDelete();
            $table->json('checks')->nullable();
            $table->json('matches')->nullable();
            $table->json('diff')->nullable();
            $table->timestamp('applied_at')->nullable();
            $table->timestamps();
            $table->unique(['import_batch_id', 'record_id']);
        });

        Schema::create('import_changes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('import_batch_id')->constrained()->cascadeOnDelete();
            $table->foreignId('import_item_id')->constrained()->cascadeOnDelete();
            $table->string('table_name', 60);
            $table->unsignedBigInteger('row_id');
            $table->enum('kind', ['created', 'updated']);
            $table->string('field', 60)->nullable();
            $table->json('old_value')->nullable();
            $table->json('new_value')->nullable();
            // Valeurs écrites par l'import (ligne créée) : comparées à l'annulation pour détecter une modification ultérieure.
            $table->json('snapshot')->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->index(['table_name', 'row_id']);
        });

        Schema::table('bottles', function (Blueprint $table) {
            $table->uuid('import_package_id')->nullable()->after('is_demo');
            $table->string('import_record_id', 120)->nullable()->after('import_package_id');
            $table->string('barcode', 14)->nullable()->after('import_record_id');
            $table->boolean('from_reverted_import')->default(false)->after('barcode');
            // Avertissements qualité de la fiche importée, consultables dans la gestion.
            $table->json('import_quality')->nullable()->after('from_reverted_import');
            $table->index(['import_package_id', 'import_record_id']);
            $table->index('import_record_id');
        });

        Schema::table('owner_bottle_notes', function (Blueprint $table) {
            $table->decimal('market_price_chf', 10, 2)->nullable()->after('notes');
        });

        Schema::table('media', function (Blueprint $table) {
            $table->json('processing')->nullable()->after('processing_method');
            $table->boolean('needs_owner_review')->default(false)->after('processing');
            $table->char('source_sha256', 64)->nullable()->after('sha256');
        });
    }

    public function down(): void
    {
        Schema::table('media', fn (Blueprint $t) => $t->dropColumn(['processing', 'needs_owner_review', 'source_sha256']));
        Schema::table('owner_bottle_notes', fn (Blueprint $t) => $t->dropColumn('market_price_chf'));
        Schema::table('bottles', function (Blueprint $t) {
            $t->dropIndex(['import_package_id', 'import_record_id']);
            $t->dropIndex(['import_record_id']);
            $t->dropColumn(['import_package_id', 'import_record_id', 'barcode', 'from_reverted_import', 'import_quality']);
        });
        Schema::dropIfExists('import_changes');
        Schema::dropIfExists('import_items');
        Schema::dropIfExists('import_batches');
    }
};
