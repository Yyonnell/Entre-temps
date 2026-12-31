<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Dégustation d'un invité (Mon carnet) : visible de lui et des hôtes, ou de lui seul si elle est privée. */
class GuestTasting extends Model
{
    protected $guarded = ['id'];

    protected $hidden = ['id', 'guest_id', 'bottle_id', 'anonymous_review_id', 'event_glass', 'event_uuid', 'completion_key'];

    /** Échelle à 5 niveaux (CDC §5). */
    public const RATINGS = [1 => 'Pas mon goût', 2 => 'Peu apprécié', 3 => 'Agréable', 4 => 'Très apprécié', 5 => 'Coup de cœur'];

    protected function casts(): array
    {
        return ['tasted_on' => 'date:Y-m-d', 'flavors' => 'array', 'perceptions' => 'array', 'rating' => 'integer', 'shared_anonymously' => 'boolean', 'is_private' => 'boolean', 'planned' => 'boolean', 'reviewed_at' => 'datetime'];
    }

    /** Sans aucun avis, la dégustation reste « À évaluer » ; la compléter n'est jamais obligatoire. */
    public function hasOpinion(): bool
    {
        return $this->rating !== null || $this->comment !== null || $this->flavors || $this->perceptions;
    }

    /** Seules dégustations que les hôtes voient avec l'identité de l'invité (décision 0056). */
    public function scopeVisibleToHosts(Builder $query): void
    {
        $query->where('is_private', false)->where('shared_anonymously', false)->where('planned', false);
    }

    /** Avis transmis anonymement avant l'inscription : modifié et supprimé avec la dégustation. */
    public function anonymousReview(): BelongsTo
    {
        return $this->belongsTo(AnonymousReview::class);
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
