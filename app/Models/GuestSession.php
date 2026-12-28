<?php

namespace App\Models;

use App\Services\GuestIdentity;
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
        return ['last_seen_at' => 'datetime', 'expires_at' => 'datetime', 'password_until' => 'datetime', 'authenticated_at' => 'datetime'];
    }

    /**
     * Mot de passe modifiable sans l'ancien : lien reçu par e-mail ouvert il y a peu, ou mot de passe prouvé il y a peu
     * sur cette connexion (décision 0066). Une session ancienne, ou ouverte par un lien expiré, l'exige.
     */
    public function mayChoosePassword(): bool
    {
        return ($this->password_until !== null && $this->password_until->isFuture())
            || ($this->authenticated_at !== null && $this->authenticated_at->gt(now()->subMinutes(GuestIdentity::PASSWORD_WINDOW_MINUTES)));
    }

    public function guest(): BelongsTo
    {
        return $this->belongsTo(Guest::class);
    }
}
