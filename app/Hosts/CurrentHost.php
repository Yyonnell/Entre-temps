<?php

namespace App\Hosts;

use App\Models\Host;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Lot 8b : hôte du compte authentifié, résolu côté serveur pour chaque requête. Aucun identifiant d'hôte
 * transmis par le client n'est jamais lu (anti-usurpation).
 *
 * - Compte relié à un hôte : cet hôte.
 * - Propriétaire historique sans compte relié (après une restauration, ou avant toute connexion) : il est
 *   rattaché au PLUS ANCIEN compte, seulement si celui-ci n'a pas déjà son propre hôte.
 * - Autre compte sans hôte : refus (un second hôte n'existe que par la commande admin:add-host).
 * - Hors requête authentifiée (console, import en ligne de commande) : propriétaire historique.
 */
class CurrentHost
{
    private ?Host $host = null;

    private ?int $userId = null;

    public static function get(): Host
    {
        return app(self::class)->resolve();
    }

    public function resolve(): Host
    {
        $user = Auth::user();
        if (! $user instanceof User) {
            return Host::owner();
        }
        // Mémorisé pour le seul compte qui l'a résolu (jamais réutilisé pour un autre compte).
        if ($this->host && $this->userId === $user->id) {
            return $this->host;
        }
        $this->userId = $user->id;

        return $this->host = self::forUser($user);
    }

    public static function forUser(User $user): Host
    {
        $linked = Host::query()->where('user_id', $user->id)->first();
        if ($linked) {
            return $linked;
        }
        $owner = Host::owner();
        $oldest = User::query()->orderBy('id')->value('id');
        if ($owner->user_id === null && $oldest === $user->id) {
            $owner->update(['user_id' => $user->id]);

            return $owner;
        }

        throw new HttpException(403, 'Ce compte n’est rattaché à aucun hôte.');
    }
}
