<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Équivalent d'un mot-clé (lot 6d) : vrai synonyme ou abréviation (ex. « PX »), qui élargit la recherche,
 * ou association aromatique (ex. « fumé » pour « tourbé »), qui ne sert qu'aux suggestions.
 */
class TagSynonym extends Model
{
    public const SYNONYM = 'synonym';

    public const ASSOCIATION = 'association';

    public const KINDS = [self::SYNONYM, self::ASSOCIATION];

    public $timestamps = false;

    protected $guarded = ['id'];

    public function tag(): BelongsTo
    {
        return $this->belongsTo(Tag::class);
    }
}
