<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Lien de participation à une dégustation (lot 6e-2) : seule l'empreinte du jeton est conservée. */
class TastingEventLink extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['revoked_at' => 'datetime'];
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(TastingEvent::class, 'tasting_event_id');
    }

    /** @param Builder<self> $q */
    public function scopeActive(Builder $q): void
    {
        $q->whereNull('revoked_at');
    }
}
