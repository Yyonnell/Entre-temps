<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class GuestSession extends Model
{
    protected $guarded = ['id'];

    protected $hidden = ['session_hash'];

    /** Vrai si l'échéance vient d'être prolongée (le cookie doit être réémis). Non persisté. */
    public bool $wasExtended = false;

    protected function casts(): array
    {
        return ['last_seen_at' => 'datetime', 'expires_at' => 'datetime', 'password_until' => 'datetime'];
    }

    public function guest(): BelongsTo
    {
        return $this->belongsTo(Guest::class);
    }
}
