<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Donnée privée : publiable uniquement selon les deux réglages globaux. */
class OwnerRating extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['rated_on' => 'date', 'detail_20' => 'array', 'perceptions' => 'array', 'liked_signals' => 'array', 'disliked_signals' => 'array', 'is_demo' => 'boolean', 'hidden_from_card' => 'boolean'];
    }

    /** @return BelongsTo<Host, $this> Lot 8b : NULL = propriétaire historique. */
    public function host(): BelongsTo
    {
        return $this->belongsTo(Host::class);
    }

    /** @return BelongsTo<Bottle, $this> */
    public function bottle(): BelongsTo
    {
        return $this->belongsTo(Bottle::class);
    }
}
