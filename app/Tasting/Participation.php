<?php

namespace App\Tasting;

use App\Models\Bottle;
use App\Models\Guest;
use App\Models\GuestTasting;
use App\Models\TastingEvent;
use App\Models\TastingEventBottle;
use App\Models\TastingEventDevice;
use App\Models\TastingEventDeviceRating;
use App\Models\TastingEventLink;
use App\Models\TastingEventParticipant;
use App\Models\TastingEventRating;
use App\Models\TastingEventSession;
use App\Services\CardAccess;
use App\Support\Perceptions;
use Closure;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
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
                $p instanceof TastingEventParticipant && $this->arrived($p->setRelation('event', $event));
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
                $p instanceof TastingEventParticipant && $this->arrived($p->setRelation('event', $event));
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

    /** Invitation de l'hôte ouverte pour la première fois : elle vaut participation. Présent : venu pendant la dégustation. */
    public function arrived(TastingEventParticipant $p): void
    {
        $p->forceFill(($p->pending ? ['pending' => false, 'joined_at' => now()] : [])
            + ($p->present_at === null && $p->event->status === 'en_cours' ? ['present_at' => now()] : []));
        if ($p->isDirty()) {
            $p->save();
            // Arrivé en cours de route : ses verres entrent aussitôt dans son carnet.
            $this->fillNotebooks($p->event, $p);
        }
    }

    /** Vérifié à chaque lecture et à chaque écriture : une coupure agit immédiatement. */
    public static function ensureOpen(TastingEvent $event, TastingEventParticipant|TastingEventDevice $participant): void
    {
        if ($event->access_closed_at !== null || $participant->revoked_at !== null) {
            throw new HttpException(403, 'Ton hôte a fermé ton accès à cette dégustation.');
        }
    }

    /** @return array<string, mixed> repère du verre affiché chez l'invité : un ordre changé entre-temps ne vise pas une autre bouteille */
    public static function glassRules(): array
    {
        return ['glass' => ['sometimes', 'uuid']];
    }

    /** @return array<string, mixed> avis facultatif sur un verre ; `tasted` faux : verre non goûté */
    public static function ratingRules(): array
    {
        return [
            'rating' => ['nullable', 'integer', Rule::in(array_keys(GuestTasting::RATINGS))],
            'comment' => ['nullable', 'string', 'max:1000'],
            'tasted' => ['sometimes', 'boolean'],
        ] + self::glassRules() + Perceptions::rules();
    }

    /** @param  array<string, mixed>  $data */
    public function rate(TastingEventParticipant|TastingEventDevice $p, int $position, array $data): void
    {
        $event = $p->event;
        if ($event->status !== 'en_cours') {
            throw ValidationException::withMessages(['rating' => $event->isFinished() ? 'Dégustation terminée : les appréciations sont closes.' : 'La dégustation n’a pas encore commencé.']);
        }
        $item = $this->glass($event, $position, $data['glass'] ?? null);
        $comment = trim((string) ($data['comment'] ?? ''));
        $values = ($data['tasted'] ?? true)
            ? ['rating' => $data['rating'] ?? null, 'comment' => $comment === '' ? null : $comment, 'kept_out' => false]
                + (array_key_exists('perceptions', $data) ? ['perceptions' => Perceptions::clean($data['perceptions'])] : [])
            : ['rating' => null, 'comment' => null, 'perceptions' => null, 'kept_out' => true];
        if ($p instanceof TastingEventDevice) {
            $p->ratings()->updateOrCreate(['tasting_event_bottle_id' => $item->id], $values);

            return;
        }
        DB::transaction(function () use ($p, $item, $values, $event) {
            Guest::query()->whereKey($p->guest_id)->lockForUpdate()->first();
            $rating = TastingEventRating::query()->firstOrNew(['tasting_event_bottle_id' => $item->id, 'guest_id' => $p->guest_id]);
            $before = $rating->only(self::OPINION);
            $rating->fill($values)->save();
            // Verre déjà dans le carnet : même dégustation, donc même entrée. Ce que l'invité y a changé lui-même reste, et
            // une entrée montrée aux hôtes n'est plus complétée d'ici : la soirée ne livre pas d'avis avec un nom.
            $memory = $this->memory($p->guest, $event, $item);
            if ($memory !== null && $memory->planned) {
                if ($rating->kept_out && ! $memory->hasOpinion()) {
                    // Pas goûté : le verre prévu quitte le carnet.
                    $memory->delete();

                    return;
                }
                $rating->hasOpinion() && $memory->forceFill(['planned' => false])->save();
            }
            if ($memory !== null && $memory->is_private && ! $memory->shared_anonymously) {
                foreach (self::OPINION as $field) {
                    $memory->{$field} == $before[$field] && $memory->{$field} = $rating->{$field};
                }
                $memory->hasOpinion() && $memory->reviewed_at ??= now();
                $memory->save();
            }
            if ($memory === null && $rating->hasOpinion() && $event->isRevealed($item)) {
                // Écarté puis apprécié : le verre revient avec son avis.
                $this->note($p->guest, $event, $item);
            }
        });
    }

    /** Avis porté par un verre, repris tel quel dans le carnet. */
    private const OPINION = ['rating', 'comment', 'perceptions'];

    /**
     * Rattachement explicite d'un verre dévoilé au carnet (CDC §5), daté du jour de l'événement. Répété, il ne crée
     * rien de plus.
     */
    public function toNotebook(TastingEventParticipant $p, Guest $guest, int $position, ?string $key = null): void
    {
        $this->keep($p->event, $guest, $this->glass($p->event, $position, $key));
    }

    private function keep(TastingEvent $event, Guest $guest, TastingEventBottle $item): void
    {
        if (! $event->isRevealed($item) || $item->bottle_id === null) {
            throw ValidationException::withMessages(['position' => 'Ce verre n’est pas encore dévoilé.']);
        }
        DB::transaction(function () use ($guest, $item, $event) {
            Guest::query()->whereKey($guest->getKey())->lockForUpdate()->first();
            $this->note($guest, $event, $item);
        });
    }

    /** Tous les verres dévoilés de l'invité, d'un seul geste : appréciés, ou simplement servis une fois la dégustation finie. */
    public function allToNotebook(TastingEventParticipant $p, Guest $guest): void
    {
        foreach ($p->event->items()->with(['ratings' => fn ($q) => $q->where('guest_id', $guest->id)])->get() as $item) {
            if ($item->bottle_id !== null && $p->event->isRevealed($item) && self::counts($p->event, $item, $item->ratings->first())) {
                $this->keep($p->event, $guest, $item);
            }
        }
    }

    /** Verre à garder : apprécié, ou servi dans une dégustation finie ; jamais un verre écarté par l'invité. */
    private static function counts(TastingEvent $event, TastingEventBottle $item, TastingEventRating|TastingEventDeviceRating|null $mine): bool
    {
        return ! $mine?->kept_out && ($mine?->hasOpinion() || ($event->isFinished() && $event->wasServed($item)));
    }

    /**
     * Carnets des participants identifiés (décision 0076), à appeler après tout changement de l'événement ou d'un accès :
     *  - dès le début, chaque verre dévoilé y entre comme « Prévu », jamais compté comme dégusté sans avis ;
     *  - à la fin, les verres réellement servis de ceux qui sont venus deviennent « À évaluer » ; les autres restent prévus.
     * Un verre masqué n'y figure pas avant sa révélation. Répété, rien n'est doublé ; un souvenir supprimé ou un verre non
     * goûté ne revient pas ; un accès coupé ou une invitation jamais ouverte ne reçoit rien. Toujours en privé.
     */
    public function fillNotebooks(TastingEvent $event, ?TastingEventParticipant $only = null): void
    {
        if ($event->status === 'brouillon' || $event->access_closed_at !== null) {
            return;
        }
        $done = $event->isFinished();
        $people = $event->participants()->joined()->whereNull('revoked_at')->when($only, fn ($q) => $q->whereKey($only->id))
            ->when($done, fn ($q) => $q->whereNotNull('present_at')->whereNull('noted_at'))->with('guest')->get();
        if ($people->isEmpty()) {
            return;
        }
        $items = $event->items()->with('ratings')->get()->filter(fn (TastingEventBottle $i) => $event->isRevealed($i));
        foreach ($people as $p) {
            DB::transaction(function () use ($p, $event, $items, $done) {
                Guest::query()->whereKey($p->guest_id)->lockForUpdate()->first();
                foreach ($items as $item) {
                    $mine = $item->ratings->firstWhere('guest_id', $p->guest_id);
                    if ($mine?->kept_out || (! $done && $mine?->guest_tasting_id !== null)) {
                        continue;
                    }
                    $this->note($p->guest, $event, $item, $p->present_at, $done && $event->wasServed($item));
                }
                $done && $p->forceFill(['noted_at' => now()])->save();
            });
        }
    }

    /** Participant que `fillNotebooks` sert vraiment : pas avant le début, ni celui qui n'est venu qu'après la fin. */
    private static function filled(TastingEventParticipant $p): bool
    {
        $e = $p->event;

        return $e->status !== 'brouillon' && $e->access_closed_at === null && ! $p->pending && $p->revoked_at === null && (! $e->isFinished() || $p->noted_at !== null);
    }

    /**
     * Fin de la dégustation, avant que tout soit dévoilé : aux verres où l'hôte est passé s'ajoutent ceux qu'il a révélés et
     * ceux dont quelqu'un a donné son avis. L'ordre n'est pas une preuve ; le reste n'est pas supposé bu.
     */
    public function markServed(TastingEvent $event): void
    {
        $items = $event->items()->with(['ratings', 'deviceRatings'])->get();
        foreach ($items as $i) {
            if ($i->served_at === null && ($i->revealed_at !== null || $i->ratings->toBase()->merge($i->deviceRatings)->contains(fn ($r) => $r->hasOpinion()))) {
                $i->update(['served_at' => now()]);
            }
        }
    }

    /** Verre retiré ou masqué de nouveau : les entrées encore « Prévu » disparaissent, jamais un avis ni un verre goûté. */
    public function withdraw(TastingEventBottle $item): void
    {
        $planned = GuestTasting::query()->where('planned', true)->whereIn('id', $item->ratings()->whereNotNull('guest_tasting_id')->select('guest_tasting_id'))->get();
        $planned->reject(fn (GuestTasting $t) => $t->hasOpinion())->each->delete();
    }

    /** Verre d'un compte noté dans son carnet, avec l'avis donné pendant la soirée ; toujours en privé. */
    private function note(Guest $guest, TastingEvent $event, TastingEventBottle $item, ?Carbon $came = null, bool $tasted = true): void
    {
        $rating = TastingEventRating::query()->firstOrCreate(['tasting_event_bottle_id' => $item->id, 'guest_id' => $guest->id]);
        $tasting = $this->remember($guest, $event, $item, $rating, $came, $tasted || $rating->hasOpinion());
        $rating->forceFill(['guest_tasting_id' => $tasting->id, 'kept_out' => false])->save();
    }

    /**
     * « Enregistrer dans Mon carnet » depuis une participation sans compte : les verres dévoilés de cet appareil,
     * appréciés ou servis dans une dégustation finie, sont copiés dans le carnet choisi, toujours en privé. La participation de l'appareil reste intacte et
     * n'est jamais reliée au compte. Un verre que l'invité a déjà apprécié avec son compte garde cette appréciation.
     */
    public function deviceToNotebook(TastingEventDevice $p, Guest $guest): void
    {
        DB::transaction(function () use ($p, $guest) {
            Guest::query()->whereKey($guest->getKey())->lockForUpdate()->first();
            foreach ($p->event->items()->with(['ratings' => fn ($q) => $q->where('guest_id', $guest->id), 'deviceRatings' => fn ($q) => $q->where('device_id', $p->id)])->get() as $item) {
                $mine = $item->deviceRatings->first();
                if ($item->bottle_id !== null && $p->event->isRevealed($item) && self::counts($p->event, $item, $mine) && ! $item->ratings->first()?->hasOpinion()) {
                    $this->remember($guest, $p->event, $item, $mine, $p->created_at);
                }
            }
        });
    }

    /**
     * Souvenir d'un verre dans un carnet : un seul par verre et par invité, d'où qu'il vienne. « J'ai dégusté » du même
     * jour sur la même bouteille est cette même dégustation, sauf s'il vient d'une autre soirée. Un avis déjà écrit
     * n'est jamais remplacé ; un souvenir encore sans avis reçoit celui de la soirée. Seule une évaluation donnée
     * par l'invité dans son carnet est montrée aux hôtes, jamais ce rattachement.
     */
    private function remember(Guest $guest, TastingEvent $event, TastingEventBottle $item, TastingEventRating|TastingEventDeviceRating|null $mine, ?Carbon $came = null, bool $tasted = true): GuestTasting
    {
        $today = Carbon::now('Europe/Zurich')->startOfDay();
        $day = $event->held_on && $event->held_on->lte($today) ? $event->held_on : ($came?->copy()->setTimezone('Europe/Zurich') ?? $today);
        $opinion = $mine?->hasOpinion() ? $mine->only(self::OPINION) + ['reviewed_at' => $mine->updated_at] : [];

        $tasting = $this->memory($guest, $event, $item);
        if ($tasting === null && $item->bottle_id !== null) {
            // « Autre dégustation » reste la sienne. Clé de version 5 : souvenir d'une autre soirée, enregistré avant que son origine soit gardée.
            $tasting = $guest->tastings()->where('bottle_id', $item->bottle_id)->whereDate('tasted_on', $day->format('Y-m-d'))
                ->whereNull('event_glass')->where('separate', false)->where('client_key', 'not like', '________-____-5%')->orderByDesc('id')->first();
        }
        if ($tasting === null) {
            return $guest->tastings()->create([
                'uuid' => (string) Str::uuid7(), 'client_key' => self::glassKey($event, $item), 'event_glass' => self::glassKey($event, $item), 'event_title' => $event->title, 'event_uuid' => $event->uuid,
                'bottle_id' => $item->bottle_id, 'bottle_name' => $item->bottle_name, 'tasted_on' => $day->format('Y-m-d'), 'is_private' => true, 'planned' => ! $tasted,
            ] + $opinion);
        }
        $tasting->fill(['event_glass' => self::glassKey($event, $item), 'event_title' => $event->title, 'event_uuid' => $event->uuid] + ($tasted ? ['planned' => false] : []));
        if ($opinion !== [] && ! $tasting->hasOpinion() && ! $tasting->shared_anonymously) {
            // L'avis d'une soirée n'est jamais montré avec son auteur sans son geste.
            $tasting->fill($opinion + ['is_private' => true]);
        }
        $tasting->save();

        return $tasting;
    }

    /** Souvenir de ce verre dans ce carnet, ou null. */
    private function memory(Guest $guest, TastingEvent $event, TastingEventBottle $item): ?GuestTasting
    {
        $key = self::glassKey($event, $item);

        return $guest->tastings()->where(fn ($q) => $q->where('event_glass', $key)->orWhere('client_key', $key))->orderByRaw('event_glass is null')->first();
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

    /**
     * Photo d'une bouteille vue par une dégustation (décision 0069) : seulement un verre dévoilé d'une participation
     * encore ouverte de cet appareil, jamais par le seul identifiant de l'image.
     */
    public function shows(string $sessionHash, ?Guest $guest, Bottle $bottle): bool
    {
        $own = $this->ofDevice($sessionHash)->toBase();
        if ($guest !== null) {
            $own = $own->concat($guest->tastingParticipations()->with('event')->get());
        }

        return $own->contains(function (TastingEventParticipant|TastingEventDevice $p) use ($bottle) {
            $item = $p->revoked_at === null && $p->event->access_closed_at === null ? $p->event->items()->where('bottle_id', $bottle->id)->first() : null;

            return $item !== null && $p->event->isRevealed($item);
        });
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
        $items = $e->items()->with(['bottle', 'ratings', 'deviceRatings'])->get();
        // Fiche lue pour les seuls verres dévoilés : rien d'un verre masqué ne passe par ici.
        EloquentCollection::make($items->filter(fn (TastingEventBottle $i) => $e->isRevealed($i))->pluck('bottle')->filter())->load(TastingSheet::WITH);
        $people = $e->participants()->joined()->count() + $e->devices()->count();
        $account = $p instanceof TastingEventParticipant;
        $keys = $items->map(fn (TastingEventBottle $i) => self::glassKey($e, $i));
        $kept = ($account ? $p->guest : $guest)?->tastings()->where(fn ($q) => $q->whereIn('event_glass', $keys)->orWhereIn('client_key', $keys))
            ->get(['event_glass', 'client_key'])->flatMap(fn (GuestTasting $t) => [$t->event_glass, $t->client_key])->all() ?? [];

        return self::summary($e) + [
            'participants' => $people,
            // Verre en cours choisi par l'hôte : un numéro, jamais une identité.
            'current' => $e->currentGlass($items)?->position,
            'account' => $account,
            'name' => $account ? null : $p->display_name,
            'axes' => Perceptions::axes(),
            // Ses verres entrent d'eux-mêmes dans son carnet (décision 0076) : rien à ajouter à la main.
            'auto_notebook' => $account && self::filled($p),
            'glasses' => $items->map(function (TastingEventBottle $i) use ($e, $p, $account, $kept, $card, $people) {
                $mine = $account ? $i->ratings->firstWhere('guest_id', $p->guest_id) : $i->deviceRatings->firstWhere('device_id', $p->id);
                $revealed = $e->isRevealed($i);
                $glass = [
                    'position' => $i->position,
                    'key' => self::glassKey($e, $i),
                    'revealed' => $revealed,
                    'rating' => $mine?->rating,
                    'comment' => $mine?->comment,
                    'perceptions' => (object) ($mine?->perceptions ?? []),
                    // Écarté par l'invité : verre non goûté.
                    'skipped' => (bool) $mine?->kept_out && ! $mine->hasOpinion(),
                    // Fin de soirée : un verre seulement prévu n'est jamais présenté comme dégusté.
                    'served' => $e->isFinished() && $e->wasServed($i),
                    'in_notebook' => in_array(self::glassKey($e, $i), $kept, true),
                ];
                if ($revealed) {
                    // Nom figé ; identifiant seulement si la fiche est encore sur la carte et que l'appareil y a accès.
                    $glass['name'] = $i->bottle_name;
                    $glass['bottle'] = $card && $i->bottle?->isOnCard() ? $i->bottle->uuid : null;
                    $glass['can_add'] = $i->bottle_id !== null;
                    $glass['sheet'] = $i->bottle?->isOnCard() ? TastingSheet::of($i->bottle) : null;
                }
                // Résultats du groupe, quand l'hôte les montre. Pendant la dégustation, jamais avant son propre avis : « pas goûté » n'en est pas un.
                if ($e->showsResults() && ($e->isFinished() || $mine?->hasOpinion())) {
                    $glass['results'] = TastingResults::forGuests($i, $people, $e->isFinished());
                }

                return $glass;
            })->values(),
        ];
    }

    private function glass(TastingEvent $event, int $position, ?string $key = null): TastingEventBottle
    {
        $item = $event->items()->where('position', $position)->first();
        abort_if($item === null, 404);
        if ($key !== null && $key !== self::glassKey($event, $item)) {
            throw ValidationException::withMessages(['glass' => 'L’ordre des verres vient de changer. Actualise avant d’enregistrer.']);
        }

        return $item;
    }

    private static function refuse(string $message): ValidationException
    {
        return ValidationException::withMessages(['token' => $message]);
    }
}
