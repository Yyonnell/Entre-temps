<?php

namespace App\Http\Controllers\Card;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Gestion\TastingEventController;
use App\Models\Guest;
use App\Models\GuestTasting;
use App\Models\TastingEvent;
use App\Models\TastingEventBottle;
use App\Models\TastingEventLink;
use App\Models\TastingEventRating;
use App\Services\CardAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Participation des invités aux dégustations organisées (lot 6e-2, décision 0038). Session de carte,
 * Mon carnet activé et invité identifié exigés (middlewares). Un événement n'est lisible que par ses
 * participants ; un verre non dévoilé ne livre que son numéro : ni nom, ni identifiant, ni média.
 */
class TastingParticipationController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $guest = $this->guest($request);
        $events = TastingEvent::query()->whereIn('id', $guest->tastingParticipations()->pluck('tasting_event_id'))
            ->orderByRaw('held_on IS NULL')->orderByDesc('held_on')->orderByDesc('id')->get();

        return response()->json(['events' => $events->map(fn (TastingEvent $e) => $this->summary($e))->values()]);
    }

    /** Rejoindre par le jeton du lien ou du QR dédié. L'inscription n'enregistre aucune dégustation. */
    public function join(Request $request): JsonResponse
    {
        $guest = $this->guest($request);
        $data = $request->validate(['token' => ['required', 'string', 'size:43']]);
        $link = CardAccess::isWellFormedToken($data['token'])
            ? TastingEventLink::query()->where('token_hash', CardAccess::hash($data['token']))->with('event')->first()
            : null;
        $event = $link?->event;
        // Terminée ou lien renouvelé : un participant déjà inscrit retrouve sa dégustation, personne d'autre n'y entre.
        $already = $event !== null && $event->participants()->where('guest_id', $guest->id)->exists();
        if (! $already) {
            if ($event?->isFinished()) {
                throw ValidationException::withMessages(['token' => 'Cette dégustation est terminée.']);
            }
            if ($link === null || $link->revoked_at !== null) {
                throw ValidationException::withMessages(['token' => 'Ce QR de dégustation n’est plus valable. Demande le nouveau à ton hôte.']);
            }
            $event->participants()->firstOrCreate(['guest_id' => $guest->id], ['joined_at' => now()]);
        }

        return response()->json(['event' => $this->present($event, $guest)], 201);
    }

    public function show(Request $request, string $event): JsonResponse
    {
        $guest = $this->guest($request);

        return response()->json(['event' => $this->present($this->own($guest, $event), $guest)]);
    }

    /** Appréciation facultative d'un verre, modifiable tant que la dégustation n'est pas terminée. */
    public function rate(Request $request, string $event, int $position): JsonResponse
    {
        $guest = $this->guest($request);
        $model = $this->own($guest, $event);
        if ($model->status !== 'en_cours') {
            throw ValidationException::withMessages(['rating' => $model->isFinished() ? 'Dégustation terminée : les appréciations sont closes.' : 'La dégustation n’a pas encore commencé.']);
        }
        $data = $request->validate([
            'rating' => ['nullable', 'integer', Rule::in(array_keys(GuestTasting::RATINGS))],
            'comment' => ['nullable', 'string', 'max:1000'],
        ]);
        $item = $this->glass($model, $position);
        $comment = trim((string) ($data['comment'] ?? ''));
        TastingEventRating::query()->updateOrCreate(
            ['tasting_event_bottle_id' => $item->id, 'guest_id' => $guest->id],
            ['rating' => $data['rating'] ?? null, 'comment' => $comment === '' ? null : $comment],
        );

        return response()->json(['event' => $this->present($model, $guest)]);
    }

    /**
     * Rattachement explicite d'un verre dévoilé au carnet (CDC §5) : une dégustation datée du jour de
     * l'événement, avec l'appréciation donnée. Répété, il rend la même dégustation.
     */
    public function toNotebook(Request $request, string $event, int $position): JsonResponse
    {
        $guest = $this->guest($request);
        $model = $this->own($guest, $event);
        $item = $this->glass($model, $position);
        if (! $model->isRevealed($item) || $item->bottle_id === null) {
            throw ValidationException::withMessages(['position' => 'Ce verre n’est pas encore dévoilé.']);
        }
        DB::transaction(function () use ($guest, $item, $model) {
            Guest::query()->whereKey($guest->getKey())->lockForUpdate()->first();
            $rating = TastingEventRating::query()->firstOrCreate(['tasting_event_bottle_id' => $item->id, 'guest_id' => $guest->id]);
            if ($rating->guest_tasting_id && $guest->tastings()->whereKey($rating->guest_tasting_id)->exists()) {
                return;
            }
            $today = Carbon::now('Europe/Zurich')->startOfDay();
            $day = $model->held_on && $model->held_on->lte($today) ? $model->held_on : $today;
            $tasting = $guest->tastings()->create([
                'uuid' => (string) Str::uuid7(), 'bottle_id' => $item->bottle_id, 'bottle_name' => $item->bottle_name,
                'client_key' => (string) Str::uuid7(), 'tasted_on' => $day->format('Y-m-d'),
                'rating' => $rating->rating, 'comment' => $rating->comment,
            ]);
            $rating->forceFill(['guest_tasting_id' => $tasting->id])->save();
        });

        return response()->json(['event' => $this->present($model, $guest)]);
    }

    /** @return array<string, mixed> */
    private function summary(TastingEvent $e): array
    {
        return ['id' => $e->uuid, 'title' => $e->title, 'held_on' => $e->held_on?->toDateString(), 'theme' => $e->theme, 'mode' => $e->mode, 'status' => $e->status];
    }

    /** @return array<string, mixed> */
    private function present(TastingEvent $e, Guest $guest): array
    {
        $items = $e->items()->with(['bottle:id,uuid,status,published_at,draft_source', 'ratings'])->get();

        return $this->summary($e) + [
            'participants' => $e->participants()->count(),
            'glasses' => $items->map(function (TastingEventBottle $i) use ($e, $guest) {
                $mine = $i->ratings->firstWhere('guest_id', $guest->id);
                $revealed = $e->isRevealed($i);
                $glass = [
                    'position' => $i->position,
                    'revealed' => $revealed,
                    'rating' => $mine?->rating,
                    'comment' => $mine?->comment,
                    'in_notebook' => $mine?->guest_tasting_id !== null,
                ];
                if ($revealed) {
                    // Nom figé ; identifiant seulement si la fiche est encore sur la carte (ouvrable).
                    $glass['name'] = $i->bottle_name;
                    $glass['bottle'] = $i->bottle?->isOnCard() ? $i->bottle->uuid : null;
                    $glass['can_add'] = $i->bottle_id !== null;
                }
                // Résultats du groupe : seulement une fois la dégustation terminée, pour ne pas orienter les avis.
                if ($e->isFinished()) {
                    $results = TastingEventController::results($i);
                    $glass['results'] = ['count' => $results['count'], 'average' => $results['average'], 'favourites' => $results['favourites']];
                }

                return $glass;
            })->values(),
        ];
    }

    private function own(Guest $guest, string $uuid): TastingEvent
    {
        $event = Str::isUuid($uuid) ? TastingEvent::query()->where('uuid', $uuid)
            ->whereIn('id', $guest->tastingParticipations()->select('tasting_event_id'))->first() : null;
        abort_if($event === null, 404);

        return $event;
    }

    private function glass(TastingEvent $event, int $position): TastingEventBottle
    {
        $item = $event->items()->where('position', $position)->first();
        abort_if($item === null, 404);

        return $item;
    }

    private function guest(Request $request): Guest
    {
        $guest = $request->attributes->get('guest');
        abort_unless($guest instanceof Guest, 401);

        return $guest;
    }
}
