<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Tag extends Model
{
    protected $guarded = ['id'];

    /** Famille aromatique de rattachement (signature), facultative. */
    public function aromaFamily(): BelongsTo
    {
        return $this->belongsTo(AromaFamily::class);
    }

    public function bottles(): BelongsToMany
    {
        return $this->belongsToMany(Bottle::class);
    }

    public function synonyms(): HasMany
    {
        return $this->hasMany(TagSynonym::class);
    }
}
