<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Favori d'un invité : nom conservé, identifiant propre (la fiche peut quitter la carte). */
class GuestFavorite extends Model
{
    protected $guarded = ['id'];

    protected $hidden = ['id', 'guest_id', 'bottle_id', 'client_key'];

    protected function casts(): array
    {
        return ['is_private' => 'boolean'];
    }

    /** Un favori gardé sur l'appareil avant l'inscription reste privé (décision 0056). */
    public function scopeVisibleToHosts(Builder $query): void
    {
        $query->where('is_private', false);
    }

    public function guest(): BelongsTo
    {
        return $this->belongsTo(Guest::class);
    }

    public function bottle(): BelongsTo
    {
        return $this->belongsTo(Bottle::class);
    }
}
