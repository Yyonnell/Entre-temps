<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class GuestLoginLink extends Model
{
    protected $guarded = ['id'];

    protected $hidden = ['token_hash', 'password', 'card_session_hash'];

    protected function casts(): array
    {
        return ['expires_at' => 'datetime', 'used_at' => 'datetime'];
    }
}
