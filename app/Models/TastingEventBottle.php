<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Référence d'une dégustation organisée, à sa place dans l'ordre ; le nom est figé pour l'historique. */
class TastingEventBottle extends Model
{
    public $timestamps = false;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['revealed_at' => 'datetime', 'current_at' => 'datetime', 'served_at' => 'datetime'];
    }

    public function ratings(): HasMany
    {
        return $this->hasMany(TastingEventRating::class);
    }

    /** Appréciations données sans compte, tenues à part. */
    public function deviceRatings(): HasMany
    {
        return $this->hasMany(TastingEventDeviceRating::class);
    }

    public function bottle(): BelongsTo
    {
        return $this->belongsTo(Bottle::class);
    }
}
