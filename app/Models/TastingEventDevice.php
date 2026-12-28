<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Participation d'un appareil sans compte (décision 0062). Elle n'est jamais reliée à un invité, même s'il s'identifie. */
class TastingEventDevice extends Model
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

    public function sessions(): HasMany
    {
        return $this->hasMany(TastingEventSession::class, 'device_id');
    }

    public function ratings(): HasMany
    {
        return $this->hasMany(TastingEventDeviceRating::class, 'device_id');
    }
}
