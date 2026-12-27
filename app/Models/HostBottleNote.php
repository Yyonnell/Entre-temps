<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Lot 8b : favori, intention de racheter et notes d'un hôte autre que le propriétaire historique. Jamais publiés. */
class HostBottleNote extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['favorite' => 'boolean'];
    }
}
