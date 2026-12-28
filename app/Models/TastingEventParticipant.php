<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Participant identifié d'une dégustation organisée (lot 6e-2), venu par le QR ou choisi par l'hôte (décision 0062). L'inscription n'enregistre aucune dégustation.
 */
class TastingEventParticipant extends Model
{
    public $timestamps = false;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['joined_at' => 'datetime', 'revoked_at' => 'datetime', 'pending' => 'boolean', 'present_at' => 'datetime', 'noted_at' => 'datetime'];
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

    /**
     * Venus à la dégustation ; une invitation jamais ouverte n'en fait pas partie.
     *
     * @param  Builder<self>  $q
     */
    public function scopeJoined(Builder $q): void
    {
        $q->where('pending', false);
    }
}
