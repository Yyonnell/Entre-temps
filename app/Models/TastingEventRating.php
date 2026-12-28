<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Appréciation d'un invité sur une référence d'une dégustation organisée (lot 6e-2), distincte des évaluations de Lionel. */
class TastingEventRating extends Model
{
    protected $guarded = ['id'];

    public function hasOpinion(): bool
    {
        return $this->rating !== null || $this->comment !== null || $this->perceptions;
    }

    protected function casts(): array
    {
        return ['rating' => 'integer', 'perceptions' => 'array', 'kept_out' => 'boolean'];
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(TastingEventBottle::class, 'tasting_event_bottle_id');
    }
}
