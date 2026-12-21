<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Journal d'une écriture d'import (création ou valeur remplacée), pour l'annulation. */
class ImportChange extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['old_value' => 'json', 'new_value' => 'json', 'snapshot' => 'array', 'created_at' => 'datetime'];
    }
}
