<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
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
        return ['is_owner' => 'boolean', 'card_scores' => 'boolean', 'card_comments' => 'boolean', 'card_favorites' => 'boolean'];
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

    /** Nom présenté aux invités sur la carte (jamais l'adresse e-mail). */
    public function cardName(): string
    {
        return $this->display_name ?: ($this->is_owner ? 'ton hôte' : 'ton autre hôte');
    }

    /**
     * Lot 8b-2 : ce que cet hôte publie sur la carte, tout privé par défaut. Le propriétaire historique garde
     * les réglages existants ; un second hôte n'apparaît que s'il est activé et relié à un compte.
     *
     * @return array{scores: bool, comments: bool, favorites: bool}
     */
    public function cardVisibility(): array
    {
        if ($this->is_owner) {
            return [
                'scores' => Setting::bool('show_owner_scores'),
                'comments' => Setting::bool('show_owner_comments'),
                'favorites' => Setting::bool('show_owner_favorites'),
            ];
        }
        $active = (bool) config('entretemps.hosts.second_enabled') && $this->user_id !== null;

        return [
            'scores' => $active && $this->card_scores,
            'comments' => $active && $this->card_comments,
            'favorites' => $active && $this->card_favorites,
        ];
    }

    /** @param  array{scores?: bool, comments?: bool, favorites?: bool}  $v */
    public function setCardVisibility(array $v): void
    {
        foreach (['scores' => 'show_owner_scores', 'comments' => 'show_owner_comments', 'favorites' => 'show_owner_favorites'] as $k => $setting) {
            if (! array_key_exists($k, $v)) {
                continue;
            }
            if ($this->is_owner) {
                Setting::put($setting, (bool) $v[$k]);
            } else {
                $this->{"card_$k"} = (bool) $v[$k];
            }
        }
        $this->save();
    }

    /** Restreint une requête d'évaluations aux siennes. */
    public function restrict(Builder $ratings): Builder
    {
        return $this->is_owner ? $ratings->whereNull('host_id') : $ratings->where('host_id', $this->id);
    }

    /**
     * @param  Collection<int, OwnerRating>  $ratings
     * @return Collection<int, OwnerRating>
     */
    public function restrictCollection(Collection $ratings): Collection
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
