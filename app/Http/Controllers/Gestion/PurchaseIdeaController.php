<?php

namespace App\Http\Controllers\Gestion;

use App\Advice\OfferCriteria;
use App\Advice\OwnedReference;
use App\Advice\PriceEvidence;
use App\Advice\PriceResearch;
use App\Advice\PurchaseAnalysis;
use App\Advice\WishEnrichment;
use App\Ai\VisualProposal;
use App\Http\Controllers\Controller;
use App\Http\Resources\AdminBottleResource;
use App\Models\AuditLog;
use App\Models\Bottle;
use App\Models\PurchaseIdea;
use App\Support\BottlePhoto;
use App\Support\BottleWriter;
use App\Support\DuplicateFinder;
use App\Support\WishPhoto;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Liste d'envies et analyses conservées (lot 4b, décision 0024). Administrateur seulement, sans recherche
 * externe ni IA : l'analyse est refaite par le serveur à partir des critères saisis (jamais reçue du client),
 * conservée datée, et peut être refaite plus tard avec le profil du moment.
 *
 * Lot 4c (décision 0026) : lien de référence (enregistré tel quel, jamais appelé tel quel, voir 0071 pour la lecture d'une offre) et
 * transformation explicite d'une envie en fiche de collection non publiée.
 */
class PurchaseIdeaController extends Controller
{
    /** Lien saisi par Lionel : http(s) seulement, jamais suivi ni consulté par le serveur. */
    private const URL_RULE = ['nullable', 'string', 'max:500', 'url:http,https'];

    public function index(): JsonResponse
    {
        return response()->json([
            'ideas' => PurchaseIdea::query()->orderByRaw("status = 'envie' desc")->orderByDesc('updated_at')->orderByDesc('id')->get()
                ->map(fn (PurchaseIdea $i) => $this->present($i))->all(),
            'statuses' => PurchaseIdea::STATUSES,
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $criteria = OfferCriteria::from($request);
        $data = $request->validate(['note' => ['nullable', 'string', 'max:2000'], 'reference_url' => self::URL_RULE, 'verifier' => ['sometimes', 'boolean']]);
        // Ajout direct (décision 0087) : un doublon est dit avant d'être créé ; l'hôte peut l'ajouter quand même.
        if (($data['verifier'] ?? false) && ($why = self::already($criteria['name'])) !== null) {
            return response()->json(['error' => 'duplicate', 'message' => $why], 409);
        }
        $enrichment = WishEnrichment::from($request);
        $idea = PurchaseIdea::query()->create([
            'uuid' => (string) Str::uuid7(),
            'name' => $criteria['name'],
            'criteria' => $criteria,
            'analysis' => PurchaseAnalysis::analyse($criteria),
            'analysed_at' => now(),
            'note' => $data['note'] ?? null,
            'reference_url' => $data['reference_url'] ?? null,
            'status' => 'envie',
            // Ce qu'une recherche déjà faite a appris : repris tel quel, sans nouvel appel (décision 0098).
            'enrichment' => $enrichment,
            'enriched_at' => $enrichment === null ? null : now(),
        ]);
        AuditLog::record('purchase_idea.created', $idea);

        return response()->json(['idea' => $this->present($idea)], 201);
    }

    /** Envie enrichie après coup : le prix vu, la note et le statut ne changent pas. */
    public function enrich(Request $request, string $idea): JsonResponse
    {
        $model = $this->find($idea);
        $criteria = OfferCriteria::from($request);
        $enrichment = WishEnrichment::from($request);
        if ($enrichment === null) {
            throw ValidationException::withMessages(['enrichment' => 'Rien à ajouter.']);
        }
        $criteria = array_merge($criteria, array_intersect_key($model->criteria, ['price_chf' => 0, 'price_volume_cl' => 0]));
        $advice = $model->enrichment['advice'] ?? null;
        $model->update(['name' => $criteria['name'], 'criteria' => $criteria, 'analysis' => PurchaseAnalysis::analyse($criteria), 'analysed_at' => now(),
            'enrichment' => $enrichment + ($advice ? ['advice' => $advice] : []), 'enriched_at' => now()]);
        AuditLog::record('purchase_idea.enriched', $model);

        return response()->json(['idea' => $this->present($model)]);
    }

    /** Photo personnelle, jamais publique : métadonnées retirées, bouteille entière, détourage calculé sur l'appareil. */
    public function photo(Request $request, string $idea): JsonResponse
    {
        $model = $this->find($idea);
        $request->validate(['photo' => ['required', 'file', 'max:20480'], 'masque' => ['nullable', 'file', 'max:10240']]);
        try {
            $mask = null;
            if ($request->hasFile('masque')) {
                $path = (string) $request->file('masque')->getRealPath();
                if (BottlePhoto::sniff($path) !== 'image/png') {
                    throw ValidationException::withMessages(['masque' => 'Le masque doit être une image PNG.']);
                }
                $mask = BottlePhoto::decode($path);
            }
            WishPhoto::store($model, (string) $request->file('photo')->getRealPath(), $mask);
        } catch (RuntimeException $e) {
            throw ValidationException::withMessages(['photo' => $e->getMessage()]);
        }
        AuditLog::record('purchase_idea.photo_replaced', $model);

        return response()->json(['idea' => $this->present($model->refresh())]);
    }

    public function showPhoto(string $idea): BinaryFileResponse
    {
        $path = WishPhoto::shown($this->find($idea));
        abort_if($path === null, 404);

        return response()->file(Storage::disk('local')->path($path), ['Content-Type' => 'image/webp', 'X-Content-Type-Options' => 'nosniff']);
    }

    public function removePhoto(string $idea): JsonResponse
    {
        $model = $this->find($idea);
        WishPhoto::forget($model);
        AuditLog::record('purchase_idea.photo_removed', $model);

        return response()->json(['idea' => $this->present($model->refresh())]);
    }

    private static function already(string $name): ?string
    {
        $key = DuplicateFinder::normalize($name);
        if (PurchaseIdea::query()->where('status', 'envie')->pluck('name')->contains(fn (string $n) => DuplicateFinder::normalize($n) === $key)) {
            return 'Cette bouteille est déjà dans votre liste d’envies.';
        }
        $known = (new OwnedReference)->of($name);

        return match ($known['state'] ?? null) {
            'collection' => "Vous avez déjà cette bouteille : « {$known['bottle']->name} ».",
            'terminee' => "Vous avez déjà eu cette bouteille : « {$known['bottle']->name} », terminée.",
            default => null,
        };
    }

    public function update(Request $request, string $idea): JsonResponse
    {
        $model = $this->find($idea);
        $data = $request->validate([
            'note' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'status' => ['sometimes', Rule::in(array_keys(PurchaseIdea::STATUSES))],
            'reference_url' => ['sometimes', ...self::URL_RULE],
        ]);
        $model->update($data);

        return response()->json(['idea' => $this->present($model)]);
    }

    /** Refait l'analyse avec les mêmes critères et le profil actuel ; l'ancienne date est remplacée. */
    public function reanalyse(string $idea): JsonResponse
    {
        $model = $this->find($idea);
        $model->update(['analysis' => PurchaseAnalysis::analyse($model->criteria), 'analysed_at' => now()]);

        return response()->json(['idea' => $this->present($model)]);
    }

    /**
     * Crée une fiche de collection à partir de l'envie : non publiée (brouillon), nom, catégorie, familles
     * et intensités estimées repris des critères, avec ce qu'une recherche a déjà appris et sa provenance, et la photo
     * personnelle (décision 0098). Aucun appel d'IA. Une seule fiche par envie,
     * même sous requêtes concurrentes ; l'envie est marquée « Achetée ». Le lien de référence reste dans la liste
     * d'envies ; il n'est recopié en source (titre neutre « Référence ») que si Lionel le demande explicitement. Le prix vu n'est pas un prix d'achat :
     * il n'est pas recopié.
     */
    public function convert(Request $request, string $idea): JsonResponse
    {
        $data = $request->validate([
            'category' => ['nullable', 'string', Rule::exists('categories', 'slug')],
            // Le lien reste privé par défaut : il ne devient une source (visible aux invités une fois la fiche publiée) que sur choix explicite.
            'publish_link' => ['sometimes', 'boolean'],
            // Bouteille déjà connue : dit avant de créer une seconde fiche ; l'hôte peut continuer.
            'verifier' => ['sometimes', 'boolean'],
        ]);

        return DB::transaction(function () use ($idea, $data) {
            $model = PurchaseIdea::query()->where('uuid', $idea)->lockForUpdate()->firstOrFail();
            if ($model->bottle_id !== null && ($existing = Bottle::query()->find($model->bottle_id))) {
                return response()->json(['error' => 'already_converted', 'idea' => $this->present($model), 'bottle' => ['id' => $existing->uuid]], 409);
            }
            $criteria = $model->criteria;
            $category = $data['category'] ?? $criteria['category'] ?? null;
            if ($category === null) {
                throw ValidationException::withMessages(['category' => 'Choisissez la catégorie de la fiche.']);
            }

            $known = ($data['verifier'] ?? false) ? (new OwnedReference)->of($model->name) : null;
            if ($known !== null && $known['state'] !== 'voisine') {
                return response()->json(['error' => 'duplicate', 'message' => "Vous avez déjà cette bouteille : « {$known['bottle']->name} »".($known['state'] === 'terminee' ? ', terminée.' : '.')], 409);
            }

            $fields = [
                'name' => $model->name,
                'category' => $category,
                'published' => false,
                'families' => $criteria['families'] ?? [],
                'axes' => collect($criteria['axes'] ?? [])->map(fn ($v) => ['value' => (int) $v, 'certainty' => 'estimated'])->all(),
            ] + WishEnrichment::forBottle($model);
            if ($model->reference_url && ($data['publish_link'] ?? false)) {
                $fields['sources'] = [['type' => 'other', 'title' => 'Référence', 'url' => $model->reference_url]];
            }
            $bottle = BottleWriter::save(null, $fields);
            WishPhoto::give($model, $bottle);
            $model->update(['bottle_id' => $bottle->id, 'status' => 'achetee']);
            AuditLog::record('purchase_idea.converted', $model, ['bottle' => $bottle->uuid]);

            return response()->json(['idea' => $this->present($model->refresh()), 'bottle' => ['id' => $bottle->uuid]], 201);
        });
    }

    /** Nombre maximal de relevés de prix par envie. */
    private const MAX_PRICES = 20;

    /**
     * Ajoute un relevé de prix suisse (lot 9E, décision 0052) : montant CHF, vendeur, date d'observation
     * (jamais future), format facultatif, lien facultatif pour une saisie manuelle mais obligatoire pour une
     * proposition de moteur acceptée. Le lien enregistré n'est jamais appelé.
     */
    public function addPrice(Request $request, string $idea): JsonResponse
    {
        $data = $request->validate([
            'amount_chf' => ['required', 'numeric', 'gt:0', 'max:100000'],
            'volume_cl' => ['nullable', 'integer', 'between:3,500'],
            'merchant' => ['required', 'string', 'max:120'],
            'source_url' => [Rule::requiredIf($request->input('origin') === 'engine'), ...self::URL_RULE],
            'observed_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:today', 'after:2000-01-01'],
            'origin' => ['sometimes', Rule::in(['manual', 'engine'])],
        ]);

        return DB::transaction(function () use ($idea, $data) {
            $model = PurchaseIdea::query()->where('uuid', $idea)->lockForUpdate()->firstOrFail();
            $list = $model->price_observations ?? [];
            if (count($list) >= self::MAX_PRICES) {
                throw ValidationException::withMessages(['amount_chf' => 'Vingt relevés au plus par envie : retirez-en un d’abord.']);
            }
            $list[] = [
                'id' => (string) Str::uuid7(),
                'amount_chf' => round((float) $data['amount_chf'], 2),
                'volume_cl' => isset($data['volume_cl']) ? (int) $data['volume_cl'] : null,
                'merchant' => trim(strip_tags($data['merchant'])),
                'source_url' => $data['source_url'] ?? null,
                'observed_on' => $data['observed_on'],
                'origin' => $data['origin'] ?? 'manual',
                'recorded_at' => now()->toIso8601String(),
            ];
            $model->update(['price_observations' => $list]);
            AuditLog::record('purchase_idea.price_added', $model, ['origin' => $data['origin'] ?? 'manual']);

            return response()->json(['idea' => $this->present($model)], 201);
        });
    }

    public function removePrice(string $idea, string $price): JsonResponse
    {
        return DB::transaction(function () use ($idea, $price) {
            $model = PurchaseIdea::query()->where('uuid', $idea)->lockForUpdate()->firstOrFail();
            $list = $model->price_observations ?? [];
            $kept = array_values(array_filter($list, fn ($o) => $o['id'] !== $price));
            abort_if(count($kept) === count($list), 404);
            $model->update(['price_observations' => $kept]);
            AuditLog::record('purchase_idea.price_removed', $model);

            return response()->json(['idea' => $this->present($model)]);
        });
    }

    /**
     * Recherche de prix préparée (moteur simulé) : montre la charge utile minimale qu'un moteur réel recevrait
     * et les propositions validées, à accepter une par une ; rien n'est enregistré ici.
     */
    public function researchPrices(string $idea): JsonResponse
    {
        $model = $this->find($idea);
        $payload = PriceResearch::payload($model);

        return response()->json([
            'source' => PriceResearch::SOURCE,
            'payload' => $payload,
            'proposals' => PriceResearch::validate(PriceResearch::simulate($payload)),
            'note' => 'Recherche de prix non activée : aucun prix n’est proposé. Saisissez un relevé vu chez un vendeur suisse, avec sa date.',
        ]);
    }

    public function destroy(string $idea): JsonResponse
    {
        $model = $this->find($idea);
        AuditLog::record('purchase_idea.deleted', $model);
        $photos = WishPhoto::paths($model);
        $model->delete();
        VisualProposal::afterCommitDelete($photos);

        return response()->json(['ok' => true]);
    }

    private function find(string $uuid): PurchaseIdea
    {
        return PurchaseIdea::query()->where('uuid', $uuid)->firstOrFail();
    }

    /** @return array<string, mixed> */
    private function present(PurchaseIdea $i): array
    {
        $bottle = $i->bottle_id ? Bottle::query()->find($i->bottle_id) : null;

        return [
            'id' => $i->uuid,
            'name' => $i->name,
            'criteria' => $i->criteria,
            'analysis' => $i->analysis,
            'analysedAt' => $i->analysed_at->toIso8601String(),
            'enrichment' => $i->enrichment,
            'enrichedAt' => $i->enriched_at?->toIso8601String(),
            'photo' => $i->photo_path === null ? null : "/gestion/api/conseils/envies/{$i->uuid}/photo?v=".substr(hash('sha256', $i->photo_path), 0, 12),
            'note' => $i->note,
            'referenceUrl' => $i->reference_url,
            'status' => $i->status,
            // Fiche créée depuis l'envie ; null si elle a été supprimée depuis.
            'bottle' => $bottle ? ['id' => $bottle->uuid, 'name' => $bottle->name, 'thumb' => AdminBottleResource::thumb($bottle)] : null,
            'updatedAt' => $i->updated_at?->toIso8601String(),
            'prices' => PriceEvidence::summarize($i->price_observations ?? [], isset($i->criteria['price_chf']) ? (float) $i->criteria['price_chf'] : null, $i->criteria['price_volume_cl'] ?? null),
        ];
    }
}
