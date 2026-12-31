<?php

namespace App\Http\Controllers\Card;

use App\Advice\GuestAiQuota;
use App\Advice\GuestTasteProfile;
use App\Advice\LiveAdvice;
use App\Advice\TasteInsight;
use App\Ai\AiUsage;
use App\Ai\Live\LiveEngine;
use App\Http\Controllers\Controller;
use App\Models\AnonymousReview;
use App\Models\AromaFamily;
use App\Models\Axis;
use App\Models\Bottle;
use App\Models\Category;
use App\Models\Guest;
use App\Models\GuestFavorite;
use App\Models\GuestTasting;
use App\Models\TasteEnrichment;
use App\Models\TastingEventRating;
use App\Services\CardAccess;
use App\Services\TastingInput;
use App\Support\WriteLock;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Mon carnet (lot 3c, décision 0021) : dégustations et favoris de l'invité identifié.
 *
 * - Chaque requête est limitée aux données de l'invité de la session (`guest.identity`) :
 *   l'UUID d'une dégustation d'autrui répond 404, comme un UUID inexistant.
 * - On n'ajoute une dégustation ou un favori que sur une référence actuellement à la carte ;
 *   les souvenirs déjà enregistrés restent visibles quand la référence est terminée ou retirée.
 * - Aucune donnée privée de la collection n'est exposée : nom conservé et état (à la carte, terminée).
 */
class NotebookController extends Controller
{
    /** Envoyé par les pages qui disent, avant l'enregistrement, ce que les hôtes verront (décision 0094). */
    private const array INFORMED = ['informed' => ['sometimes', 'boolean']];

    public function index(Request $request): JsonResponse
    {
        $guest = $this->guest($request);

        return response()->json($this->snapshot($guest));
    }

    public function store(Request $request): JsonResponse
    {
        $guest = $this->guest($request);
        $data = $request->validate(TastingInput::strictRules() + self::INFORMED + [
            'bottle' => ['required', 'uuid'],
            'client_key' => ['required', 'uuid'],
            // Autre dégustation de la même bouteille le même jour, voulue comme telle.
            'separate' => ['sometimes', 'boolean'],
        ]);

        $bottle = $this->onCard($data['bottle']);

        // Soumission répétée (même clé d'appareil) : la dégustation existante est rendue, sans doublon.
        $existing = $this->sent($guest, $data['client_key']);
        if ($existing) {
            return response()->json(['tasting' => $this->present($existing->load('bottle'))]);
        }

        $tasting = DB::transaction(function () use ($guest, $bottle, $data) {
            Guest::query()->whereKey($guest->getKey())->lockForUpdate()->first();
            $again = $this->sent($guest, $data['client_key']);
            if ($again === null && ! ($data['separate'] ?? false)) {
                $again = $this->complete($guest, $bottle, $data);
            }

            return $again ?? $guest->tastings()->create([
                'uuid' => (string) Str::uuid7(),
                'bottle_id' => $bottle->id,
                'bottle_name' => $bottle->name,
                'client_key' => $data['client_key'],
                'separate' => $data['separate'] ?? false,
                // Une bouteille gardée sans avis n'est pas une évaluation : rien à montrer aux hôtes (décision 0094).
                'is_private' => self::reviewed($data) === null,
                'reviewed_at' => self::reviewed($data),
            ] + TastingInput::values($data));
        });

        return response()->json(['tasting' => $this->present($tasting->load('bottle'))], $tasting->wasRecentlyCreated ? 201 : 200);
    }

    /** Dégustation déjà créée ou complétée par ce même envoi. */
    private function sent(Guest $guest, string $key): ?GuestTasting
    {
        return $guest->tastings()->where(fn ($q) => $q->where('client_key', $key)->orWhere('completion_key', $key))->first();
    }

    /**
     * Même bouteille, même jour, entrée encore « À évaluer » : c'est elle qui reçoit l'avis, sans doublon. S'il y en a
     * plusieurs (deux soirées distinctes), rien n'est deviné. Évaluée ici pour la première fois, elle devient visible des hôtes.
     *
     * @param  array<string, mixed>  $data
     */
    private function complete(Guest $guest, Bottle $bottle, array $data): ?GuestTasting
    {
        $waiting = $guest->tastings()->where('bottle_id', $bottle->id)->whereDate('tasted_on', $data['tasted_on'])->where('shared_anonymously', false)
            ->get()->reject(fn (GuestTasting $t) => $t->hasOpinion());
        if ($waiting->count() !== 1) {
            return null;
        }
        $tasting = $waiting->first();
        $tasting->fill(TastingInput::values($data) + ['planned' => false, 'completion_key' => $data['client_key'], 'reviewed_at' => self::reviewed($data)]);
        // Une page d'avant la décision 0094 n'a pas annoncé que l'avis serait vu : l'entrée garde sa visibilité.
        if (self::reviewed($data) === null || ($data['informed'] ?? false)) {
            $tasting->is_private = self::reviewed($data) === null;
        }
        $tasting->save();

        return $tasting;
    }

    /** @param  array<string, mixed>  $data */
    private static function reviewed(array $data): ?Carbon
    {
        return (new GuestTasting(TastingInput::values($data)))->hasOpinion() ? now() : null;
    }

    /**
     * Rattachement des souvenirs gardés sur l'appareil avant l'inscription ou la connexion (décision 0056).
     * Idempotent : la clé d'appareil identifie chaque dégustation. Une référence qui n'est plus à la carte est gardée
     * sous le nom que l'appareil connaissait, sans rien chercher ni révéler. Une dégustation déjà transmise
     * anonymement est marquée comme telle. Tout ce qui est rattaché reste privé : sauvegarder n'est pas partager, et
     * une évaluation nouvelle a déjà été transmise sans nom par l'appareil (décision 0094).
     */
    public function attach(Request $request): JsonResponse
    {
        $guest = $this->guest($request);
        $data = $request->validate(TastingInput::rules('tastings.*.') + [
            'tastings' => ['present', 'array', 'max:50'],
            'tastings.*.flavors.*' => ['string', 'max:60'],
            'tastings.*.key' => ['required', 'uuid', 'distinct'],
            'tastings.*.bottle' => ['required', 'uuid'],
            'tastings.*.name' => ['required', 'string', 'max:200'],
            'tastings.*.secret' => ['nullable', 'string', 'regex:/\A[A-Za-z0-9_-]{43}\z/'],
            'favorites' => ['present', 'array', 'max:200'],
            'favorites.*.id' => ['required', 'uuid', 'distinct'],
            'favorites.*.name' => ['required', 'string', 'max:200'],
        ]);
        $families = AromaFamily::query()->pluck('key')->all();

        DB::transaction(function () use ($guest, $data, $families) {
            Guest::query()->whereKey($guest->getKey())->lockForUpdate()->first();
            $known = $guest->tastings()->whereIn('client_key', array_column($data['tastings'], 'key'))->pluck('client_key')->all();
            $bottles = Bottle::query()->onCard()->whereIn('uuid', [...array_column($data['tastings'], 'bottle'), ...array_column($data['favorites'], 'id')])->get()->keyBy('uuid');

            foreach ($data['tastings'] as $t) {
                if (in_array($t['key'], $known, true)) {
                    continue;
                }
                // Une saveur retirée du référentiel depuis la saisie est ignorée plutôt que de bloquer le rattachement.
                $t['flavors'] = array_values(array_unique(array_intersect($t['flavors'] ?? [], $families)));
                $bottle = $bottles->get($t['bottle']);
                $guest->tastings()->create([
                    'uuid' => (string) Str::uuid7(),
                    'bottle_id' => $bottle?->id,
                    'bottle_name' => $bottle?->name ?? trim($t['name']),
                    'client_key' => $t['key'],
                    'is_private' => true,
                    'shared_anonymously' => isset($t['secret']),
                    'anonymous_review_id' => isset($t['secret']) ? $this->freeReview($t['key'], $t['secret']) : null,
                ] + TastingInput::values($t))
                    // L'avis transmis et le souvenir disent la même chose, même si une correction n'était pas arrivée.
                    ->anonymousReview?->fill(TastingInput::values($t))->save();
            }

            // Déjà favori : par la clé de l'appareil, ou parce que l'invité l'a lui-même enregistré dans son carnet.
            $mine = $guest->favorites()->with('bottle:id,uuid')->get();
            $kept = [...$mine->pluck('client_key')->filter()->all(), ...$mine->pluck('bottle.uuid')->filter()->all()];
            foreach ($data['favorites'] as $f) {
                if (in_array($f['id'], $kept, true)) {
                    continue;
                }
                $bottle = $bottles->get($f['id']);
                $guest->favorites()->create([
                    'uuid' => (string) Str::uuid7(),
                    'bottle_id' => $bottle?->id,
                    'bottle_name' => $bottle?->name ?? trim($f['name']),
                    'client_key' => $f['id'],
                    'is_private' => true,
                ]);
            }
        });

        return response()->json(['ok' => true]);
    }

    /** Page chargée avant la décision 0094, qui promet le contraire de ce qui serait fait : son message d'erreur est le seul moyen de le dire. */
    private static function outdated(string $field, string $message): ValidationException
    {
        return ValidationException::withMessages([$field => $message]);
    }

    /** Avis anonyme de cette clé, prouvé par son secret et pas encore rattaché ; null sinon. */
    private function freeReview(string $key, string $secret): ?int
    {
        $review = AnonymousReview::query()->where('client_key', $key)->lockForUpdate()->first();
        if ($review === null || ! hash_equals($review->secret_hash, CardAccess::hash($secret))) {
            return null;
        }

        return GuestTasting::query()->where('anonymous_review_id', $review->id)->exists() ? null : $review->id;
    }

    public function update(Request $request, string $tasting): JsonResponse
    {
        $model = $this->own($request, $tasting);
        // `informed` : page qui annonce, avant d'enregistrer, que les hôtes voient l'avis (décision 0094). `private` : choix des
        // pages d'avant, suivi s'il montre l'avis ou le laisse privé ; s'il promet de cacher ce qui serait visible, rien n'est enregistré.
        $data = $request->validate(TastingInput::strictRules() + self::INFORMED + ['private' => ['sometimes', 'boolean']]);
        $informed = $data['informed'] ?? false;
        $asked = $informed ? null : ($data['private'] ?? null);
        DB::transaction(function () use ($model, $data, $informed, $asked) {
            $evaluated = $model->hasOpinion();
            // Enregistrée par l'invité : ce verre prévu est bien une dégustation.
            $model->fill(TastingInput::values($data) + ['planned' => false]);
            if (! $model->shared_anonymously) {
                if ($asked === true && $model->hasOpinion() && (! $evaluated || ! $model->is_private)) {
                    throw self::outdated('private', 'Les évaluations sont maintenant visibles par les hôtes. Recharge la page avant d’enregistrer celle-ci.');
                }
                $model->is_private = match (true) {
                    ! $model->hasOpinion() => true,
                    // Première évaluation, donnée en sachant que les hôtes la voient ; ou choix explicite de la montrer.
                    ! $evaluated && $informed, $asked === false => false,
                    // Déjà évaluée : ce qui était privé le reste, ce qui était visible aussi.
                    default => $model->is_private,
                };
            }
            $model->reviewed_at = $model->hasOpinion() ? ($model->reviewed_at ?? now()) : null;
            $model->save();
            // Avis déjà transmis anonymement : il suit la dégustation, toujours sans identité.
            $model->anonymousReview?->fill(TastingInput::values($data))->save();
        });

        return response()->json(['tasting' => $this->present($model->load('bottle'))]);
    }

    public function destroy(Request $request, string $tasting): JsonResponse
    {
        $model = $this->own($request, $tasting);
        DB::transaction(function () use ($model) {
            $review = $model->anonymousReview;
            // Supprimé pendant la soirée : sa fin ne le recrée pas.
            TastingEventRating::query()->where('guest_tasting_id', $model->id)->update(['kept_out' => true]);
            $model->delete();
            $review?->delete();
        });

        return response()->json(['ok' => true]);
    }

    public function favorite(Request $request, string $bottle): JsonResponse
    {
        $guest = $this->guest($request);
        $model = $this->onCard($bottle);
        DB::transaction(function () use ($guest, $model) {
            Guest::query()->whereKey($guest->getKey())->lockForUpdate()->first();
            if (! $guest->favorites()->where('bottle_id', $model->id)->exists()) {
                $guest->favorites()->create(['uuid' => (string) Str::uuid7(), 'bottle_id' => $model->id, 'bottle_name' => $model->name]);
            }
        });

        return response()->json(['ok' => true]);
    }

    /** Retrait depuis la fiche (référence à la carte, par son identifiant public). */
    public function unfavorite(Request $request, string $bottle): JsonResponse
    {
        $guest = $this->guest($request);
        $model = $this->onCard($bottle);
        $guest->favorites()->where('bottle_id', $model->id)->delete();

        return response()->json(['ok' => true]);
    }

    /** Retrait depuis le carnet, par l'identifiant propre du favori (aussi pour une référence hors carte). */
    public function destroyFavorite(Request $request, string $favorite): JsonResponse
    {
        $deleted = $this->guest($request)->favorites()->where('uuid', $favorite)->delete();
        abort_if($deleted === 0, 404);

        return response()->json(['ok' => true]);
    }

    /** Profil gustatif (décisions 0061 et 0094) : actif par défaut et visible des hôtes, désactivable ; une désactivation est toujours respectée. */
    public function profile(Request $request): JsonResponse
    {
        $guest = $this->guest($request);
        $slug = $request->validate(['type' => ['nullable', 'string', 'max:80']])['type'] ?? null;
        if ($slug === null) {
            return response()->json($this->presentProfile($guest));
        }
        // Vue par type de spiritueux (décision 0082) : ses propres avis seulement ; ni les réglages ni les corrections ne changent.
        $category = Category::query()->whereNull('parent_id')->where('slug', $slug)->first();
        abort_if($category === null, 404);
        $profile = $this->presentProfile($guest, $category);

        return response()->json($profile['enabled'] ? $profile + ['type' => ['key' => $category->slug, 'label' => $category->name, 'min' => GuestTasteProfile::CATEGORY_MIN]] : $profile);
    }

    public function updateProfile(Request $request): JsonResponse
    {
        $guest = $this->guest($request);
        $axes = Axis::query()->pluck('key')->all();
        $data = $request->validate([
            'enabled' => ['required', 'boolean'],
            // `true` valide un profil gardé privé jusque-là. `false`, choix des pages d'avant la décision 0094, laisse privé ce qui
            // l'est ; s'il promet de cacher un profil qui serait visible, rien n'est enregistré.
            'shared' => ['sometimes', 'boolean'],
            'corrections' => ['nullable', 'array', 'max:'.count($axes)],
            'corrections.*' => [Rule::in(GuestTasteProfile::CORRECTIONS)],
        ] + self::INFORMED);
        $corrections = $data['corrections'] ?? [];
        $unknown = array_diff(array_keys($corrections), $axes);
        if ($unknown !== []) {
            throw ValidationException::withMessages(['corrections' => 'Caractéristique inconnue.']);
        }
        $corrections = array_map(fn ($v) => $v === 'ignore' ? 'ignore' : (int) $v, $corrections);

        // Un profil activé est visible des hôtes. Un profil déjà actif mais gardé privé le reste jusqu'à un geste explicite.
        $was = $guest->profile;
        $informed = $data['informed'] ?? false;
        $shared = $data['enabled'] && (($informed && $was !== null && ! $was->enabled) || ($data['shared'] ?? false) || $was?->shared);
        if (! $informed && $data['enabled'] && ($data['shared'] ?? null) === false && ($was?->shared || ($was !== null && ! $was->enabled))) {
            throw self::outdated('shared', 'Un profil actif est maintenant visible par les hôtes. Recharge la page avant de changer ce réglage.');
        }

        // Désactiver efface aussi les corrections : aucune donnée de profil n'est gardée sans usage.
        $guest->profile()->updateOrCreate([], [
            'enabled' => $data['enabled'],
            'corrections' => $data['enabled'] && $corrections ? $corrections : null,
            'shared' => $shared,
        ]);
        if (! $data['enabled']) {
            $guest->tasteEnrichments()->delete();
        }

        return response()->json($this->presentProfile($guest->refresh()));
    }

    /**
     * « Approfondir avec Charles » (décision 0096), à la demande de l'invité : une analyse par nouvelle évaluation marquée. Le
     * droit est lu et consommé ici, jamais dans la page. Hors du verrou des écritures : l'appel ne bloque personne.
     */
    public function analyseProfile(Request $request, LiveAdvice $advice, LiveEngine $engine): JsonResponse
    {
        abort_unless(config('entretemps.guest_ai.enabled'), 404);
        $guest = $this->guest($request);
        if (! $guest->profile?->enabled || ! $guest->profile->shared) {
            return response()->json(['message' => 'Active ou valide d’abord ton profil gustatif.'], 409);
        }
        // Double clic, second onglet, second appareil : une seule analyse à la fois par carnet.
        $lock = Cache::lock('analyse-profil:'.$guest->id, 120);
        if (! $lock->get()) {
            return response()->json(['message' => 'Ton analyse est déjà en cours : elle arrive.'], 409);
        }
        try {
            // Déjà faite, y compris par la demande précédente : elle est rendue telle quelle, sans nouvel appel.
            if (! TasteInsight::pending($guest)) {
                return response()->json($this->presentProfile($guest));
            }
            $kind = AiUsage::cardProfile();
            if (! $engine->state(AiUsage::forKind($kind))->available()) {
                return response()->json(['message' => config('entretemps.sommelier.name').' n’est pas disponible pour le moment. Ton profil, lui, continue de se mettre à jour.'], 503);
            }
            $snapshot = TasteInsight::snapshot($guest);
            if ($snapshot['subjects'] === []) {
                return response()->json(['message' => 'Tes bouteilles notées n’ont pas encore de profil décrit : rien à analyser.'], 409);
            }
            if ($kind === AiUsage::GUEST_PROFILE && ($refused = GuestAiQuota::take($request)) !== null) {
                return $refused;
            }
            $insights = $advice->onGuestProfile($snapshot, $kind);
            // Sans analyse valide et gardée, le droit reste : l'invité peut redemander.
            if ($insights === [] || ! WriteLock::acquire()) {
                return response()->json(['message' => config('entretemps.sommelier.name').' n’a pas pu terminer ton analyse. Rien n’est perdu : réessaie dans un instant.'], 503);
            }
            try {
                $kept = DB::transaction(function () use ($guest, $insights, $snapshot) {
                    // Profil désactivé ou carnet supprimé pendant l'appel : rien n'est gardé.
                    $fresh = Guest::query()->whereKey($guest->id)->lockForUpdate()->first();
                    if (! $fresh?->profile()->first()?->enabled) {
                        return false;
                    }
                    // Un périmètre sans réponse exploitable garde son analyse précédente, relue face aux avis du moment.
                    TasteInsight::store($fresh, $insights, $snapshot['proofs']);
                    // Seulement les évaluations parties : une autre, enregistrée entre-temps, reste à analyser.
                    $fresh->tastings()->whereIn('id', $snapshot['tastings'])->toBase()->update(['analysed_at' => now()]);

                    return true;
                });
            } finally {
                WriteLock::release();
            }

            return $kept ? response()->json($this->presentProfile($guest->refresh())) : response()->json(['message' => 'Ton profil a été désactivé entre-temps : rien n’a été gardé.'], 409);
        } finally {
            $lock->release();
        }
    }

    /** @return array<string, mixed> */
    private function presentProfile(Guest $guest, ?Category $category = null): array
    {
        $settings = $guest->profile;
        // Sans réglage enregistré (carnet antérieur à la décision 0061) : actif pour l'invité, mais pas montré aux
        // hôtes, car il n'en a pas été informé à l'inscription.
        if ($settings !== null && ! $settings->enabled) {
            return ['enabled' => false];
        }

        // Niveaux propres aux types assez étayés : « Me conseiller » compare chaque bouteille au goût pour son type (0083).
        $types = $category === null ? ['by_type' => (object) array_map(fn (array $l) => (object) $l, GuestTasteProfile::levels($guest, $settings->corrections ?? [])['types'])] : [];

        // Bouton d'analyse : une nouvelle évaluation à comprendre, un profil validé et un moteur qui peut répondre.
        $deepen = $settings?->shared && config('entretemps.guest_ai.enabled') && TasteInsight::pending($guest)
            && app(LiveEngine::class)->state(AiUsage::forKind(AiUsage::cardProfile()))->available();

        return ['enabled' => true, 'shared' => (bool) $settings?->shared, 'can_deepen' => (bool) $deepen] + $types + GuestTasteProfile::build($guest, $settings->corrections ?? [], category: $category);
    }

    /** Export personnel (CDC §5 : export et suppression par utilisateur). */
    public function export(Request $request): Response
    {
        $guest = $this->guest($request);
        $payload = [
            'format' => 'entre-temps-mon-carnet',
            'version' => 1,
            'exported_at' => now()->toIso8601String(),
            'email' => $guest->email,
        ] + $this->snapshot($guest) + [
            'profile' => ['enabled' => (bool) ($guest->profile?->enabled ?? true), 'shared' => (bool) $guest->profile?->shared, 'corrections' => $guest->profile?->corrections ?? [],
                'analyses' => $guest->tasteEnrichments()->orderBy('id')->get()->map(fn (TasteEnrichment $e) => ['scope' => $e->scope, 'at' => $e->updated_at->toIso8601String()] + array_diff_key($e->data, ['facts' => 1]))->all()],
        ];

        return response()->json($payload, 200, [
            'Content-Disposition' => 'attachment; filename="mon-carnet-entre-temps.json"',
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /** @return array{tastings: list<array<string, mixed>>, favorites: list<array<string, mixed>>, ratings: array<int, string>} */
    private function snapshot(Guest $guest): array
    {
        $tastings = $guest->tastings()->with('bottle')->orderByDesc('tasted_on')->orderByDesc('id')->get();
        // Soirées dont le bilan lui est encore ouvert.
        $open = $guest->tastingParticipations()->joined()->whereNull('revoked_at')->whereHas('event', fn ($q) => $q->whereNull('access_closed_at'))->with('event:id,uuid')->get()->pluck('event.uuid')->all();
        $favorites = $guest->favorites()->with('bottle')->orderBy('created_at')->orderBy('id')->get();

        return [
            'tastings' => $tastings->map(fn (GuestTasting $t) => $this->present($t) + ['eventOpen' => $t->event_uuid !== null && in_array($t->event_uuid, $open, true)])->all(),
            'favorites' => $favorites->map(fn (GuestFavorite $f) => ['id' => $f->uuid, 'bottle' => $this->bottle($f->bottle, $f->bottle_name), 'isPrivate' => $f->is_private])->all(),
            'ratings' => GuestTasting::RATINGS,
        ];
    }

    /** @return array<string, mixed> */
    private function present(GuestTasting $t): array
    {
        return [
            'id' => $t->uuid,
            'bottle' => $this->bottle($t->bottle, $t->bottle_name),
            'tastedOn' => $t->tasted_on->format('Y-m-d'),
            'rating' => $t->rating,
            'comment' => $t->comment,
            'flavors' => $t->flavors ?? [],
            'perceptions' => (object) ($t->perceptions ?? []),
            // Dégustation organisée d'origine, et date de l'avis (distincte du jour dégusté).
            'event' => $t->event_title,
            'eventId' => $t->event_uuid,
            // Noté au début d'une dégustation, pas encore goûté.
            'planned' => $t->planned,
            'reviewedOn' => $t->reviewed_at?->copy()->setTimezone('Europe/Zurich')->format('Y-m-d'),
            'sharedAnonymously' => $t->shared_anonymously,
            'isPrivate' => $t->is_private,
            'createdAt' => $t->created_at?->toIso8601String(),
            'updatedAt' => $t->updated_at?->toIso8601String(),
        ];
    }

    /**
     * État public d'une référence pour le carnet : identifiant seulement si elle est à la carte.
     *
     * `key` : repère opaque et stable de la référence, pour réunir ses évaluations même hors carte ; il n'ouvre rien.
     *
     * @return array{id: string|null, key: string|null, name: string, state: string}
     */
    private function bottle(?Bottle $b, string $name): array
    {
        if ($b === null) {
            return ['id' => null, 'key' => null, 'name' => $name, 'state' => 'removed'];
        }
        $key = substr(hash_hmac('sha256', 'carnet-bouteille:'.$b->id, (string) config('app.key')), 0, 16);
        if ($b->isOnCard()) {
            return ['id' => $b->uuid, 'key' => $key, 'name' => $b->name, 'state' => 'available'];
        }

        return ['id' => null, 'key' => $key, 'name' => $name, 'state' => $b->status === Bottle::STATUS_FINISHED ? 'finished' : 'removed'];
    }

    private function onCard(string $uuid): Bottle
    {
        $bottle = Str::isUuid($uuid) ? Bottle::query()->onCard()->where('uuid', $uuid)->first() : null;
        abort_if($bottle === null, 404);

        return $bottle;
    }

    private function own(Request $request, string $uuid): GuestTasting
    {
        $tasting = $this->guest($request)->tastings()->where('uuid', $uuid)->first();
        abort_if($tasting === null, 404);

        return $tasting;
    }

    private function guest(Request $request): Guest
    {
        $guest = $request->attributes->get('guest');
        abort_unless($guest instanceof Guest, 401);

        return $guest;
    }
}
