<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Évaluation commencée et non enregistrée (décision 0073) : visible de son seul auteur, elle n'entre dans aucun avis,
 * profil, statistique, export ou carte. Oubliée à l'enregistrement, à l'annulation ou après 60 jours.
 */
class RatingDraft extends Model
{
    public const KEEP_DAYS = 60;

    protected $fillable = ['user_id', 'bottle_id', 'rating_id', 'payload'];

    protected $hidden = ['payload'];

    protected function casts(): array
    {
        return ['payload' => 'encrypted:array', 'rating_id' => 'integer'];
    }

    public function bottle(): BelongsTo
    {
        return $this->belongsTo(Bottle::class);
    }

    /** @param  Builder<self>  $query */
    public function scopeKept(Builder $query): void
    {
        $query->where('updated_at', '>=', now()->subDays(self::KEEP_DAYS));
    }
}
