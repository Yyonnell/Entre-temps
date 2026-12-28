<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Avis transmis volontairement par un invité sans compte (décision 0056). Aucune adresse, IP ni session n'est gardée. */
class AnonymousReview extends Model
{
    protected $guarded = ['id'];

    protected $hidden = ['id', 'bottle_id', 'client_key', 'secret_hash'];

    protected function casts(): array
    {
        return ['tasted_on' => 'date:Y-m-d', 'flavors' => 'array', 'perceptions' => 'array', 'rating' => 'integer'];
    }

    public function bottle(): BelongsTo
    {
        return $this->belongsTo(Bottle::class);
    }
}
