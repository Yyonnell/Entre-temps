<?php

namespace App\Http\Controllers\Gestion\Collection;

use App\Http\Controllers\Controller;
use App\Http\Resources\AdminBottleResource;
use App\Merchant\ProductPhoto;
use App\Models\AuditLog;
use App\Models\Bottle;
use App\Support\BottlePhoto;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

/** Photo d'une source citée, retour à la photo de l'hôte, et contre-étiquette gardée comme preuve (décision 0105). */
class ProductPhotoController extends Controller
{
    public function store(Request $request, Bottle $bottle, ProductPhoto $photos): JsonResponse
    {
        $data = $request->validate(['token' => ['required', 'string', 'regex:/\A[A-Za-z0-9]{40}\z/'], 'confirmed' => ['boolean']]);
        $media = $photos->import($bottle, $data['token'], (bool) ($data['confirmed'] ?? false));
        AuditLog::record('bottle.source_photo_imported', $bottle, ['site' => $media->processing['site'] ?? null]);

        return $this->present($bottle, ['photo' => $media->uuid]);
    }

    public function restore(Bottle $bottle, ProductPhoto $photos): JsonResponse
    {
        $photos->restore($bottle);
        AuditLog::record('bottle.own_photo_restored', $bottle);

        return $this->present($bottle);
    }

    public function backLabel(Request $request, Bottle $bottle): JsonResponse
    {
        $request->validate(['photo' => ['required', 'file', 'max:20480']]);
        try {
            BottlePhoto::storeBack($bottle, $request->file('photo')->getRealPath());
        } catch (RuntimeException $e) {
            abort(422, $e->getMessage());
        }
        AuditLog::record('bottle.back_label_saved', $bottle);

        return $this->present($bottle);
    }

    /** @param  array<string, string>  $more */
    private function present(Bottle $bottle, array $more = []): JsonResponse
    {
        return response()->json($more + ['bottle' => new AdminBottleResource($bottle->refresh()->load(AdminBottleResource::WITH))]);
    }
}
