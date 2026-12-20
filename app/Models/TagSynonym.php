<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Synonyme ou abréviation d'un mot-clé, pour la recherche de la carte (ex. « PX »). */
class TagSynonym extends Model
{
    public $timestamps = false;

    protected $guarded = ['id'];

    public function tag(): BelongsTo
    {
        return $this->belongsTo(Tag::class);
    }
}
