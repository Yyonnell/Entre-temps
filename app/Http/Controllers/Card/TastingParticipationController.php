<?php

namespace App\Http\Controllers\Card;

use App\Http\Controllers\Controller;
use App\Models\Guest;
use App\Models\GuestTasting;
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

    /** Rattache les participations commencées sans compte sur cet appareil. N'ajoute rien au carnet. */
    public function claim(Request $request): JsonResponse
    {
        $guest = $this->guest($request);
        $cookie = $request->cookie(config('entretemps.event_cookie'));
        if (is_string($cookie) && $cookie !== '') {
            $this->participation->claim($guest, CardAccess::hash($cookie));
        }

        return $this->index($request);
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
        if ($participant->joined_at === null) {
            // Invitation de l'hôte ouverte pour la première fois : elle vaut participation.
            $participant->forceFill(['joined_at' => now()])->save();
        }

        return $participant;
    }

    private function guest(Request $request): Guest
    {
        $guest = $request->attributes->get('guest');
        abort_unless($guest instanceof Guest, 401);

        return $guest;
    }
}
