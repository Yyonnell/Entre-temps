<?php

namespace App\Http\Controllers\Card;

use App\Http\Controllers\Controller;
use App\Services\CardAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;

class CardSessionController extends Controller
{
    public function __construct(private readonly CardAccess $access) {}

    /** Échange le jeton du lien (lu dans le fragment d'URL côté client) contre une session. */
    public function store(Request $request): JsonResponse
    {
        $token = $request->input('token');
        $opened = is_string($token) ? $this->access->openSession($token) : null;

        if ($opened === null) {
            return response()->json(['error' => 'invalid_link'], 401);
        }

        [$sessionId, $session] = $opened;

        // Échéance du cookie = échéance de la session côté serveur.
        return response()->json(['ok' => true])->withCookie($this->access->cookieFor($sessionId, $session));
    }

    public function destroy(Request $request): JsonResponse
    {
        $cookie = config('entretemps.card_cookie');
        $this->access->closeSession($request->cookie($cookie));

        return response()->json(['ok' => true])->withCookie(Cookie::forget($cookie));
    }
}
