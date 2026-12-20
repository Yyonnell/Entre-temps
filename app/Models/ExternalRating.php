<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Avis externe sourcé (distinct des faits et des notes de Lionel). */
class ExternalRating extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['score' => 'decimal:1', 'scale_max' => 'decimal:1', 'rated_on' => 'date', 'is_demo' => 'boolean'];
    }

    public function source(): BelongsTo
    {
        return $this->belongsTo(Source::class);
    }
}
