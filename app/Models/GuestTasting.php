<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Dégustation d'un invité (Mon carnet) : privée, visible de lui seul et de Lionel. */
class GuestTasting extends Model
{
    protected $guarded = ['id'];

    protected $hidden = ['id', 'guest_id', 'bottle_id'];

    /** Échelle à 5 niveaux (CDC §5). */
    public const RATINGS = [1 => 'Pas mon goût', 2 => 'Peu apprécié', 3 => 'Agréable', 4 => 'Très apprécié', 5 => 'Coup de cœur'];

    protected function casts(): array
    {
        return ['tasted_on' => 'date:Y-m-d', 'flavors' => 'array', 'rating' => 'integer'];
    }

    public function guest(): BelongsTo
    {
        return $this->belongsTo(Guest::class);
    }

    public function bottle(): BelongsTo
    {
        return $this->belongsTo(Bottle::class);
    }
}
