<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Source documentaire d'une référence. Titre, éditeur, URL et date peuvent être
 * montrés sur la fiche ; `notes` (remarque interne) et `excerpt` restent privés.
 */
class Source extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['retrieved_at' => 'date', 'is_demo' => 'boolean'];
    }

    public function bottle(): BelongsTo
    {
        return $this->belongsTo(Bottle::class);
    }
}
