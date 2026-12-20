<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/** Certitude, confiance et sources d'un champ de fiche (ex. `identity.abv`). */
class FieldProvenance extends Model
{
    protected $table = 'field_provenance';

    protected $guarded = ['id'];

    public function sources(): BelongsToMany
    {
        return $this->belongsToMany(Source::class, 'field_provenance_source');
    }
}
