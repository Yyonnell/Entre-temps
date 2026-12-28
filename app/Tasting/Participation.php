<?php

namespace App\Tasting;

use App\Http\Controllers\Gestion\TastingEventController;
use App\Models\Guest;
use App\Models\GuestTasting;
use App\Models\TastingEvent;
use App\Models\TastingEventBottle;
use App\Models\TastingEventLink;
use App\Models\TastingEventParticipant;
use App\Models\TastingEventRating;
use App\Models\TastingEventSession;
use App\Services\CardAccess;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Règles communes de participation aux dégustations organisées (décisions 0038 et 0062), que l'invité soit
 * identifié ou admis par le seul QR de l'événement. Un verre non dévoilé ne livre que son numéro.
 */
final class Participation
{
    /** Durée d'une admission par QR sur un appareil, en jours : de quoi relire les résultats et les enregistrer. */
    public const SESSION_DAYS = 30;

    /** Participants sans compte au plus par événement (QR photographié ou partagé). */
    public const MAX_DEVICES = 60;

    /**
     * Admission par le jeton du QR. Déjà inscrit, on retrouve sa participation même après la fin ou le
     * renouvellement du lien ; coupé par l'hôte, on ne revient pas par le même appareil ou le même compte.
     */
    public function admit(string $token, ?Guest $guest, ?string $sessionHash, ?string $name = null): TastingEventParticipant
    {
        $link = CardAccess::isWellFormedToken($token)
            ? TastingEventLink::query()->where('token_hash', CardAccess::hash($token))->first()
            : null;
        if ($link === null) {
            throw self::refuse('Ce QR de dégustation n’est plus valable. Demande le nouveau à ton hôte.');
        }

        if ($guest !== null && $sessionHash !== null) {
            $this->claim($guest, $sessionHash);
        }

        return DB::transaction(function () use ($link, $guest, $sessionHash, $name) {
            // Verrou de l'événement : fermeture, révocation et plafond sont lus dans leur dernier état.
            $event = TastingEvent::query()->whereKey($link->tasting_event_id)->lockForUpdate()->firstOrFail();
            $participant = $this->find($event, $guest, $sessionHash);
            if ($participant !== null) {
                self::ensureOpen($event, $participant);
            } else {
                if ($event->isFinished()) {
                    throw self::refuse('Cette dégustation est terminée.');
                }
                if ($event->access_closed_at !== null || $link->refresh()->revoked_at !== null) {
                    throw self::refuse('Ce QR de dégustation n’est plus valable. Demande le nouveau à ton hôte.');
                }
                if ($guest === null && $event->participants()->whereNull('guest_id')->count() >= self::MAX_DEVICES) {
                    throw self::refuse('Cette dégustation est complète. Préviens ton hôte.');
                }
                $participant = $event->participants()->create([
                    'guest_id' => $guest?->id, 'display_name' => $guest === null ? $name : null, 'from_device' => $guest === null,
                ]);
            }
            if ($participant->joined_at === null) {
                $participant->forceFill(['joined_at' => now()])->save();
            }
            if ($sessionHash !== null) {
                TastingEventSession::query()->where('expires_at', '<', now())->delete();
                // Une seule participation par appareil et par événement : celle de la personne qui vient d'entrer.
                TastingEventSession::query()->where('session_hash', $sessionHash)->where('participant_id', '<>', $participant->id)
                    ->whereIn('participant_id', $event->participants()->select('id'))->delete();
                TastingEventSession::query()->updateOrCreate(
                    ['session_hash' => $sessionHash, 'participant_id' => $participant->id],
                    ['expires_at' => now()->addDays(self::SESSION_DAYS)],
                );
            }

            return $participant->setRelation('event', $event);
        });
    }

    private function find(TastingEvent $event, ?Guest $guest, ?string $sessionHash): ?TastingEventParticipant
    {
        if ($guest !== null) {
            return $event->participants()->where('guest_id', $guest->id)->first();
        }

        return $sessionHash === null ? null : $event->participants()->whereNull('guest_id')
            ->whereHas('sessions', fn ($q) => $q->where('session_hash', $sessionHash)->where('expires_at', '>', now()))->first();
    }

    /** Vérifié à chaque lecture et à chaque écriture : une coupure agit immédiatement. */
    public static function ensureOpen(TastingEvent $event, TastingEventParticipant $participant): void
    {
        if ($event->access_closed_at !== null || $participant->revoked_at !== null) {
            throw new HttpException(403, 'Ton hôte a fermé ton accès à cette dégustation.');
        }
    }

    public function rate(TastingEventParticipant $p, int $position, ?int $rating, ?string $comment): void
    {
        $event = $p->event;
        if ($event->status !== 'en_cours') {
            throw ValidationException::withMessages(['rating' => $event->isFinished() ? 'Dégustation terminée : les appréciations sont closes.' : 'La dégustation n’a pas encore commencé.']);
        }
        $item = $this->glass($event, $position);
        $comment = trim((string) $comment);
        TastingEventRating::query()->updateOrCreate(
            ['tasting_event_bottle_id' => $item->id] + $p->ratingOwner(),
            ['rating' => $rating, 'comment' => $comment === '' ? null : $comment],
        );
    }

    /**
     * Rattachement explicite d'un verre dévoilé au carnet (CDC §5), daté du jour de l'événement. Répété, il ne crée
     * rien de plus. Une participation commencée sans compte y entre comme souvenir privé, jamais montré aux hôtes.
     */
    public function toNotebook(TastingEventParticipant $p, Guest $guest, int $position): void
    {
        $event = $p->event;
        $item = $this->glass($event, $position);
        if (! $event->isRevealed($item) || $item->bottle_id === null) {
            throw ValidationException::withMessages(['position' => 'Ce verre n’est pas encore dévoilé.']);
        }
        DB::transaction(function () use ($p, $guest, $item, $event) {
            Guest::query()->whereKey($guest->getKey())->lockForUpdate()->first();
            $rating = TastingEventRating::query()->firstOrCreate(['tasting_event_bottle_id' => $item->id, 'guest_id' => $guest->id]);
            if ($rating->guest_tasting_id && $guest->tastings()->whereKey($rating->guest_tasting_id)->exists()) {
                return;
            }
            $today = Carbon::now('Europe/Zurich')->startOfDay();
            $day = $event->held_on && $event->held_on->lte($today) ? $event->held_on : $today;
            /** @var GuestTasting $tasting */
            $tasting = $guest->tastings()->create([
                'uuid' => (string) Str::uuid7(), 'bottle_id' => $item->bottle_id, 'bottle_name' => $item->bottle_name,
                'client_key' => (string) Str::uuid7(), 'tasted_on' => $day->format('Y-m-d'),
                'rating' => $rating->rating, 'comment' => $rating->comment, 'is_private' => $p->from_device,
            ]);
            $rating->forceFill(['guest_tasting_id' => $tasting->id])->save();
        });
    }

    /** Tous les verres dévoilés que l'invité a appréciés, d'un seul geste. */
    public function allToNotebook(TastingEventParticipant $p, Guest $guest): void
    {
        foreach ($p->event->items()->with('ratings')->get() as $item) {
            $rated = $item->ratings->contains(fn (TastingEventRating $r) => $r->guest_id === $guest->id && ($r->rating !== null || $r->comment !== null));
            if ($rated && $item->bottle_id !== null && $p->event->isRevealed($item)) {
                $this->toNotebook($p, $guest, $item->position);
            }
        }
    }

    /**
     * Participations de cet appareil rattachées à l'invité qui vient de s'identifier. Déjà inscrit à l'événement, ses
     * propres appréciations sont gardées et complétées, jamais écrasées. Rien n'entre dans le carnet ici.
     */
    public function claim(Guest $guest, string $sessionHash): void
    {
        DB::transaction(function () use ($guest, $sessionHash) {
            Guest::query()->whereKey($guest->getKey())->lockForUpdate()->first();
            foreach ($this->ofDevice($sessionHash) as $device) {
                if ($device->guest_id !== null) {
                    continue;
                }
                $own = TastingEventParticipant::query()->where('tasting_event_id', $device->tasting_event_id)->where('guest_id', $guest->id)->first();
                $rated = TastingEventRating::query()->where('guest_id', $guest->id)
                    ->whereIn('tasting_event_bottle_id', TastingEventBottle::query()->where('tasting_event_id', $device->tasting_event_id)->select('id'))->pluck('tasting_event_bottle_id');
                TastingEventRating::query()->where('participant_id', $device->id)->whereIn('tasting_event_bottle_id', $rated)->delete();
                TastingEventRating::query()->where('participant_id', $device->id)->update(['guest_id' => $guest->id, 'participant_id' => null]);
                if ($own === null) {
                    $device->forceFill(['guest_id' => $guest->id, 'display_name' => null])->save();

                    continue;
                }
                // Un accès coupé le reste : passer par un autre appareil ne le rétablit pas.
                $own->forceFill(['joined_at' => $own->joined_at ?? $device->joined_at, 'revoked_at' => $own->revoked_at ?? $device->revoked_at])->save();
                TastingEventSession::query()->where('participant_id', $device->id)->update(['participant_id' => $own->id]);
                $device->delete();
            }
        });
    }

    /** @return Collection<int, TastingEventParticipant> */
    public function ofDevice(string $sessionHash): Collection
    {
        return TastingEventParticipant::query()->with('event')
            ->whereHas('sessions', fn ($q) => $q->where('session_hash', $sessionHash)->where('expires_at', '>', now()))->get();
    }

    /**
     * @param  Collection<int, TastingEventParticipant>  $participants
     * @return list<array<string, mixed>>
     */
    public function summaries(Collection $participants): array
    {
        return $participants->filter(fn (TastingEventParticipant $p) => $p->revoked_at === null && $p->event->access_closed_at === null)
            ->sortBy([
                fn ($a, $b) => ($b->event->held_on?->timestamp ?? PHP_INT_MIN) <=> ($a->event->held_on?->timestamp ?? PHP_INT_MIN),
                fn ($a, $b) => $b->event->id <=> $a->event->id,
            ])
            ->map(fn (TastingEventParticipant $p) => self::summary($p->event) + ['invited' => $p->joined_at === null])->values()->all();
    }

    /** @return array<string, mixed> */
    private static function summary(TastingEvent $e): array
    {
        return ['id' => $e->uuid, 'title' => $e->title, 'held_on' => $e->held_on?->toDateString(), 'theme' => $e->theme, 'mode' => $e->mode, 'status' => $e->status];
    }

    /**
     * @param  bool  $card  l'appareil a aussi accès à la carte : les fiches dévoilées peuvent y être ouvertes
     * @return array<string, mixed>
     */
    public function present(TastingEventParticipant $p, bool $card): array
    {
        $e = $p->event;
        $items = $e->items()->with(['bottle:id,uuid,status,published_at,draft_source', 'ratings'])->get();
        [$key, $owner] = [array_key_first($p->ratingOwner()), current($p->ratingOwner())];

        return self::summary($e) + [
            'participants' => $e->participants()->joined()->count(),
            // Participation d'un compte : ses verres peuvent rejoindre son carnet.
            'account' => $p->guest_id !== null,
            'name' => $p->guest_id === null ? $p->display_name : null,
            'glasses' => $items->map(function (TastingEventBottle $i) use ($e, $key, $owner, $card) {
                $mine = $i->ratings->firstWhere($key, $owner);
                $revealed = $e->isRevealed($i);
                $glass = [
                    'position' => $i->position,
                    'revealed' => $revealed,
                    'rating' => $mine?->rating,
                    'comment' => $mine?->comment,
                    'in_notebook' => $mine?->guest_tasting_id !== null,
                ];
                if ($revealed) {
                    // Nom figé ; identifiant seulement si la fiche est encore sur la carte et que l'appareil y a accès.
                    $glass['name'] = $i->bottle_name;
                    $glass['bottle'] = $card && $i->bottle?->isOnCard() ? $i->bottle->uuid : null;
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

    private function glass(TastingEvent $event, int $position): TastingEventBottle
    {
        $item = $event->items()->where('position', $position)->first();
        abort_if($item === null, 404);

        return $item;
    }

    private static function refuse(string $message): ValidationException
    {
        return ValidationException::withMessages(['token' => $message]);
    }
}
