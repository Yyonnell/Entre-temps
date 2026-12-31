<?php

namespace App\Http\Controllers\Gestion\Collection;

use App\Advice\TastingSignals;
use App\Hosts\CurrentHost;
use App\Http\Controllers\Controller;
use App\Http\Resources\AdminBottleResource;
use App\Models\Acquisition;
use App\Models\AuditLog;
use App\Models\Bottle;
use App\Models\OwnerBottleNote;
use App\Models\OwnerRating;
use App\Models\RatingDraft;
use App\Support\Perceptions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Données PRIVÉES sur une référence : évaluations datées, achats, favori, intention de racheter, notes.
 * Jamais exposées à la carte, sauf la dernière note /100 et son commentaire selon les réglages.
 *
 * Lot 8b (deux hôtes) : évaluations, favori, intention et notes appartiennent à l'hôte du compte
 * AUTHENTIFIÉ (CurrentHost), jamais à un identifiant transmis par le client ; un hôte ne modifie ni ne
 * supprime l'évaluation de l'autre. Achats et prix de marché restent communs à la collection.
 */
class OwnerDataController extends Controller
{
    public const DETAIL_KEYS = ['nose', 'palate', 'finish', 'balance', 'pleasure'];

    /** Évaluations montrées dans « Mes dégustations », les plus récentes d'abord. */
    public const HISTORY = 500;

    /** « Mes dégustations » (mandat du 27.12) : mes évaluations personnelles, les plus récentes d'abord. */
    public function history(): JsonResponse
    {
        $ratings = CurrentHost::get()->restrict(OwnerRating::query())->with('bottle:id,uuid,name,category_id,status,draft_source', 'bottle.category:id,name')
            ->whereHas('bottle', fn ($q) => $q->whereNull('draft_source'))
            ->orderByDesc('rated_on')->orderByDesc('id')->limit(self::HISTORY + 1)->get();

        return response()->json([
            'truncated' => $ratings->count() > self::HISTORY,
            'ratings' => $ratings->take(self::HISTORY)->map(fn (OwnerRating $r) => [
                'id' => $r->id,
                'bottle' => ['id' => $r->bottle->uuid, 'name' => $r->bottle->name, 'category' => $r->bottle->category?->name, 'status' => $r->bottle->status],
                'ratedOn' => $r->rated_on?->toDateString(),
                'score100' => $r->score_100,
                'detail20' => $r->detail_20,
                'valueForMoney10' => $r->value_for_money,
                'likedSignals' => $r->liked_signals ?? [],
                'dislikedSignals' => $r->disliked_signals ?? [],
                'perceptions' => (object) ($r->perceptions ?? []),
                'comment' => $r->comment,
            ])->values(),
        ]);
    }

    public function storeRating(Request $request, Bottle $bottle): JsonResponse
    {
        $data = $this->validateRating($request);
        $bottle->ownerRatings()->create($data + ['host_id' => CurrentHost::get()->ratingKey()]);
        $this->saveIntent($request, $bottle);
        $this->forgetDraft($request, $bottle);
        AuditLog::record('owner_rating.created', $bottle);

        return $this->fresh($bottle);
    }

    public function updateRating(Request $request, Bottle $bottle, OwnerRating $rating): JsonResponse
    {
        abort_unless($rating->bottle_id === $bottle->id && CurrentHost::get()->owns($rating), 404);
        $rating->update($this->validateRating($request));
        $this->saveIntent($request, $bottle);
        $this->forgetDraft($request, $bottle, $rating->id);
        AuditLog::record('owner_rating.updated', $bottle);

        return $this->fresh($bottle);
    }

    /** Lot 8b-2 : exclure (ou réintégrer) une de ses évaluations de « L'avis des hôtes ». */
    public function ratingCard(Request $request, Bottle $bottle, OwnerRating $rating): JsonResponse
    {
        abort_unless($rating->bottle_id === $bottle->id && CurrentHost::get()->owns($rating), 404);
        $data = $request->validate(['hidden' => ['required', 'boolean']]);
        $rating->update(['hidden_from_card' => (bool) $data['hidden']]);
        AuditLog::record($data['hidden'] ? 'owner_rating.hidden_from_card' : 'owner_rating.shown_on_card', $bottle);

        return $this->fresh($bottle);
    }

    public function destroyRating(Bottle $bottle, OwnerRating $rating): JsonResponse
    {
        abort_unless($rating->bottle_id === $bottle->id && CurrentHost::get()->owns($rating), 404);
        $rating->delete();
        RatingDraft::query()->where('rating_id', $rating->id)->delete();
        AuditLog::record('owner_rating.deleted', $bottle);

        return $this->fresh($bottle);
    }

    public function updateNote(Request $request, Bottle $bottle): JsonResponse
    {
        $data = $request->validate([
            'favorite' => ['sometimes', 'boolean'],
            'repurchase_intent' => ['sometimes', 'nullable', Rule::in(['yes', 'maybe', 'no'])],
            'notes' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'market_price_chf' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:1000000', 'decimal:0,2'],
        ]);
        CurrentHost::get()->saveNote($bottle, $data);
        // Prix de marché : estimation commune de la collection, quel que soit l'hôte.
        if (array_key_exists('market_price_chf', $data)) {
            OwnerBottleNote::query()->updateOrCreate(['bottle_id' => $bottle->id], ['market_price_chf' => $data['market_price_chf']]);
        }

        return $this->fresh($bottle);
    }

    public function storeAcquisition(Request $request, Bottle $bottle): JsonResponse
    {
        $bottle->acquisitions()->create($this->validateAcquisition($request));
        AuditLog::record('acquisition.created', $bottle);

        return $this->fresh($bottle);
    }

    public function updateAcquisition(Request $request, Bottle $bottle, Acquisition $acquisition): JsonResponse
    {
        abort_unless($acquisition->bottle_id === $bottle->id, 404);
        $acquisition->update($this->validateAcquisition($request));
        AuditLog::record('acquisition.updated', $bottle);

        return $this->fresh($bottle);
    }

    public function destroyAcquisition(Bottle $bottle, Acquisition $acquisition): JsonResponse
    {
        abort_unless($acquisition->bottle_id === $bottle->id, 404);
        $acquisition->delete();
        AuditLog::record('acquisition.deleted', $bottle);

        return $this->fresh($bottle);
    }

    /** Note rapide /100, ou détail facultatif 5 × /20 (la note /100 en est alors la somme). */
    private function validateRating(Request $request): array
    {
        $rules = [
            'rated_on' => ['required', 'date', 'before_or_equal:today'],
            'score_100' => ['nullable', 'integer', 'min:0', 'max:100'],
            'detail_20' => ['nullable', 'array:'.implode(',', self::DETAIL_KEYS)],
            'value_for_money_10' => ['nullable', 'integer', 'min:0', 'max:10'],
            'comment' => ['nullable', 'string', 'max:2000'],
            // Évaluation rapide (lot 7b) : signaux facultatifs dans une liste fermée, sans doublon.
            // Liste JSON imposée (revue ChatGPT de la PR 62) : un objet {"a": "fruite"} serait relu comme un objet.
            'liked_signals' => ['sometimes', 'nullable', 'list', 'max:'.count(TastingSignals::POSITIVE)],
            'liked_signals.*' => ['distinct', Rule::in(array_keys(TastingSignals::POSITIVE))],
            'disliked_signals' => ['sometimes', 'nullable', 'list', 'max:'.count(TastingSignals::NEGATIVE)],
            'disliked_signals.*' => ['distinct', Rule::in(array_keys(TastingSignals::NEGATIVE))],
            'repurchase_intent' => ['sometimes', 'nullable', Rule::in(['yes', 'maybe', 'no'])],
        ] + Perceptions::rules();
        foreach (self::DETAIL_KEYS as $k) {
            // Demi-points acceptés, comme ETIF (17,5).
            $rules["detail_20.$k"] = ['required_with:detail_20', 'numeric', 'min:0', 'max:20', 'multiple_of:0.5'];
        }
        $data = validator($request->all(), $rules, [], ['score_100' => 'note sur 100'])
            ->after(function (Validator $v) use ($request) {
                if ($request->input('score_100') === null && ! $request->filled('detail_20')) {
                    $v->errors()->add('score_100', 'Indiquez une note sur 100 ou le détail sur 20.');
                }
            })->validate();

        $detail = $data['detail_20'] ?? null;
        $detail = $detail ? array_map(fn ($v) => round((float) $v * 2) / 2, array_intersect_key($detail, array_flip(self::DETAIL_KEYS))) : null;
        $score = $detail ? (int) round(array_sum($detail)) : $data['score_100'];

        return [
            'rated_on' => $data['rated_on'],
            'score_100' => $score,
            'detail_20' => $detail,
            'value_for_money' => $data['value_for_money_10'] ?? null,
            'comment' => $data['comment'] ?? null,
            // Liste vide = aucun signal (jamais un rejet) : enregistrée comme absente.
            'liked_signals' => array_values($data['liked_signals'] ?? []) ?: null,
            'disliked_signals' => array_values($data['disliked_signals'] ?? []) ?: null,
        ] + (array_key_exists('perceptions', $data) ? ['perceptions' => Perceptions::clean($data['perceptions'])] : []);
    }

    /** Intention de racheter, saisie avec l'évaluation rapide : elle reste une donnée de la bouteille. */
    private function saveIntent(Request $request, Bottle $bottle): void
    {
        if ($request->exists('repurchase_intent')) {
            CurrentHost::get()->saveNote($bottle, ['repurchase_intent' => $request->input('repurchase_intent')]);
        }
    }

    /** La saisie en cours est devenue un avis : son brouillon disparaît avec elle (décision 0073). */
    private function forgetDraft(Request $request, Bottle $bottle, int $rating = 0): void
    {
        RatingDraft::query()->where(['user_id' => $request->user()->id, 'bottle_id' => $bottle->id, 'rating_id' => $rating])->delete();
    }

    private function validateAcquisition(Request $request): array
    {
        return $request->validate([
            'price_chf' => ['nullable', 'numeric', 'min:0', 'max:99999999'],
            'acquired_on' => ['nullable', 'date', 'before_or_equal:today'],
            'acquired_on_precision' => ['nullable', Rule::in(['day', 'month', 'year'])],
            'supplier' => ['nullable', 'string', 'max:160'],
            'comment' => ['nullable', 'string', 'max:2000'],
        ]);
    }

    private function fresh(Bottle $bottle): JsonResponse
    {
        return response()->json(['bottle' => new AdminBottleResource($bottle->refresh()->load(AdminBottleResource::WITH))]);
    }
}
