<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Participant d'une dégustation organisée : invité identifié (lot 6e-2), invité choisi par l'hôte ou appareil
 * sans compte (décision 0062). L'inscription n'enregistre aucune dégustation.
 */
class TastingEventParticipant extends Model
{
    public $timestamps = false;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['joined_at' => 'datetime', 'invited_at' => 'datetime', 'revoked_at' => 'datetime', 'from_device' => 'boolean'];
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(TastingEvent::class, 'tasting_event_id');
    }

    public function guest(): BelongsTo
    {
        return $this->belongsTo(Guest::class);
    }

    public function sessions(): HasMany
    {
        return $this->hasMany(TastingEventSession::class, 'participant_id');
    }

    /** Ce qui désigne ses appréciations : l'invité s'il est connu, sinon cette seule participation. */
    public function ratingOwner(): array
    {
        return $this->guest_id !== null ? ['guest_id' => $this->guest_id] : ['participant_id' => $this->id];
    }

    /** @param  Builder<self>  $q */
    public function scopeJoined(Builder $q): void
    {
        $q->whereNotNull('joined_at');
    }
}
