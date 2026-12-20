<?php

namespace App\Http\Controllers\Gestion\Collection;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Bottle;
use App\Models\BottleArchiveEvent;
use App\Models\Category;
use App\Support\CategoryFields;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** Actions groupées simples : changer la catégorie, changer le statut. */
class BulkController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $data = $request->validate([
            'ids' => ['required', 'array', 'min:1', 'max:200'],
            'ids.*' => ['uuid'],
            'action' => ['required', Rule::in(['category', 'status'])],
            'category' => ['required_if:action,category', 'nullable', 'string', Rule::exists('categories', 'slug')],
            'status' => ['required_if:action,status', 'nullable', Rule::in([Bottle::STATUS_AVAILABLE, Bottle::STATUS_FINISHED])],
        ]);

        $bottles = Bottle::query()->whereIn('uuid', $data['ids'])->get();
        $changed = 0;

        DB::transaction(function () use ($data, $bottles, &$changed) {
            if ($data['action'] === 'category') {
                $category = Category::query()->where('slug', $data['category'])->firstOrFail();
                foreach ($bottles as $b) {
                    if ($b->category_id === $category->id) {
                        continue;
                    }
                    // Les champs propres à l'ancien type ne s'appliquent plus : on ne garde que ceux du nouveau.
                    $b->forceFill([
                        'category_id' => $category->id,
                        'subcategory_id' => null,
                        'type_details' => CategoryFields::sanitize($category->slug, $b->type_details ?? []) ?: null,
                    ])->save();
                    $changed++;
                }
            } else {
                $finished = $data['status'] === Bottle::STATUS_FINISHED;
                foreach ($bottles as $b) {
                    if ($b->status === $data['status']) {
                        continue;
                    }
                    $b->forceFill(['status' => $data['status'], 'archived_at' => $finished ? now() : null])->save();
                    BottleArchiveEvent::log($b, $finished ? 'archived' : 'restored');
                    $changed++;
                }
            }
            AuditLog::record('bottle.bulk_'.$data['action'], null, [
                'count' => $changed, 'value' => $data['category'] ?? $data['status'] ?? null,
            ]);
        });

        return response()->json(['changed' => $changed]);
    }
}
