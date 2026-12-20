<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Donnée privée : publiable uniquement selon les deux réglages globaux. */
class OwnerRating extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['rated_on' => 'date', 'detail_20' => 'array', 'is_demo' => 'boolean'];
    }
}
