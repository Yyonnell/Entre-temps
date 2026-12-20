<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Donnée privée : jamais exposée à la carte. */
class Acquisition extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['price_chf' => 'decimal:2', 'acquired_on' => 'date', 'is_demo' => 'boolean'];
    }
}
