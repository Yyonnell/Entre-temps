<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Favori d'un invité : nom conservé, identifiant propre (la fiche peut quitter la carte). */
class GuestFavorite extends Model
{
    protected $guarded = ['id'];

    protected $hidden = ['id', 'guest_id', 'bottle_id'];

    public function guest(): BelongsTo
    {
        return $this->belongsTo(Guest::class);
    }

    public function bottle(): BelongsTo
    {
        return $this->belongsTo(Bottle::class);
    }
}
