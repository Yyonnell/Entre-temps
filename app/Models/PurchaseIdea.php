<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Bouteille envisagée par Lionel, avec son analyse locale conservée (lot 4b). Jamais exposée à la carte. */
class PurchaseIdea extends Model
{
    public const STATUSES = ['envie' => 'Envie', 'achetee' => 'Achetée', 'abandonnee' => 'Abandonnée'];

    protected $guarded = ['id'];

    protected $hidden = ['id'];

    protected function casts(): array
    {
        return ['criteria' => 'array', 'analysis' => 'array', 'analysed_at' => 'datetime'];
    }
}
