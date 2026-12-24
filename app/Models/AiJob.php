<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Demande d'analyse IA d'une bouteille (lot 2a). Administration et tâche à jeton seulement. */
class AiJob extends Model
{
    public const PENDING = 'en_attente';

    public const SENT = 'envoye';

    public const RUNNING = 'en_cours';

    public const DONE = 'termine';

    public const FAILED = 'echec';

    public const CANCELLED = 'annule';

    /** Statuts encore ouverts : une seule demande ouverte par bouteille et par type. */
    public const OPEN = [self::PENDING, self::SENT, self::RUNNING];

    public const KINDS = ['identification'];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'estimated_cost_chf' => 'float',
            'actual_cost_chf' => 'float',
            'dispatched_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }

    public function bottle(): BelongsTo
    {
        return $this->belongsTo(Bottle::class);
    }

    public function proposals(): HasMany
    {
        return $this->hasMany(AiProposal::class);
    }
}
