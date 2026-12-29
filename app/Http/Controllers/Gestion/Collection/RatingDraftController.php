<?php

namespace App\Http\Controllers\Gestion\Collection;

use App\Advice\TastingSignals;
use App\Hosts\CurrentHost;
use App\Http\Controllers\Controller;
use App\Models\Bottle;
use App\Models\OwnerRating;
use App\Models\RatingDraft;
use App\Support\Perceptions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Reprise des évaluations inachevées (décision 0073). Le brouillon appartient au compte connecté : aucun identifiant
 * d'auteur n'est lu dans la requête. Il garde la saisie telle quelle, même incomplète ; seul « Enregistrer » crée un avis.
 */
class RatingDraftController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        RatingDraft::query()->where('updated_at', '<', now()->subDays(RatingDraft::KEEP_DAYS))->delete();
        $drafts = RatingDraft::query()->where('user_id', $request->user()->id)->with('bottle:id,uuid,name,draft_source')
            ->whereHas('bottle', fn ($q) => $q->whereNull('draft_source'))->orderByDesc('updated_at')->limit(50)->get();

        return response()->json(['drafts' => $drafts->map(fn (RatingDraft $d) => [
            'bottle' => ['id' => $d->bottle->uuid, 'name' => $d->bottle->name],
            'ratingId' => $d->rating_id ?: null,
            'savedAt' => $d->updated_at->toIso8601String(),
        ])->values()]);
    }

    public function show(Request $request, Bottle $bottle): JsonResponse
    {
        $draft = $this->query($request, $bottle)->kept()->first();

        return response()->json(['draft' => $draft ? ['values' => ['perceptions' => (object) ($draft->payload['perceptions'] ?? []), 'detail' => (object) ($draft->payload['detail'] ?? [])] + $draft->payload, 'savedAt' => $draft->updated_at->toIso8601String()] : null]);
    }

    public function update(Request $request, Bottle $bottle): JsonResponse
    {
        $number = ['present', 'nullable', 'string', 'max:6', 'regex:/^[0-9.,]*$/'];
        $rules = [
            'rated_on' => ['present', 'nullable', 'string', 'max:10', 'regex:/^[0-9-]*$/'],
            'score' => $number,
            'value_for_money' => $number,
            'liked' => ['present', 'list', 'max:'.count(TastingSignals::POSITIVE)],
            'liked.*' => ['distinct', Rule::in(array_keys(TastingSignals::POSITIVE))],
            'disliked' => ['present', 'list', 'max:'.count(TastingSignals::NEGATIVE)],
            'disliked.*' => ['distinct', Rule::in(array_keys(TastingSignals::NEGATIVE))],
            'intent' => ['present', 'nullable', Rule::in(['yes', 'maybe', 'no'])],
            'intent_touched' => ['required', 'boolean'],
            'comment' => ['present', 'nullable', 'string', 'max:2000'],
            'detailed' => ['required', 'boolean'],
            'detail' => ['present', 'array:'.implode(',', OwnerDataController::DETAIL_KEYS)],
            'detail.*' => ['nullable', 'string', 'max:6', 'regex:/^[0-9.,]*$/'],
        ] + Perceptions::rules();
        $data = $request->validate($rules);
        $data['perceptions'] = Perceptions::clean($data['perceptions'] ?? []);

        $key = $this->key($request, $bottle);
        $draft = RatingDraft::query()->firstOrNew($key);
        $draft->fill(['payload' => $data])->save();
        $draft->touch();

        return response()->json(['savedAt' => $draft->updated_at->toIso8601String()]);
    }

    public function destroy(Request $request, Bottle $bottle): JsonResponse
    {
        $this->query($request, $bottle)->delete();

        return response()->json(['deleted' => true]);
    }

    /** @return array{user_id: int, bottle_id: int, rating_id: int} */
    private function key(Request $request, Bottle $bottle): array
    {
        $id = (int) ($request->validate(['evaluation' => ['sometimes', 'integer', 'min:1']])['evaluation'] ?? 0);
        if ($id > 0) {
            $rating = OwnerRating::query()->find($id);
            abort_unless($rating && $rating->bottle_id === $bottle->id && CurrentHost::get()->owns($rating), 404);
        }

        return ['user_id' => $request->user()->id, 'bottle_id' => $bottle->id, 'rating_id' => $id];
    }

    private function query(Request $request, Bottle $bottle)
    {
        return RatingDraft::query()->where($this->key($request, $bottle));
    }
}
