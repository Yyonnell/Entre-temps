<?php

namespace App\Http\Controllers\Card;

use App\Advice\GuestAiAdvisor;
use App\Advice\GuestTasteProfile;
use App\Advice\GuestTastes;
use App\Advice\LiveAdvice;
use App\Advice\OfferIdentity;
use App\Ai\AiUsage;
use App\Ai\Live\LiveEngine;
use App\Ai\TrialScope;
use App\Hosts\CardHosts;
use App\Http\Controllers\Controller;
use App\Http\Resources\PublicBottleResource;
use App\Models\AromaFamily;
use App\Models\Axis;
use App\Models\Bottle;
use App\Models\Category;
use App\Models\TagSynonym;
use App\Models\TastingEvent;
use App\Services\GuestIdentity;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

class CardCatalogController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $cardHosts = CardHosts::visible();

        $with = [
            'category', 'subcategory', 'tags', 'aromaFamilies', 'axisValues.axis', 'media',
            'fieldProvenance', 'sources', 'externalRatings.source',
        ];
        // Lot 8b-2 : seules les données des hôtes qui publient sont chargées.
        if (CardHosts::needsRatings($cardHosts)) {
            $with['ownerRatings'] = fn ($q) => $q->where('hidden_from_card', false)->where(function ($q) use ($cardHosts) {
                foreach ($cardHosts as $h) {
                    if ($h['scores'] || $h['comments']) {
                        $h['host']->is_owner ? $q->orWhereNull('host_id') : $q->orWhere('host_id', $h['host']->id);
                    }
                }
            });
        }
        if (CardHosts::needsFavorites($cardHosts)) {
            $with[] = 'ownerNote';
            $with[] = 'hostNotes';
        }

        $bottles = Bottle::query()->onCard()->with($with)->orderBy('name')->get();

        return response()->json([
            'bottles' => $bottles->map(fn (Bottle $b) => (new PublicBottleResource($b, $cardHosts))->toArray($request))->values(),
            ...self::reference($bottles),
            // Lot 6e-2 : références d'une dégustation en cours toujours écartées (décision 0089) des suggestions de Me conseiller.
            // Une référence encore masquée (aveugle, révélation progressive) n'y figure pas : la liste ne
            // doit rien révéler de la sélection.
            'suggestion_exclusions' => self::suggestionExclusions(),
            // Une dégustation à l'aveugle en cours suspend « Me conseiller » (choix du 26.12, sans rien dévoiler).
            'advisor_paused' => self::advisorPaused(),
            // Lot 9D, décision 0070 : proposé seulement si le moteur réel peut répondre à cette personne ; sinon, les
            // suggestions locales de « Me conseiller » suffisent.
            ...self::aiAdvisor(),
        ]);
    }

    /**
     * Données de référence des bouteilles montrées : seulement leurs catégories, et les équivalents de leurs mots-clés (lot 6d).
     * Les vrais synonymes élargissent la recherche ; les associations aromatiques ne servent qu'aux suggestions.
     *
     * @param  Collection<int, Bottle>  $bottles
     * @return array<string, mixed>
     */
    public static function reference(Collection $bottles): array
    {
        $equivalents = fn (string $kind) => TagSynonym::query()->with('tag:id,label')->where('kind', $kind)
            ->whereHas('tag.bottles', fn ($q) => $q->whereIn('bottles.id', $bottles->pluck('id')))
            ->get()->map(fn (TagSynonym $s) => ['term' => $s->term, 'tag' => $s->tag->label])->values();

        return [
            'categories' => Category::query()->whereIn('id', $bottles->pluck('category_id')->unique())->orderBy('sort_order')->get(['slug', 'name'])
                ->map(fn (Category $c) => ['key' => $c->slug, 'label' => $c->name])->values(),
            'axes' => Axis::query()->orderBy('sort_order')->get(['key', 'label']),
            'families' => AromaFamily::query()->orderBy('sort_order')->get(['key', 'label']),
            'synonyms' => $equivalents(TagSynonym::SYNONYM),
            'associations' => $equivalents(TagSynonym::ASSOCIATION),
        ];
    }

    /**
     * État léger de « Me conseiller » (revue ChatGPT après fusion de la PR 59) : revalidé à l'ouverture de
     * l'onglet et pendant son affichage, pour qu'une dégustation démarrée après l'ouverture de la carte suspende
     * aussitôt les suggestions. Aucune donnée de bouteille, seulement la pause et les exclusions.
     */
    public function advisorState(): JsonResponse
    {
        return response()->json([
            'advisor_paused' => self::advisorPaused(),
            'suggestion_exclusions' => self::suggestionExclusions(),
            ...self::aiAdvisor(),
        ]);
    }

    /**
     * Lot 9D (décision 0051) : « Demander au sommelier ». Désactivé par défaut (404) ; suspendu pendant une
     * dégustation à l'aveugle ; quotas par session de carte et pour toute la carte. Le texte n'est pas conservé.
     */
    public function askSommelier(Request $request, LiveAdvice $advice, GuestIdentity $identity): JsonResponse
    {
        abort_unless(config('entretemps.guest_ai.enabled'), 404);
        if (self::advisorPaused()) {
            return response()->json(['message' => 'Une dégustation à l’aveugle est en cours : je reviens te conseiller juste après.'], 409);
        }
        $data = $request->validate(['text' => ['nullable', 'string', 'max:1000'], 'category' => ['nullable', 'string', 'max:80'], 'axes' => ['nullable', 'array', 'max:20'], 'axes.*' => ['integer', 'between:1,5'],
            // Se servir de son profil (décision 0081) : un simple signe. Les goûts sont relus ici, dans son carnet.
            'profile' => ['nullable', 'boolean'], 'skip' => ['nullable', 'array', 'max:20'], 'skip.*' => ['string', 'max:40'], 'explore' => ['nullable', 'boolean']]);
        $text = GuestAiAdvisor::sanitize($data['text'] ?? '');
        // Seuls les axes connus passent, pour cette demande comme pour les goûts.
        $known = Axis::query()->pluck('label', 'key')->all();
        $axes = array_intersect_key(array_map(intval(...), $data['axes'] ?? []), $known);
        // Un axe réglé ici pour cette demande passe avant le profil.
        $levels = ($data['profile'] ?? false) ? self::sharedTastes($request, $identity) : ['all' => [], 'types' => []];
        $own = fn (array $l): array => array_diff_key($l, $axes, array_flip($data['skip'] ?? []));
        $byType = array_map($own, $levels['types']);
        // Type choisi, sinon seul type nommé dans l'envie : ses goûts pour ce type, ou à défaut ceux de tous ses avis.
        $named = isset($data['category']) ? [] : OfferIdentity::wanted($text);
        $type = $data['category'] ?? (count($named) === 1 ? $named[0]['slug'] : null);
        $specific = $type !== null && isset($byType[$type]);
        $tastes = $specific ? $byType[$type] : $own($levels['all']);
        if (mb_strlen($text) < 3 && $axes === [] && $tastes === [] && ($data['category'] ?? null) === null) {
            return response()->json(['message' => 'Dis-m’en un peu plus sur ton envie.', 'errors' => ['text' => ['Trop court.']]], 422);
        }
        $day = now()->toDateString();
        $session = $request->attributes->get('card_session');
        // Un hôte qui a ouvert l'IA pour lui demande au titre de ses propres quotas, sans prendre ni attendre ceux des invités.
        $kind = AiUsage::cardAdvice();
        $keys = $kind === AiUsage::HOST_ADVICE ? [] : [
            'guest-ai:s:'.($session?->id ?? 'x').':'.$day => (int) config('entretemps.guest_ai.per_session_per_day'),
            'guest-ai:all:'.$day => (int) config('entretemps.guest_ai.per_day'),
        ];
        // Vérification et réservation des deux quotas d'un seul tenant, sous verrou : la dernière place ne se
        // donne qu'une fois, y compris entre deux sessions pour le quota de la carte.
        try {
            $granted = $keys === [] || Cache::lock('guest-ai-quota', 5)->block(3, function () use ($keys) {
                foreach ($keys as $key => $max) {
                    if ((int) Cache::get($key, 0) >= $max) {
                        return false;
                    }
                }
                foreach (array_keys($keys) as $key) {
                    Cache::put($key, (int) Cache::get($key, 0) + 1, now()->endOfDay());
                }

                return true;
            });
        } catch (LockTimeoutException) {
            return response()->json(['message' => 'Beaucoup de demandes en même temps : réessaie dans un instant.'], 503);
        }
        if (! $granted) {
            return response()->json(['message' => 'J’ai beaucoup conseillé aujourd’hui : utilise les suggestions de « Me conseiller », ou reviens demain.'], 429);
        }
        // Type choisi dans « Me conseiller », ou types nommés dans l'envie : ils restreignent la carte proposée au moteur, à la
        // validation et au repli, jamais ne l'élargissent.
        $category = isset($data['category']) ? [Category::query()->where('slug', $data['category'])->value('name') ?? ''] : (array_column($named, 'name') ?: null);
        $candidates = GuestAiAdvisor::candidates($request, $category);
        $why = null;
        $live = $advice->forGuest(GuestAiAdvisor::anonymize($text), GuestAiAdvisor::allowed($text, $candidates), $why, $axes, new GuestTastes($tastes, $specific, $type === null ? $byType : []), (bool) ($data['explore'] ?? false), $kind);
        if ($live !== null) {
            // L'appel a pris du temps : une dégustation a pu commencer ou une référence quitter la carte.
            if (self::advisorPaused()) {
                return response()->json(['message' => 'Une dégustation à l’aveugle est en cours : je reviens te conseiller juste après.'], 409);
            }
            $candidates = GuestAiAdvisor::allowed($text, GuestAiAdvisor::candidates($request, $category));
        }
        $recommendations = GuestAiAdvisor::validate($live ?? GuestAiAdvisor::simulate($text, $candidates), $candidates);
        [, $excluded] = GuestAiAdvisor::parse($text);

        return response()->json([
            'live' => $live !== null,
            'source' => $live !== null ? LiveAdvice::SOURCE : GuestAiAdvisor::SOURCE,
            'understood' => $text,
            'recommendations' => $recommendations,
            'excluded' => $excluded,
            // Motif du repli : réglages de l'hôte, donc jamais montré à un invité.
            'engine_note' => $live === null && $why !== null && TrialScope::allows() ? 'IA non utilisée : '.$why : null,
            'note' => $recommendations === [] ? 'Rien sur la carte ne correspond vraiment : essaie d’autres mots, ou regarde les suggestions de « Me conseiller ».' : 'Suggestions tirées de la carte de ce soir uniquement.',
        ]);
    }

    /**
     * Goûts à transmettre au moteur : ceux du carnet ouvert maintenant, relus à chaque demande, et seulement si la personne
     * garde son profil actif ET partagé avec ses hôtes. La page peut être restée sur un ancien accord ou un autre carnet.
     *
     * @return array{all: array<string, int>, types: array<string, array<string, int>>}
     */
    private static function sharedTastes(Request $request, GuestIdentity $identity): array
    {
        $none = ['all' => [], 'types' => []];
        if (! config('entretemps.guest.notebook')) {
            return $none;
        }
        $guest = $identity->resolveSession($request->cookie(config('entretemps.guest.cookie')))?->guest;
        $shown = $request->header('X-Carnet-Ref');
        if ($guest === null || ! is_string($shown) || ! hash_equals($guest->interfaceRef(), $shown) || ! $guest->profile?->enabled || ! $guest->profile->shared) {
            return $none;
        }

        return GuestTasteProfile::levels($guest, $guest->profile->corrections ?? []);
    }

    /**
     * Bouton « Demander au sommelier IA » : actif pour qui peut appeler le moteur ; présent mais inactif, sans motif
     * technique, pour un hôte connecté dont le moteur est momentanément indisponible. Pour un invité : présent seulement si un
     * hôte a ouvert l'IA aux invités et qu'elle peut répondre (décision 0081).
     *
     * @return array{ai_advisor: bool, ai_advisor_paused: bool}
     */
    private static function aiAdvisor(): array
    {
        $on = (bool) config('entretemps.guest_ai.enabled');
        $ready = $on && app(LiveEngine::class)->state(AiUsage::forKind(AiUsage::cardAdvice()))->available();

        return ['ai_advisor' => $ready, 'ai_advisor_paused' => $on && ! $ready && TrialScope::host() !== null];
    }

    public static function advisorPaused(): bool
    {
        if (! config('entretemps.guest.notebook')) {
            return false;
        }

        return TastingEvent::query()->where('status', 'en_cours')
            ->where('mode', '<>', TastingEvent::MODE_CLASSIC)
            ->whereHas('items', fn ($q) => $q->whereNull('revealed_at'))->exists();
    }

    /** @return list<string> */
    public static function suggestionExclusions(): array
    {
        // Revue ChatGPT de la PR 59 : livré désactivé avec Mon carnet, sans effet sur la carte.
        if (! config('entretemps.guest.notebook')) {
            return [];
        }
        $events = TastingEvent::query()->where('status', 'en_cours')
            ->with('items.bottle:id,uuid,status,published_at,draft_source')->get();

        return $events->flatMap(fn (TastingEvent $e) => $e->items->filter(fn ($i) => $e->isRevealed($i) && $i->bottle?->isOnCard())
            ->map(fn ($i) => $i->bottle->uuid))->unique()->sort()->values()->all();
    }
}
