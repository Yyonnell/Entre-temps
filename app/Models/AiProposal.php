<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Valeur proposée pour un champ d'une fiche : jamais appliquée sans validation de Lionel. */
class AiProposal extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['value' => 'json', 'confidence' => 'float', 'is_estimate' => 'boolean'];
    }

    public function job(): BelongsTo
    {
        return $this->belongsTo(AiJob::class, 'ai_job_id');
    }
}
