<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Invité identifié inscrit à une dégustation organisée (lot 6e-2). L'inscription n'enregistre aucune dégustation. */
class TastingEventParticipant extends Model
{
    public $timestamps = false;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['joined_at' => 'datetime'];
    }
}
