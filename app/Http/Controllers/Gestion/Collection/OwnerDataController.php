<?php

namespace App\Http\Controllers\Gestion\Collection;

use App\Http\Controllers\Controller;
use App\Http\Resources\AdminBottleResource;
use App\Models\Acquisition;
use App\Models\AuditLog;
use App\Models\Bottle;
use App\Models\OwnerBottleNote;
use App\Models\OwnerRating;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Données PRIVÉES de Lionel sur une référence : évaluations datées, achats,
 * favori, intention de racheter, notes. Jamais exposées à la carte, sauf la
 * dernière note /100 et son commentaire selon les deux réglages globaux.
 */
class OwnerDataController extends Controller
{
    public const DETAIL_KEYS = ['nose', 'palate', 'finish', 'balance', 'pleasure'];

    public function storeRating(Request $request, Bottle $bottle): JsonResponse
    {
        $data = $this->validateRating($request);
        $bottle->ownerRatings()->create($data);
        AuditLog::record('owner_rating.created', $bottle);

        return $this->fresh($bottle);
    }

    public function updateRating(Request $request, Bottle $bottle, OwnerRating $rating): JsonResponse
    {
        abort_unless($rating->bottle_id === $bottle->id, 404);
        $rating->update($this->validateRating($request));
        AuditLog::record('owner_rating.updated', $bottle);

        return $this->fresh($bottle);
    }

    public function destroyRating(Bottle $bottle, OwnerRating $rating): JsonResponse
    {
        abort_unless($rating->bottle_id === $bottle->id, 404);
        $rating->delete();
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
        OwnerBottleNote::query()->updateOrCreate(['bottle_id' => $bottle->id], $data);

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
        ];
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
        ];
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
