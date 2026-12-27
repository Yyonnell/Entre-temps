<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Validation\ValidationException;

/**
 * Référence de la collection. Statuts : `available` (Disponible) et
 * `finished` (Terminée, archivée). Les champs privés sont dans d'autres tables.
 */
class Bottle extends Model
{
    public const STATUS_AVAILABLE = 'available';

    public const STATUS_FINISHED = 'finished';

    /** Brouillon créé par photo (lot 2b). */
    public const DRAFT_PHOTO = 'photo_ia';

    /** Brouillon contenant des données du moteur simulé : jamais publiable ni sur la carte. */
    public const DRAFT_SIMULATION = 'simulation';

    protected static function booted(): void
    {
        // Garde-fou serveur, quel que soit le chemin de publication (saisie, import, script).
        static::saving(function (Bottle $bottle) {
            if ($bottle->published_at !== null && $bottle->draft_source === self::DRAFT_SIMULATION) {
                throw ValidationException::withMessages([
                    'published' => 'Cette fiche contient des données simulées : remplacez-les puis utilisez « Sortir de la simulation » (Plus › IA) avant de la publier.',
                ]);
            }
        });
    }

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'abv' => 'decimal:1',
            'story_validated_at' => 'datetime',
            'published_at' => 'datetime',
            'archived_at' => 'datetime',
            'is_demo' => 'boolean',
            'type_details' => 'array',
            'from_reverted_import' => 'boolean',
            'import_quality' => 'array',
        ];
    }

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }

    /** Références visibles sur la carte des invités. */
    public function scopeOnCard(Builder $query): void
    {
        $query->where('status', self::STATUS_AVAILABLE)->whereNotNull('published_at')
            ->where(fn (Builder $q) => $q->whereNull('draft_source')->orWhere('draft_source', '!=', self::DRAFT_SIMULATION));
    }

    public function isOnCard(): bool
    {
        return $this->status === self::STATUS_AVAILABLE && $this->published_at !== null && $this->draft_source !== self::DRAFT_SIMULATION;
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    public function subcategory(): BelongsTo
    {
        return $this->belongsTo(Category::class, 'subcategory_id');
    }

    public function axisValues(): HasMany
    {
        return $this->hasMany(BottleAxisValue::class);
    }

    public function aromaFamilies(): BelongsToMany
    {
        return $this->belongsToMany(AromaFamily::class, 'bottle_aroma_family');
    }

    public function tags(): BelongsToMany
    {
        return $this->belongsToMany(Tag::class);
    }

    public function media(): HasMany
    {
        return $this->hasMany(Media::class);
    }

    public function acquisitions(): HasMany
    {
        return $this->hasMany(Acquisition::class);
    }

    public function ownerRatings(): HasMany
    {
        return $this->hasMany(OwnerRating::class);
    }

    public function sources(): HasMany
    {
        return $this->hasMany(Source::class);
    }

    public function fieldProvenance(): HasMany
    {
        return $this->hasMany(FieldProvenance::class);
    }

    public function externalRatings(): HasMany
    {
        return $this->hasMany(ExternalRating::class);
    }

    /** Privé : favori, intention de racheter et notes du propriétaire historique ; prix de marché (commun). */
    public function ownerNote(): HasOne
    {
        return $this->hasOne(OwnerBottleNote::class);
    }

    /** Lot 8b : favori, intention de racheter et notes des autres hôtes (un par hôte). */
    public function hostNotes(): HasMany
    {
        return $this->hasMany(HostBottleNote::class);
    }
}
