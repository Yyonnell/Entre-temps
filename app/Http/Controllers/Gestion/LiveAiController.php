<?php

namespace App\Http\Controllers\Gestion;

use App\Advice\LiveAdvice;
use App\Advice\OfferIdentity;
use App\Advice\PurchaseSuggestion;
use App\Advice\SommelierReading;
use App\Advice\TasteInsight;
use App\Advice\TasteProfile;
use App\Ai\AiUsage;
use App\Ai\Label\BottleReading;
use App\Ai\Label\BottleResearch;
use App\Ai\Label\LabelRequest;
use App\Ai\Live\LiveEngine;
use App\Hosts\CurrentHost;
use App\Http\Controllers\Controller;
use App\Merchant\WebSearch;
use App\Models\Category;
use App\Models\PurchaseIdea;
use App\Models\TastingEvent;
use App\Support\BottlePhoto;
use App\Support\WriteLock;
use App\Tasting\GroupTaste;
use App\Tasting\LiveRoute;
use App\Tasting\RouteSuggester;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Appels directs du moteur réel, à la demande de l'hôte (décision 0065). Chaque réponse est affichée puis oubliée :
 * rien n'est écrit dans la collection ; l'analyse du profil (décision 0096) et l'avis sur une envie (0098) sont gardés à part. Hors du verrou des écritures, que LiveEngine prend le temps de réserver le coût.
 */
class LiveAiController extends Controller
{
    /** Boutons proposés seulement si un appel est possible ; sinon, le motif et où le régler (décision 0070). */
    public function status(LiveEngine $engine): JsonResponse
    {
        $state = $engine->state();

        return response()->json(['active' => $state->available(), 'web' => WebSearch::available(), 'web_message' => WebSearch::why()] + $state->toArray(AiUsage::SOMMELIER));
    }

    public function reading(Request $request, LiveAdvice $advice): JsonResponse
    {
        $data = $request->validate([
            'categorie' => ['nullable', 'required_with:sous_categorie', 'string', 'max:80'],
            'sous_categorie' => ['nullable', 'string', 'max:80'],
        ]);
        $category = empty($data['categorie']) ? null : Category::query()->whereNull('parent_id')->where('slug', $data['categorie'])->firstOrFail();
        $sub = empty($data['sous_categorie']) ? null : Category::query()->where('parent_id', $category?->id)->where('slug', $data['sous_categorie'])->firstOrFail();
        $context = SommelierReading::context($category, $sub);
        $host = CurrentHost::get();
        // Constats et avis figés avant l'appel : ce qui change pendant qu'il dure est vu à la relecture.
        $profile = TasteProfile::build($category, $sub);
        $proofs = TasteProfile::proofs($profile);
        $result = $advice->onProfile($context, TasteInsight::hostFacts($profile, TasteInsight::verdicts($host, $context['scope'])), implode(', ', array_filter([$category?->name, $sub?->name])) ?: 'tous les spiritueux');
        if ($result['insights'] !== []) {
            abort_unless(WriteLock::acquire(), 503, 'Une restauration est en cours. Réessayez dans quelques minutes.');
            try {
                DB::transaction(fn () => TasteInsight::store($host, $result['insights'], [$context['scope'] => $proofs]));
            } finally {
                WriteLock::release();
            }
        }

        return response()->json(['insight' => TasteProfile::build($category, $sub)['insight'], 'message' => $result['message']]);
    }

    public function offer(string $idea, LiveAdvice $advice): JsonResponse
    {
        $model = PurchaseIdea::query()->where('uuid', $idea)->firstOrFail();
        $opinion = $advice->onOffer($model);
        // Avis gardé avec l'envie et daté (décision 0098) : relu sans nouvel appel.
        if ($opinion['message'] === null) {
            abort_unless(WriteLock::acquire(), 503, 'Une restauration est en cours. Réessayez dans quelques minutes.');
            try {
                DB::transaction(function () use ($model, $opinion) {
                    $fresh = PurchaseIdea::query()->whereKey($model->id)->lockForUpdate()->first();
                    $fresh?->update(['enrichment' => ['advice' => Arr::only($opinion, ['summary', 'for', 'against', 'unknown']) + ['at' => now()->toIso8601String()]] + ($fresh->enrichment ?? [])]);
                });
            } finally {
                WriteLock::release();
            }
        }

        return response()->json($opinion);
    }

    /** Nom seul (décision 0071) : bouteilles plausibles, à confirmer par l'hôte. */
    public function identify(Request $request, LiveAdvice $advice): JsonResponse
    {
        $data = $request->validate(['name' => ['required', 'string', 'min:3', 'max:200', 'not_regex:/^\s*(https?:|www\.)/i'], 'about' => ['nullable', 'string', 'max:600']]);

        return response()->json($advice->identify(trim($data['name']), $data['about'] ?? null));
    }

    /** Offre à juger (décision 0085) : la bouteille nommée est cherchée sur des sites, puis un seul appel. Rien n'est créé. */
    public function offerResearch(Request $request, BottleResearch $research): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'min:3', 'max:200', 'not_regex:/https?:|www\./i'],
            'category' => ['nullable', 'string', Rule::exists('categories', 'slug')],
            'abv' => ['nullable', 'numeric', 'between:10,85'],
            'volume_cl' => ['nullable', 'integer', 'between:3,500'],
            'lien' => ['nullable', 'url:https', 'max:500'],
        ]);
        $type = empty($data['category']) ? null : Category::query()->where('slug', $data['category'])->first();
        // Repères déjà connus : ils départagent les éditions. Le format n'est demandé que s'il manque.
        $known = array_filter(['abv' => isset($data['abv']) ? (float) $data['abv'] : null, 'volume_ml' => isset($data['volume_cl']) ? $data['volume_cl'] * 10 : null], fn ($v) => $v !== null);
        $only = [...(isset($known['volume_ml']) ? [] : ['volume_ml']), 'country', 'region', 'distillery', 'abv', 'age_years', 'age_statement', 'cask', 'description', 'nose', 'palate', 'finish', 'families', ...BottleResearch::OFFER];

        return response()->json($research->complete(trim($data['name']), $type, $known, $data['lien'] ?? null, $only, kind: AiUsage::OFFER_WEB));
    }

    /** Capture d'une page marchande : lue puis oubliée, jamais enregistrée. */
    public function capture(Request $request, LiveAdvice $advice): JsonResponse
    {
        $request->validate(['image' => ['required', 'file', 'max:20480']]);
        try {
            $jpeg = BottlePhoto::reducedJpeg($request->file('image')->getRealPath(), 1600);
        } catch (RuntimeException $e) {
            throw ValidationException::withMessages(['image' => $e->getMessage()]);
        }

        return response()->json($advice->readCapture($jpeg));
    }

    /** Ajout par photo (décision 0078) : photos lues puis oubliées ; le formulaire est prérempli, rien n'est créé. */
    public function labels(Request $request, BottleReading $reading): JsonResponse
    {
        $data = $request->validate([
            'face' => ['required', 'file', 'max:20480'], 'dos' => ['nullable', 'file', 'max:20480'], 'lien' => ['nullable', 'string', 'max:500'],
        ], ['face.required' => 'Choisissez d’abord la photo de face.']);
        $jpeg = [];
        foreach (['face', 'dos'] as $side) {
            try {
                $jpeg[$side] = $request->hasFile($side) ? BottlePhoto::reducedJpeg($request->file($side)->getRealPath(), LabelRequest::PHOTO_SIDE) : null;
            } catch (RuntimeException $e) {
                throw ValidationException::withMessages([$side => $e->getMessage()]);
            }
        }

        return response()->json($reading->read((string) $jpeg['face'], $jpeg['dos'], filled($data['lien'] ?? null) ? trim($data['lien']) : null));
    }

    /** Suite de l'ajout par photo (décision 0079) : la bouteille nommée est cherchée sur plusieurs sites. Rien n'est créé. */
    public function research(Request $request, BottleResearch $research): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'min:3', 'max:200', 'not_regex:/https?:|www\./i'],
            'category' => ['nullable', 'string', Rule::exists('categories', 'slug')],
            // Repères d'édition seulement : ni texte libre, ni prix, ni note.
            'known' => ['sometimes', 'array:abv,volume_ml,age_years,vintage,bottled_year,edition,batch,cask,expression,age_statement,distillery,bottler,brand,country'],
            'known.*' => ['nullable', 'max:200'],
            'lien' => ['nullable', 'url:https', 'max:500'],
            // Relance ciblée (décision 0084) : seulement ce qui manque, sur d'autres sites.
            'seulement' => ['sometimes', 'array', 'max:40'],
            'seulement.*' => ['string', Rule::in(BottleResearch::targets())],
            'deja' => ['sometimes', 'array', 'max:20'],
            'deja.*' => ['string', 'max:255', 'regex:/\A[a-z0-9.-]+\z/'],
        ]);
        $type = empty($data['category']) ? null : Category::query()->where('slug', $data['category'])->first();
        $known = array_filter($data['known'] ?? [], fn ($v) => is_scalar($v) && $v !== '');

        return response()->json($research->complete(trim($data['name']), $type, $known, $data['lien'] ?? null, array_values($data['seulement'] ?? []), array_values($data['deja'] ?? [])));
    }

    /** Bouteilles à rechercher, d'après la demande et les tendances de goût de l'hôte connecté. */
    public function suggest(Request $request, LiveAdvice $advice): JsonResponse
    {
        $data = $request->validate([
            'request' => ['nullable', 'string', 'max:500'],
            'category' => ['nullable', 'string', Rule::exists('categories', 'slug')],
            'budget_chf' => ['nullable', 'numeric', 'min:0', 'max:100000'],
            'approche' => ['nullable', Rule::in(PurchaseSuggestion::APPROACHES)],
            // Idées déjà montrées pour cette demande : la suivante en propose d'autres.
            'deja' => ['sometimes', 'array', 'max:12'], 'deja.*' => ['string', 'max:200'],
        ]);
        $slugs = isset($data['category']) ? [$data['category']] : array_column(OfferIdentity::wanted((string) ($data['request'] ?? '')), 'slug');
        $chosen = Category::query()->whereIn('slug', $slugs)->orderBy('sort_order')->get();
        $types = $chosen->map(fn (Category $c) => $c->parent_id ? Category::query()->find($c->parent_id) : $c)->all();

        return response()->json($advice->suggest((string) ($data['request'] ?? ''), $chosen->pluck('name')->implode(' ou ') ?: null, isset($data['budget_chf']) ? (float) $data['budget_chf'] : null,
            SommelierReading::forTypes($types),
            $data['approche'] ?? 'gouts',
            match ($data['approche'] ?? null) {
                'decouvrir' => ['gaps' => PurchaseSuggestion::unexploredIn($types), 'note' => null],
                'completer' => PurchaseSuggestion::gapsIn($types),
                default => ['gaps' => [], 'note' => null],
            }, array_values($data['deja'] ?? [])));
    }

    public function route(Request $request, TastingEvent $event, LiveRoute $route): JsonResponse
    {
        $data = $request->validate([
            'nombre' => ['nullable', 'integer', 'between:'.RouteSuggester::MIN.','.RouteSuggester::MAX],
            'categorie' => ['nullable', 'string', Rule::exists('categories', 'slug')],
            'profils' => ['nullable', 'boolean'],
        ]);

        return response()->json($route->suggest($event, (int) ($data['nombre'] ?? 5), $data['categorie'] ?? null, ($data['profils'] ?? false) ? GroupTaste::of($event) : null));
    }
}
