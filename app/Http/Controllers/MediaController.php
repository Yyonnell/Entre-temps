<?php

namespace App\Http\Controllers;

use App\Hosts\CurrentHost;
use App\Models\Bottle;
use App\Models\Media;
use App\Models\User;
use App\Services\CardAccess;
use App\Services\GuestIdentity;
use App\Tasting\Participation;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;

/**
 * Sert les images depuis le disque privé. Un UUID n'est jamais une autorisation :
 * - administrateur (TOTP confirmé) : toutes les images ;
 * - session de carte valide : uniquement les variantes harmonisées publiables
 *   d'une référence actuellement visible sur la carte ;
 * - participant à une dégustation, sans carte : les mêmes, pour ses seuls verres dévoilés (décision 0069).
 */
class MediaController extends Controller
{
    public function __construct(private readonly CardAccess $access, private readonly Participation $participation, private readonly GuestIdentity $identity) {}

    private function seenInTasting(Request $request, Bottle $bottle): bool
    {
        $cookie = $request->cookie(config('entretemps.event_cookie'));
        $guest = $this->identity->resolveSession($request->cookie(config('entretemps.guest.cookie')))?->guest;

        return $this->participation->shows(CardAccess::hash(is_string($cookie) ? $cookie : ''), $guest, $bottle);
    }

    public function show(Request $request, Media $media): Response
    {
        $user = $request->user();
        // Lot 8b : seul un compte d'hôte actif voit les images privées ; sinon, règles de la carte.
        $isAdmin = $user instanceof User && $user->hasConfirmedTwoFactor() && CurrentHost::allows($user);

        if (! $isAdmin) {
            $session = $this->access->resolveSession($request->cookie(config('entretemps.card_cookie')));
            $media->loadMissing('bottle');

            $allowed = $media->guest_visible
                && $media->kind === 'harmonized'
                && $media->bottle !== null
                && $media->bottle->isOnCard()
                && ($session !== null || $this->seenInTasting($request, $media->bottle));

            if (! $allowed) {
                abort(404);
            }
        }

        $disk = Storage::disk('local');
        abort_unless($disk->exists($media->path), 404);

        $response = response()->file($disk->path($media->path), [
            'Content-Type' => $media->mime,
            'Cache-Control' => 'private, no-store, max-age=0',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Disposition' => 'inline',
        ]);

        // Même règle que l'API : si la session vient d'être prolongée, le cookie suit.
        if (isset($session) && $session->wasExtended) {
            $response->headers->setCookie(
                $this->access->cookieFor((string) $request->cookie(config('entretemps.card_cookie')), $session),
            );
        }

        return $response;
    }
}
