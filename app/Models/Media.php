<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Media extends Model
{
    protected $guarded = ['id'];

    protected $hidden = ['path'];

    protected function casts(): array
    {
        return [
            'guest_visible' => 'boolean',
            'is_reference' => 'boolean',
            'has_alpha' => 'boolean',
            'is_primary' => 'boolean',
            'is_demo' => 'boolean',
            'processing' => 'array',
            'needs_owner_review' => 'boolean',
        ];
    }

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }

    /** Photo d'une source citée (décision 0105) : privée, jamais publiée telle quelle.
     *
     * @param  Builder<Media>  $query
     */
    public function scopeReferences(Builder $query): void
    {
        $query->where('kind', 'label')->where('is_reference', true);
    }

    public function bottle(): BelongsTo
    {
        return $this->belongsTo(Bottle::class);
    }
}
