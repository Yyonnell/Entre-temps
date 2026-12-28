<?php

namespace App\Http\Controllers\Card;

use App\Http\Controllers\Controller;
use App\Models\Guest;
use App\Models\GuestTasting;
use App\Models\TastingEventDevice;
use App\Models\TastingEventParticipant;
use App\Services\CardAccess;
use App\Services\GuestIdentity;
use App\Tasting\Participation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Accès direct à une dégustation par son seul QR (décision 0062) : ni compte, ni accès à la carte. Le cookie remis
 * n'ouvre que les événements rejoints par cet appareil : jamais la carte, un carnet, un média ou la gestion.
 */
class EventAccessController extends Controller
{
    public function __construct(private readonly Participation $participation, private readonly CardAccess $cards, private readonly GuestIdentity $identity) {}

    public function join(Request $request): JsonResponse
    {
        $data = $request->validate([
            'token' => ['required', 'string', 'size:43'],
        ]);
        $name = config('entretemps.event_cookie');
        $cookie = $request->cookie($name);
        // Cookie repris seulement s'il désigne un appareil déjà admis ; sinon, un nouveau secret est tiré ici.
        if (! is_string($cookie) || ! $this->participation->knows(CardAccess::hash($cookie))) {
            $cookie = Str::random(64);
        }
        $participant = $this->participation->admit($data['token'], $this->guest($request), CardAccess::hash($cookie));

        return response()->json(['event' => $this->present($request, $participant)], 201)
            ->withCookie(Cookie::make($name, $cookie, Participation::SESSION_DAYS * 24 * 60, '/', null, config('session.secure'), true, false, 'lax'));
    }

    /** Dégustations de cet appareil, vide s'il n'en a rejoint aucune. */
    public function index(Request $request): JsonResponse
    {
        return response()->json(['events' => $this->participation->summaries($this->readable($request))]);
    }

    public function show(Request $request, string $event): JsonResponse
    {
        return response()->json(['event' => $this->present($request, $this->own($request, $event))]);
    }

    public function rate(Request $request, string $event, int $position): JsonResponse
    {
        $participant = $this->own($request, $event);
        $data = $request->validate(TastingParticipationController::RATING_RULES + ['rating' => ['nullable', 'integer', Rule::in(array_keys(GuestTasting::RATINGS))]]);
        $this->participation->rate($participant, $position, $data['rating'] ?? null, $data['comment'] ?? null);

        return response()->json(['event' => $this->present($request, $participant)]);
    }

    /** Prénom facultatif, vu des hôtes seulement ; sans lui, « Invité 1, 2… ». */
    public function rename(Request $request, string $event): JsonResponse
    {
        $participant = $this->own($request, $event);
        $data = $request->validate(['name' => ['nullable', 'string', 'max:60', 'regex:/\A[\p{L}\p{M}][\p{L}\p{M} .\'’-]*\z/u']], ['name.*' => 'Prénom invalide (lettres seulement).']);
        abort_unless($participant instanceof TastingEventDevice, 404);
        $participant->update(['display_name' => trim((string) ($data['name'] ?? '')) ?: null]);

        return response()->json(['ok' => true]);
    }

    /** @return array<string, mixed> */
    private function present(Request $request, TastingEventParticipant|TastingEventDevice $participant): array
    {
        $card = $this->cards->resolveSession($request->cookie(config('entretemps.card_cookie'))) !== null;

        return $this->participation->present($participant, $card, $this->guest($request));
    }

    /** La participation sans compte d'abord : celle d'un compte se modifie par ses propres routes. */
    private function own(Request $request, string $uuid): TastingEventParticipant|TastingEventDevice
    {
        $participant = $this->readable($request)->first(fn (TastingEventParticipant|TastingEventDevice $p) => $p->event->uuid === $uuid);
        abort_if($participant === null, 404);
        Participation::ensureOpen($participant->event, $participant);

        return $participant;
    }

    /**
     * Participations de l'appareil sans compte, puis celles du compte ouvert ici : quitter son carnet referme ces dernières.
     *
     * @return Collection<int, TastingEventParticipant|TastingEventDevice>
     */
    private function readable(Request $request): Collection
    {
        $cookie = $request->cookie(config('entretemps.event_cookie'));
        $hash = CardAccess::hash(is_string($cookie) ? $cookie : '');
        $guest = $this->guest($request);
        $devices = $this->participation->ofDevice($hash)->toBase();

        return $guest === null ? $devices : $devices->concat($this->participation->ofAccountHere($hash, $guest));
    }

    private function guest(Request $request): ?Guest
    {
        return $this->identity->resolveSession($request->cookie(config('entretemps.guest.cookie')))?->guest;
    }
}
