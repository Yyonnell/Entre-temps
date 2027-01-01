<?php

namespace App\Http\Controllers\Gestion;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\CardAccessLink;
use App\Services\CardAccess;
use App\Services\LinkAlreadyRevoked;
use App\Services\QrCode;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class CardLinkController extends Controller
{
    public function __construct(private readonly CardAccess $access, private readonly QrCode $qr) {}

    public function index(): JsonResponse
    {
        $links = CardAccessLink::query()->withCount('sessions')->latest('id')->get();

        return response()->json([
            'links' => $links->map(fn (CardAccessLink $l) => $this->present($l))->values(),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate(['label' => ['required', 'string', 'max:120'], 'bar' => ['sometimes', 'boolean']]);
        // Un seul accès principal (décision 0103) : tant que le QR du bar est actif, il se renouvelle, on n'en ajoute pas d'autre.
        abort_if(CardAccessLink::query()->active()->where('is_bar', true)->exists(), 409, 'Le QR du bar est déjà actif : renouvelez-le plutôt que de créer un autre accès.');
        [$link] = $this->access->createLink($data['label']);
        if ($data['bar'] ?? false) {
            $this->access->designateBar($link);
        }

        return response()->json(['link' => $this->present($link->refresh()->loadCount('sessions'))], 201);
    }

    /** Désignation explicite du QR du bar, sous confirmation récente. */
    public function bar(CardAccessLink $link): JsonResponse
    {
        abort_unless($this->access->designateBar($link), 422, 'Ce lien est révoqué.');

        return response()->json(['link' => $this->present($link->refresh()->loadCount('sessions'))]);
    }

    public function revoke(CardAccessLink $link): JsonResponse
    {
        $this->access->revoke($link);

        return response()->json(['link' => $this->present($link->refresh()->loadCount('sessions'))]);
    }

    public function renew(CardAccessLink $link): JsonResponse
    {
        try {
            [$new] = $this->access->renew($link);
        } catch (LinkAlreadyRevoked) {
            abort(422, 'Ce lien est déjà révoqué.');
        }

        return response()->json(['link' => $this->present($new->refresh()->loadCount('sessions'))], 201);
    }

    /**
     * URL complète d'un lien actif (contient le jeton) : révélée seulement après
     * une confirmation récente (seul le QR du bar s'affiche sans : décision 0055). La liste n'expose que les métadonnées.
     */
    public function url(CardAccessLink $link): JsonResponse
    {
        abort_unless($link->isActive(), 404);
        AuditLog::record('card_link.url_revealed', $link);

        return response()->json(['url' => $this->access->urlFor($link->token_encrypted)]);
    }

    /**
     * QR du bar désigné, affiché en grand dans la gestion (décision 0055) : administrateur avec TOTP confirmé, sans
     * confirmation récente. La route ne prend aucun identifiant : aucun autre lien ne peut en profiter.
     */
    public function barQr(): Response
    {
        return $this->qr(CardAccessLink::query()->active()->where('is_bar', true)->firstOrFail());
    }

    /** QR (SVG) d'un lien actif, sous confirmation récente. Aucun cache ; ni jeton ni adresse au journal. */
    public function qr(CardAccessLink $link): Response
    {
        abort_unless($link->isActive(), 404);
        AuditLog::record('card_link.qr_displayed', $link);

        return response($this->qr->svg($this->access->urlFor($link->token_encrypted)), 200, [
            'Content-Type' => 'image/svg+xml',
            'Content-Disposition' => 'attachment; filename="carte-'.$link->uuid.'.svg"',
            'Cache-Control' => 'private, no-store, max-age=0',
            'Cross-Origin-Resource-Policy' => 'same-origin',
        ]);
    }

    /** @return array<string, mixed> */
    private function present(CardAccessLink $link): array
    {
        return [
            'id' => $link->uuid,
            'label' => $link->label,
            'active' => $link->isActive(),
            'bar' => $link->is_bar && $link->isActive(),
            'createdAt' => $link->created_at?->toIso8601String(),
            'revokedAt' => $link->revoked_at?->toIso8601String(),
            'sessions' => (int) ($link->sessions_count ?? 0),
            // Pas d'URL ici : elle contient le jeton (voir url(), confirmation récente exigée).
        ];
    }
}
