<?php

namespace App\Http\Controllers\Card;

use App\Http\Controllers\Controller;
use App\Models\Guest;
use App\Models\GuestTasting;
use App\Models\TastingEventDevice;
use App\Models\TastingEventParticipant;
use App\Services\CardAccess;
use App\Tasting\Participation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Participation des invités identifiés aux dégustations organisées (lot 6e-2, décision 0038). Mon carnet activé et
 * invité identifié exigés (middlewares), avec un accès à la carte ou à un événement (décision 0062). Un événement
 * n'est lisible que par ses participants.
 */
class TastingParticipationController extends Controller
{
    public function __construct(private readonly Participation $participation) {}

    public function index(Request $request): JsonResponse
    {
        return response()->json(['events' => $this->participation->summaries($this->guest($request)->tastingParticipations()->with('event')->get())]);
    }

    /** Rejoindre par le jeton du lien ou du QR dédié. L'inscription n'enregistre aucune dégustation. */
    public function join(Request $request): JsonResponse
    {
        $data = $request->validate(['token' => ['required', 'string', 'size:43']]);
        $participant = $this->participation->admit($data['token'], $this->guest($request), null);

        return response()->json(['event' => $this->present($request, $participant)], 201);
    }

    public function show(Request $request, string $event): JsonResponse
    {
        return response()->json(['event' => $this->present($request, $this->own($request, $event))]);
    }

    /** Appréciation facultative d'un verre, modifiable tant que la dégustation n'est pas terminée. */
    public function rate(Request $request, string $event, int $position): JsonResponse
    {
        $participant = $this->own($request, $event);
        $data = $request->validate(self::RATING_RULES + ['rating' => ['nullable', 'integer', Rule::in(array_keys(GuestTasting::RATINGS))]]);
        $this->participation->rate($participant, $position, $data['rating'] ?? null, $data['comment'] ?? null);

        return response()->json(['event' => $this->present($request, $participant)]);
    }

    public const RATING_RULES = ['comment' => ['nullable', 'string', 'max:1000']];

    public function toNotebook(Request $request, string $event, int $position): JsonResponse
    {
        $participant = $this->own($request, $event);
        $this->participation->toNotebook($participant, $this->guest($request), $position);

        return response()->json(['event' => $this->present($request, $participant)]);
    }

    /** « Enregistrer dans Mon carnet » : tous les verres dévoilés et appréciés, sans doublon. */
    public function allToNotebook(Request $request, string $event): JsonResponse
    {
        $participant = $this->own($request, $event);
        $this->participation->allToNotebook($participant, $this->guest($request));

        return response()->json(['event' => $this->present($request, $participant)]);
    }

    /**
     * Enregistre dans ce carnet les verres appréciés sans compte sur cet appareil, pour cette seule dégustation et
     * seulement sur demande. Consulter, se connecter ou scanner ne relie jamais une participation sans compte.
     */
    public function deviceToNotebook(Request $request, string $event): JsonResponse
    {
        $cookie = $request->cookie(config('entretemps.event_cookie'));
        $device = $this->participation->ofDevice(CardAccess::hash(is_string($cookie) ? $cookie : ''))->first(fn (TastingEventDevice $d) => $d->event->uuid === $event);
        abort_if($device === null, 404);
        Participation::ensureOpen($device->event, $device);
        $guest = $this->guest($request);
        $this->participation->deviceToNotebook($device, $guest);

        return response()->json(['event' => $this->participation->present($device, $request->attributes->has('card_session'), $guest)]);
    }

    /** @return array<string, mixed> */
    private function present(Request $request, TastingEventParticipant $participant): array
    {
        return $this->participation->present($participant, $request->attributes->has('card_session'));
    }

    private function own(Request $request, string $uuid): TastingEventParticipant
    {
        $participant = Str::isUuid($uuid) ? $this->guest($request)->tastingParticipations()->with('event')
            ->whereHas('event', fn ($q) => $q->where('uuid', $uuid))->first() : null;
        abort_if($participant === null, 404);
        Participation::ensureOpen($participant->event, $participant);
        Participation::arrived($participant);

        return $participant;
    }

    private function guest(Request $request): Guest
    {
        $guest = $request->attributes->get('guest');
        abort_unless($guest instanceof Guest, 401);

        return $guest;
    }
}
