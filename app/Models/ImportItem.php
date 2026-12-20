<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Une fiche d'un dossier ETIF : contenu validé, contrôles, correspondances, décision. */
class ImportItem extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'checks' => 'array',
            'matches' => 'array',
            'diff' => 'array',
            'applied_at' => 'datetime',
        ];
    }

    public function batch(): BelongsTo
    {
        return $this->belongsTo(ImportBatch::class, 'import_batch_id');
    }

    public function bottle(): BelongsTo
    {
        return $this->belongsTo(Bottle::class);
    }

    public function changes(): HasMany
    {
        return $this->hasMany(ImportChange::class);
    }

    /** @return list<string> */
    public function errors(): array
    {
        return $this->checks['errors'] ?? [];
    }
}
