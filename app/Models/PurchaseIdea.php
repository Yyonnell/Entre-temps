<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Bouteille envisagée par Lionel, avec son analyse locale conservée (lot 4b). Jamais exposée à la carte. */
class PurchaseIdea extends Model
{
    public const STATUSES = ['envie' => 'Envie', 'achetee' => 'Achetée', 'abandonnee' => 'Abandonnée'];

    protected $guarded = ['id'];

    protected $hidden = ['id', 'photo_path', 'cutout_path'];

    protected function casts(): array
    {
        return ['criteria' => 'array', 'analysis' => 'array', 'price_observations' => 'array', 'analysed_at' => 'datetime', 'enrichment' => 'array', 'enriched_at' => 'datetime'];
    }

    /** Fiche de collection créée à partir de cette envie (lot 4c). */
    public function bottle(): BelongsTo
    {
        return $this->belongsTo(Bottle::class);
    }
}
