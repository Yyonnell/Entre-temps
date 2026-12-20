<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Donnée PRIVÉE de Lionel (favori, intention de racheter, notes). Jamais publiée. */
class OwnerBottleNote extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['favorite' => 'boolean', 'is_demo' => 'boolean', 'market_price_chf' => 'decimal:2'];
    }
}
