<?php

namespace App\Tasting;

use App\Http\Controllers\Gestion\TastingEventController;
use App\Models\Guest;
use App\Models\GuestTasting;
use App\Models\TastingEvent;
use App\Models\TastingEventBottle;
use App\Models\TastingEventDevice;
use App\Models\TastingEventLink;
use App\Models\TastingEventParticipant;
use App\Models\TastingEventRating;
use App\Models\TastingEventSession;
use App\Services\CardAccess;
use Closure;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Ramsey\Uuid\Uuid;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Règles communes de participation aux dégustations organisées (décisions 0038 et 0062), que l'invité soit
 * identifié ou admis par le seul QR de l'événement ; les deux participations restent séparées. Un verre non dévoilé ne livre que son numéro.
 */
final class Participation
{
    /** Durée d'une admission par QR sur un appareil, en jours : de quoi relire les résultats et les enregistrer. */
    public const SESSION_DAYS = 30;

    /** Participants sans compte au plus par événement (QR photographié ou partagé). */
    public const MAX_DEVICES = 60;

    /**
     * Admission par le jeton du QR : à son compte si l'invité est identifié, sinon à ce seul appareil. Les deux ne se
     * mêlent jamais. Déjà inscrit, on retrouve sa participation même après la fin ou le renouvellement du lien ; coupé
     * par l'hôte, on ne revient pas par le même appareil ou le même compte.
     */
    public function admit(string $token, ?Guest $guest, ?string $sessionHash): TastingEventParticipant|TastingEventDevice
    {
        $link = CardAccess::isWellFormedToken($token)
            ? TastingEventLink::query()->where('token_hash', CardAccess::hash($token))->first()
            : null;
        if ($link === null) {
            throw self::refuse('Ce QR de dégustation n’est plus valable. Demande le nouveau à ton hôte.');
        }

        return DB::transaction(function () use ($link, $guest, $sessionHash) {
            // Verrou de l'événement : fermeture, révocation et plafond sont lus dans leur dernier état.
            $event = TastingEvent::query()->whereKey($link->tasting_event_id)->lockForUpdate()->firstOrFail();
            $p = $guest !== null
                ? $event->participants()->where('guest_id', $guest->id)->first()
                : $event->devices()->whereHas('sessions', fn ($q) => $q->where('session_hash', (string) $sessionHash)->where('expires_at', '>', now()))->first();
            if ($p !== null) {
                self::ensureOpen($event, $p);
                $p instanceof TastingEventParticipant && self::arrived($p);
            } else {
                if ($event->isFinished()) {
                    throw self::refuse('Cette dégustation est terminée.');
                }
                if ($event->access_closed_at !== null || $link->refresh()->revoked_at !== null) {
                    throw self::refuse('Ce QR de dégustation n’est plus valable. Demande le nouveau à ton hôte.');
                }
                if ($guest === null && $event->devices()->count() >= self::MAX_DEVICES) {
                    throw self::refuse('Cette dégustation est complète. Préviens ton hôte.');
                }
                $p = $guest === null ? $event->devices()->create() : $event->participants()->create(['guest_id' => $guest->id, 'joined_at' => now()]);
            }
            if ($sessionHash !== null) {
                TastingEventSession::query()->where('expires_at', '<', now())->delete();
                TastingEventSession::query()->updateOrCreate(
                    ['session_hash' => $sessionHash, $guest === null ? 'device_id' : 'participant_id' => $p->id],
                    ['expires_at' => now()->addDays(self::SESSION_DAYS)],
                );
            }

            return $p->setRelation('event', $event);
        });
    }

    /** Invitation de l'hôte ouverte pour la première fois : elle vaut participation. */
    public static function arrived(TastingEventParticipant $p): void
    {
        if ($p->pending) {
            $p->forceFill(['pending' => false, 'joined_at' => now()])->save();
        }
    }

    /** Vérifié à chaque lecture et à chaque écriture : une coupure agit immédiatement. */
    public static function ensureOpen(TastingEvent $event, TastingEventParticipant|TastingEventDevice $participant): void
    {
        if ($event->access_closed_at !== null || $participant->revoked_at !== null) {
            throw new HttpException(403, 'Ton hôte a fermé ton accès à cette dégustation.');
        }
    }

    public function rate(TastingEventParticipant|TastingEventDevice $p, int $position, ?int $rating, ?string $comment): void
    {
        $event = $p->event;
        if ($event->status !== 'en_cours') {
            throw ValidationException::withMessages(['rating' => $event->isFinished() ? 'Dégustation terminée : les appréciations sont closes.' : 'La dégustation n’a pas encore commencé.']);
        }
        $item = $this->glass($event, $position);
        $comment = trim((string) $comment);
        $values = ['rating' => $rating, 'comment' => $comment === '' ? null : $comment];
        if ($p instanceof TastingEventDevice) {
            $p->ratings()->updateOrCreate(['tasting_event_bottle_id' => $item->id], $values);
        } else {
            TastingEventRating::query()->updateOrCreate(['tasting_event_bottle_id' => $item->id, 'guest_id' => $p->guest_id], $values);
        }
    }

    /**
     * Rattachement explicite d'un verre dévoilé au carnet (CDC §5), daté du jour de l'événement. Répété, il ne crée
     * rien de plus.
     */
    public function toNotebook(TastingEventParticipant $p, Guest $guest, int $position): void
    {
        $event = $p->event;
        $item = $this->glass($event, $position);
        if (! $event->isRevealed($item) || $item->bottle_id === null) {
            throw ValidationException::withMessages(['position' => 'Ce verre n’est pas encore dévoilé.']);
        }
        DB::transaction(function () use ($guest, $item, $event) {
            Guest::query()->whereKey($guest->getKey())->lockForUpdate()->first();
            $rating = TastingEventRating::query()->firstOrCreate(['tasting_event_bottle_id' => $item->id, 'guest_id' => $guest->id]);
            if ($rating->guest_tasting_id && $guest->tastings()->whereKey($rating->guest_tasting_id)->exists()) {
                return;
            }
            $tasting = $this->remember($guest, $event, $item, $rating->rating, $rating->comment, false);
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
     * « Enregistrer dans Mon carnet » depuis une participation sans compte : les verres dévoilés et appréciés sur cet
     * appareil sont copiés dans le carnet choisi, toujours en privé. La participation de l'appareil reste intacte et
     * n'est jamais reliée au compte. Un verre que l'invité a déjà apprécié avec son compte garde cette appréciation.
     */
    public function deviceToNotebook(TastingEventDevice $p, Guest $guest): void
    {
        DB::transaction(function () use ($p, $guest) {
            Guest::query()->whereKey($guest->getKey())->lockForUpdate()->first();
            foreach ($p->event->items()->with(['ratings' => fn ($q) => $q->where('guest_id', $guest->id), 'deviceRatings' => fn ($q) => $q->where('device_id', $p->id)])->get() as $item) {
                $mine = $item->deviceRatings->first();
                if ($mine === null || ($mine->rating === null && $mine->comment === null) || $item->bottle_id === null || ! $p->event->isRevealed($item)) {
                    continue;
                }
                if (! $item->ratings->contains(fn (TastingEventRating $r) => $r->rating !== null || $r->comment !== null || $r->guest_tasting_id !== null)) {
                    $this->remember($guest, $p->event, $item, $mine->rating, $mine->comment, true);
                }
            }
        });
    }

    /** Souvenir d'un verre dans un carnet : un seul par verre et par invité, d'où qu'il vienne ; jamais modifié ensuite. */
    private function remember(Guest $guest, TastingEvent $event, TastingEventBottle $item, ?int $rating, ?string $comment, bool $private): GuestTasting
    {
        $today = Carbon::now('Europe/Zurich')->startOfDay();
        $day = $event->held_on && $event->held_on->lte($today) ? $event->held_on : $today;

        return $guest->tastings()->firstOrCreate(['client_key' => self::glassKey($event, $item)], [
            'uuid' => (string) Str::uuid7(), 'bottle_id' => $item->bottle_id, 'bottle_name' => $item->bottle_name,
            'tasted_on' => $day->format('Y-m-d'), 'rating' => $rating, 'comment' => $comment, 'is_private' => $private,
        ]);
    }

    private static function glassKey(TastingEvent $event, TastingEventBottle $item): string
    {
        return Uuid::uuid5(Uuid::NAMESPACE_URL, "degustation-organisee/{$event->uuid}/{$item->id}")->toString();
    }

    /** Cookie admis à au moins une dégustation, avec ou sans compte ; `$open` : dont l'accès n'est pas coupé. */
    public function knows(string $sessionHash, bool $open = false): bool
    {
        $admitted = fn ($q) => $q->when($open, fn ($q) => $q->whereNull('revoked_at')->whereHas('event', fn ($e) => $e->whereNull('access_closed_at')));

        return TastingEventSession::query()->where('session_hash', $sessionHash)->where('expires_at', '>', now())
            ->where(fn ($q) => $q->whereHas('device', $admitted)->orWhereHas('participant', $admitted))->exists();
    }

    /** @return Collection<int, TastingEventDevice> participations sans compte de cet appareil */
    public function ofDevice(string $sessionHash): Collection
    {
        return TastingEventDevice::query()->with('event')->whereHas('sessions', self::live($sessionHash))->get();
    }

    /** @return Collection<int, TastingEventParticipant> participations de ce compte ouvertes par un scan sur cet appareil */
    public function ofAccountHere(string $sessionHash, Guest $guest): Collection
    {
        return $guest->tastingParticipations()->with('event')->whereHas('sessions', self::live($sessionHash))->get();
    }

    private static function live(string $sessionHash): Closure
    {
        return fn ($q) => $q->where('session_hash', $sessionHash)->where('expires_at', '>', now());
    }

    /**
     * @param  Collection<int, TastingEventParticipant|TastingEventDevice>  $participants
     * @return list<array<string, mixed>>
     */
    public function summaries(Collection $participants): array
    {
        return $participants->filter(fn (TastingEventParticipant|TastingEventDevice $p) => $p->revoked_at === null && $p->event->access_closed_at === null)
            ->sortBy([
                fn ($a, $b) => ($b->event->held_on?->timestamp ?? PHP_INT_MIN) <=> ($a->event->held_on?->timestamp ?? PHP_INT_MIN),
                fn ($a, $b) => $b->event->id <=> $a->event->id,
            ])
            ->map(fn (TastingEventParticipant|TastingEventDevice $p) => self::summary($p->event) + ['account' => $p instanceof TastingEventParticipant, 'invited' => $p instanceof TastingEventParticipant && $p->pending])->values()->all();
    }

    /** @return array<string, mixed> */
    private static function summary(TastingEvent $e): array
    {
        return ['id' => $e->uuid, 'title' => $e->title, 'held_on' => $e->held_on?->toDateString(), 'theme' => $e->theme, 'mode' => $e->mode, 'status' => $e->status];
    }

    /**
     * @param  bool  $card  l'appareil a aussi accès à la carte : les fiches dévoilées peuvent y être ouvertes
     * @param  ?Guest  $guest  carnet ouvert ici : dit seulement si un verre de l'appareil y est déjà
     * @return array<string, mixed>
     */
    public function present(TastingEventParticipant|TastingEventDevice $p, bool $card, ?Guest $guest = null): array
    {
        $e = $p->event;
        $items = $e->items()->with(['bottle:id,uuid,status,published_at,draft_source', 'ratings', 'deviceRatings'])->get();
        $account = $p instanceof TastingEventParticipant;
        $kept = $account || $guest === null ? [] : $guest->tastings()->whereIn('client_key', $items->map(fn (TastingEventBottle $i) => self::glassKey($e, $i)))->pluck('client_key')->all();

        return self::summary($e) + [
            'participants' => $e->participants()->joined()->count() + $e->devices()->count(),
            'account' => $account,
            'name' => $account ? null : $p->display_name,
            'glasses' => $items->map(function (TastingEventBottle $i) use ($e, $p, $account, $kept, $card) {
                $mine = $account ? $i->ratings->firstWhere('guest_id', $p->guest_id) : $i->deviceRatings->firstWhere('device_id', $p->id);
                $revealed = $e->isRevealed($i);
                $glass = [
                    'position' => $i->position,
                    'revealed' => $revealed,
                    'rating' => $mine?->rating,
                    'comment' => $mine?->comment,
                    'in_notebook' => $account ? $mine?->guest_tasting_id !== null : in_array(self::glassKey($e, $i), $kept, true),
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
