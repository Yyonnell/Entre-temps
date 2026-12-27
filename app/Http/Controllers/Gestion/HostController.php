<?php

namespace App\Http\Controllers\Gestion;

use App\Hosts\CurrentHost;
use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Host;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Lot 8b : hôtes de la collection (Paramètres › Hôtes). Chaque hôte ne modifie que son propre nom
 * affiché ; aucune adresse e-mail n'est renvoyée. Création et liaison des comptes : console seulement.
 */
class HostController extends Controller
{
    public function index(): JsonResponse
    {
        $me = CurrentHost::get();

        return response()->json([
            'hosts' => Host::query()->orderByDesc('is_owner')->orderBy('id')->get()->map(fn (Host $h) => [
                'name' => $h->label(),
                'displayName' => $h->display_name,
                'isOwner' => $h->is_owner,
                'me' => $h->is($me),
                'linked' => $h->user_id !== null,
            ])->values(),
            'secondEnabled' => (bool) config('entretemps.hosts.second_enabled'),
            // Lot 8b-2 : ce que l'hôte connecté publie sur la carte (privé par défaut).
            'myCard' => $me->cardVisibility(),
        ]);
    }

    public function updateMe(Request $request): JsonResponse
    {
        $data = $request->validate([
            'display_name' => ['sometimes', 'nullable', 'string', 'max:60'],
            'card' => ['sometimes', 'array:scores,comments,favorites'],
            'card.*' => ['boolean'],
        ]);
        $me = CurrentHost::get();
        if (array_key_exists('display_name', $data)) {
            $me->update(['display_name' => ($data['display_name'] ?? null) ?: null]);
            AuditLog::record('host.renamed', $me);
        }
        if (isset($data['card'])) {
            $me->setCardVisibility(array_map(fn ($v) => (bool) $v, $data['card']));
            AuditLog::record('host.card_visibility', $me);
        }

        return $this->index();
    }
}
