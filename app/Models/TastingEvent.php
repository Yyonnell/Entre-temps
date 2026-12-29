<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;

/**
 * Dégustation organisée (lot 6e, CDC v0.17 §6). Les invités identifiés y participent par un
 * lien dédié (lot 6e-2). En mode à l'aveugle ou à révélation progressive, une référence n'est dévoilée
 * que lorsque Lionel la révèle ; `isRevealed()` est la seule source de vérité pour le lot invité.
 */
class TastingEvent extends Model
{
    public const MODE_CLASSIC = 'classique';

    public const MODE_BLIND = 'aveugle';

    public const MODE_PROGRESSIVE = 'progressive';

    public const MODES = [self::MODE_CLASSIC, self::MODE_BLIND, self::MODE_PROGRESSIVE];

    public const STATUSES = ['brouillon', 'en_cours', 'terminee'];

    public const LEVELS = ['initiation', 'amateur', 'connaisseur', 'expert'];

    /** Nombre de références au plus dans un événement (programme de découverte, pas une quantité). */
    public const MAX_BOTTLES = 12;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['held_on' => 'date', 'exclude_from_suggestions' => 'boolean', 'access_closed_at' => 'datetime', 'results_shown' => 'boolean', 'service_tracked' => 'boolean'];
    }

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }

    /** Verre servi : noté pendant la soirée ; tous, si la dégustation s'est terminée avant que le service soit suivi (décision 0076). */
    public function wasServed(TastingEventBottle $item): bool
    {
        return $item->served_at !== null || ($this->isFinished() && ! $this->service_tracked);
    }

    public function items(): HasMany
    {
        return $this->hasMany(TastingEventBottle::class)->orderBy('position');
    }

    public function links(): HasMany
    {
        return $this->hasMany(TastingEventLink::class);
    }

    public function participants(): HasMany
    {
        return $this->hasMany(TastingEventParticipant::class);
    }

    /** Appareils admis sans compte (décision 0062). */
    public function devices(): HasMany
    {
        return $this->hasMany(TastingEventDevice::class);
    }

    public function isFinished(): bool
    {
        return $this->status === 'terminee';
    }

    /** Résultats du groupe visibles des invités : choix de l'hôte ; sans choix, à la fin seulement. */
    public function showsResults(): bool
    {
        return $this->results_shown ?? $this->isFinished();
    }

    /**
     * Verre en cours, choisi par l'hôte ; null hors de la dégustation.
     *
     * @param  Collection<int, TastingEventBottle>  $items
     */
    public function currentGlass(Collection $items): ?TastingEventBottle
    {
        return $this->status === 'en_cours' ? $items->whereNotNull('current_at')->sortByDesc('current_at')->first() : null;
    }

    public function isRevealed(TastingEventBottle $item): bool
    {
        return $this->mode === self::MODE_CLASSIC || $item->revealed_at !== null;
    }
}
