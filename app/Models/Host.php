<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Lot 8b : un hôte (compte de gestion) de la collection commune. Ses évaluations, commentaires, favoris,
 * intentions de racheter, profil et conseils lui sont propres. L'auteur est TOUJOURS déduit du compte
 * authentifié côté serveur (CurrentHost), jamais d'un identifiant transmis par le client.
 *
 * Propriétaire historique : ses données existantes gardent `host_id` NULL (évaluations) et restent dans
 * `owner_bottle_notes` (favori, intention, notes) ; celles d'un autre hôte portent son identifiant.
 */
class Host extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['is_owner' => 'boolean'];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public static function owner(): self
    {
        return static::query()->where('is_owner', true)->orderBy('id')->first()
            ?? static::query()->create(['is_owner' => true, 'user_id' => null]);
    }

    /** Nom affiché (jamais l'adresse e-mail) : choisi par l'hôte, sinon neutre. */
    public function label(): string
    {
        return $this->display_name ?: ($this->is_owner ? 'Hôte principal' : 'Second hôte');
    }

    /** Restreint une requête d'évaluations aux siennes. */
    public function restrict(Builder $ratings): Builder
    {
        return $this->is_owner ? $ratings->whereNull('host_id') : $ratings->where('host_id', $this->id);
    }

    public function owns(OwnerRating $rating): bool
    {
        return $this->is_owner ? $rating->host_id === null : $rating->host_id === $this->id;
    }

    /** Valeur à enregistrer dans `owner_ratings.host_id` pour une évaluation de cet hôte. */
    public function ratingKey(): ?int
    {
        return $this->is_owner ? null : $this->id;
    }

    /**
     * Favori, intention de racheter et notes de cet hôte sur une bouteille (relations `ownerNote` et
     * `hostNotes` chargées de préférence). Même forme pour les deux tables.
     */
    public function noteFor(Bottle $bottle): OwnerBottleNote|HostBottleNote|null
    {
        if ($this->is_owner) {
            return $bottle->ownerNote;
        }

        return $bottle->hostNotes->firstWhere('host_id', $this->id);
    }

    /**
     * Enregistre favori, intention ou notes de cet hôte. Le prix de marché (donnée commune de la
     * collection) n'est jamais écrit ici.
     *
     * @param  array{favorite?: bool, repurchase_intent?: ?string, notes?: ?string}  $data
     */
    public function saveNote(Bottle $bottle, array $data): void
    {
        $data = array_intersect_key($data, array_flip(['favorite', 'repurchase_intent', 'notes']));
        if ($data === []) {
            return;
        }
        if ($this->is_owner) {
            OwnerBottleNote::query()->updateOrCreate(['bottle_id' => $bottle->id], $data);
        } else {
            HostBottleNote::query()->updateOrCreate(['bottle_id' => $bottle->id, 'host_id' => $this->id], $data);
        }
    }
}
