<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Appréciation donnée sans compte pendant une dégustation organisée (décision 0062). */
class TastingEventDeviceRating extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['rating' => 'integer'];
    }
}
