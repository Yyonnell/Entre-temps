<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Activation et corrections du profil gustatif d'un invité (le profil est recalculé, jamais figé). */
class GuestProfile extends Model
{
    protected $guarded = ['id'];

    protected $hidden = ['id', 'guest_id'];

    protected function casts(): array
    {
        return ['enabled' => 'boolean', 'shared' => 'boolean', 'corrections' => 'array'];
    }
}
