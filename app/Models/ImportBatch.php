<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Un dossier ETIF envoyé (catalogue ou notes). Données privées possibles : administration seulement. */
class ImportBatch extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'report' => 'array',
            'applied_at' => 'datetime',
            'revertible_until' => 'datetime',
            'reverted_at' => 'datetime',
        ];
    }

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }

    public function items(): HasMany
    {
        return $this->hasMany(ImportItem::class);
    }

    public function changes(): HasMany
    {
        return $this->hasMany(ImportChange::class);
    }

    public function isRevertible(): bool
    {
        return $this->applied_at !== null && $this->reverted_at === null
            && $this->revertible_until !== null && $this->revertible_until->isFuture();
    }
}
