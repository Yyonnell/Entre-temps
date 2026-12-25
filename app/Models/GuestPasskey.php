<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Clé d'accès d'un invité : table distincte, jamais acceptée par la connexion administrateur. */
class GuestPasskey extends Model
{
    protected $guarded = ['id'];

    protected $hidden = ['id', 'credential', 'credential_id', 'credential_hash'];

    protected function casts(): array
    {
        return ['credential' => 'array', 'last_used_at' => 'datetime'];
    }

    public function guest(): BelongsTo
    {
        return $this->belongsTo(Guest::class);
    }

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }
}
