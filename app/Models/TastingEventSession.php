<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Appareil admis à une seule dégustation organisée (décision 0062) : empreinte du cookie, jamais exportée. */
class TastingEventSession extends Model
{
    protected $guarded = ['id'];

    protected $hidden = ['id', 'session_hash'];

    protected function casts(): array
    {
        return ['expires_at' => 'datetime'];
    }

    public function participant(): BelongsTo
    {
        return $this->belongsTo(TastingEventParticipant::class, 'participant_id');
    }
}
