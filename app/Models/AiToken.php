<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Jeton de la tâche IA externe : seule son empreinte SHA-256 est conservée. */
class AiToken extends Model
{
    protected $guarded = ['id'];

    protected $hidden = ['token_hash'];

    protected function casts(): array
    {
        return ['last_used_at' => 'datetime', 'revoked_at' => 'datetime'];
    }
}
