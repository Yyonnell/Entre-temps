<?php

namespace App\Hosts;

use App\Models\Host;

/**
 * Lot 8b-2 : hôtes dont au moins un avis peut apparaître sur la carte, avec ce que chacun a choisi de
 * publier. Tout est privé par défaut ; le choix de chaque hôte est indépendant.
 */
final class CardHosts
{
    /** @return list<array{host: Host, scores: bool, comments: bool, favorites: bool}> */
    public static function visible(): array
    {
        $out = [];
        foreach (Host::query()->orderByDesc('is_owner')->orderBy('id')->get() as $host) {
            $v = $host->cardVisibility();
            if ($v['scores'] || $v['comments'] || $v['favorites']) {
                $out[] = ['host' => $host] + $v;
            }
        }

        return $out;
    }

    /**
     * Aperçu de la gestion (fiche et comparaison côté hôtes) : chaque hôte relié, avec ses notes,
     * commentaires et favoris, que les hôtes peuvent déjà consulter entre eux. Jamais envoyé aux invités.
     *
     * @return list<array{host: Host, scores: bool, comments: bool, favorites: bool}>
     */
    public static function preview(): array
    {
        return Host::query()->where(fn ($q) => $q->where('is_owner', true)->orWhereNotNull('user_id'))
            ->orderByDesc('is_owner')->orderBy('id')->get()
            ->map(fn (Host $h) => ['host' => $h, 'scores' => true, 'comments' => true, 'favorites' => true])->values()->all();
    }

    /** @param  list<array{host: Host, scores: bool, comments: bool, favorites: bool}>  $hosts */
    public static function needsRatings(array $hosts): bool
    {
        return collect($hosts)->contains(fn ($h) => $h['scores'] || $h['comments']);
    }

    /** @param  list<array{host: Host, scores: bool, comments: bool, favorites: bool}>  $hosts */
    public static function needsFavorites(array $hosts): bool
    {
        return collect($hosts)->contains(fn ($h) => $h['favorites']);
    }
}
