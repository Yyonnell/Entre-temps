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
        $token = (string) $request->input('token', '');
        $sessionId = $this->access->openSession($token);

        if ($sessionId === null) {
            return response()->json(['error' => 'invalid_link'], 401);
        }

        $minutes = config('entretemps.card_session_days') * 24 * 60;

        return response()
            ->json(['ok' => true])
            ->withCookie(Cookie::make(
                config('entretemps.card_cookie'),
                $sessionId,
                $minutes,
                '/',
                null,
                config('session.secure'),
                true,
                false,
                'lax',
            ));
    }

    public function destroy(Request $request): JsonResponse
    {
        $cookie = config('entretemps.card_cookie');
        $this->access->closeSession($request->cookie($cookie));

        return response()->json(['ok' => true])->withCookie(Cookie::forget($cookie));
    }
}
