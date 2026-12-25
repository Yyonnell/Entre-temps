<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Empreinte du mot de passe d'un invité (lot 3f). Jamais exportée ni exposée. Toujours calculée
 * explicitement (Hash::make) : pas de cast « hashed », qui garderait tel quel un secret ressemblant à une empreinte.
 */
class GuestCredential extends Model
{
    protected $guarded = ['id'];

    protected $hidden = ['password'];

    public function guest(): BelongsTo
    {
        return $this->belongsTo(Guest::class);
    }
}
