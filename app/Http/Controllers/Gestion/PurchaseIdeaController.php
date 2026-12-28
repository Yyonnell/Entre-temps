<?php

namespace App\Http\Controllers\Gestion;

use App\Advice\PriceEvidence;
use App\Advice\PriceResearch;
use App\Advice\PurchaseAnalysis;
use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Axis;
use App\Models\Bottle;
use App\Models\PurchaseIdea;
use App\Support\BottleWriter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Liste d'envies et analyses conservées (lot 4b, décision 0024). Administrateur seulement, sans recherche
 * externe ni IA : l'analyse est refaite par le serveur à partir des critères saisis (jamais reçue du client),
 * conservée datée, et peut être refaite plus tard avec le profil du moment.
 *
 * Lot 4c (décision 0026) : lien de référence (enregistré tel quel, jamais consulté par l'application) et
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
        $criteria = $this->criteria($request);
        $data = $request->validate(['note' => ['nullable', 'string', 'max:2000'], 'reference_url' => self::URL_RULE]);
        $idea = PurchaseIdea::query()->create([
            'uuid' => (string) Str::uuid7(),
            'name' => $criteria['name'],
            'criteria' => $criteria,
            'analysis' => PurchaseAnalysis::analyse($criteria),
            'analysed_at' => now(),
            'note' => $data['note'] ?? null,
            'reference_url' => $data['reference_url'] ?? null,
            'status' => 'envie',
        ]);
        AuditLog::record('purchase_idea.created', $idea);

        return response()->json(['idea' => $this->present($idea)], 201);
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
     * et intensités estimées repris des critères. Une seule fiche par envie,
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

            $fields = [
                'name' => $model->name,
                'category' => $category,
                'published' => false,
                'families' => $criteria['families'] ?? [],
                'axes' => collect($criteria['axes'] ?? [])->map(fn ($v) => ['value' => (int) $v, 'certainty' => 'estimated'])->all(),
            ];
            if ($model->reference_url && ($data['publish_link'] ?? false)) {
                $fields['sources'] = [['type' => 'other', 'title' => 'Référence', 'url' => $model->reference_url]];
            }
            $bottle = BottleWriter::save(null, $fields);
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
     * proposition de moteur acceptée. Le lien n'est jamais consulté par le serveur.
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
        $model->delete();

        return response()->json(['ok' => true]);
    }

    private function find(string $uuid): PurchaseIdea
    {
        return PurchaseIdea::query()->where('uuid', $uuid)->firstOrFail();
    }

    /** @return array<string, mixed> mêmes règles que l'analyse (AdviceController). */
    private function criteria(Request $request): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:200', 'not_regex:/^\s*(https?:|www\.)/i'],
            'category' => ['nullable', 'string', Rule::exists('categories', 'slug')],
            'axes' => ['nullable', 'array'],
            'axes.*' => ['nullable', 'integer', 'between:0,5'],
            'families' => ['nullable', 'array', 'max:12'],
            'families.*' => ['string', Rule::exists('aroma_families', 'key')],
            'price_chf' => ['nullable', 'numeric', 'min:0', 'max:100000'],
            // Lot 9E : format du prix vu, pour le comparer aux relevés dans la même unité ; inconnu = aucune position.
            'price_volume_cl' => ['nullable', 'integer', 'between:3,500'],
        ], ['name.not_regex' => 'Indiquez le nom de la bouteille : l’adresse n’est pas consultée.']);
        if ($unknown = array_diff(array_keys($data['axes'] ?? []), Axis::query()->pluck('key')->all())) {
            throw ValidationException::withMessages(['axes' => 'Axe inconnu : '.implode(', ', $unknown)]);
        }

        return [
            'name' => $data['name'],
            'category' => $data['category'] ?? null,
            'axes' => array_filter($data['axes'] ?? [], fn ($v) => $v !== null),
            'families' => array_values($data['families'] ?? []),
            'price_chf' => $data['price_chf'] ?? null,
            'price_volume_cl' => isset($data['price_chf'], $data['price_volume_cl']) ? (int) $data['price_volume_cl'] : null,
        ];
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
            'note' => $i->note,
            'referenceUrl' => $i->reference_url,
            'status' => $i->status,
            // Fiche créée depuis l'envie ; null si elle a été supprimée depuis.
            'bottle' => $bottle ? ['id' => $bottle->uuid, 'name' => $bottle->name] : null,
            'updatedAt' => $i->updated_at?->toIso8601String(),
            'prices' => PriceEvidence::summarize($i->price_observations ?? [], isset($i->criteria['price_chf']) ? (float) $i->criteria['price_chf'] : null, $i->criteria['price_volume_cl'] ?? null),
        ];
    }
}
