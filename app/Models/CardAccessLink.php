<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $uuid
 * @property string $label
 * @property string $token_hash
 * @property string $token_encrypted
 * @property bool $is_bar
 * @property Carbon|null $revoked_at
 */
class CardAccessLink extends Model
{
    protected $guarded = ['id'];

    protected $hidden = ['token_hash', 'token_encrypted'];

    protected function casts(): array
    {
        return [
            'token_encrypted' => 'encrypted',
            'is_bar' => 'boolean',
            'revoked_at' => 'datetime',
        ];
    }

    public function sessions(): HasMany
    {
        return $this->hasMany(CardSession::class);
    }

    public function replacedBy(): BelongsTo
    {
        return $this->belongsTo(self::class, 'replaced_by_id');
    }

    public function isActive(): bool
    {
        return $this->revoked_at === null;
    }

    public function scopeActive(Builder $query): void
    {
        $query->whereNull('revoked_at');
    }

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }
}
