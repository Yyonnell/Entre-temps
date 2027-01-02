<?php

namespace App\Http\Controllers\Gestion\Collection;

use App\Ai\VisualProposal;
use App\Cutout\LocalCutout;
use App\Http\Controllers\Controller;
use App\Http\Resources\AdminBottleResource;
use App\Merchant\ProductPhoto;
use App\Models\AuditLog;
use App\Models\Bottle;
use App\Support\BottlePhoto;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Détourage automatique local (décision 0029) : masque calculé sur l'appareil, visuel composé ici. */
class CutoutController extends Controller
{
    public function store(Request $request, Bottle $bottle): JsonResponse
    {
        $data = $request->validate([
            'masque' => ['required', 'file', 'max:10240'],
            'original' => ['required', 'uuid'],
            'photo_sha256' => ['required', 'string', 'regex:/^[0-9a-f]{64}$/'],
            'model' => ['required', 'string', Rule::in(LocalCutout::MODELS)],
        ]);
        $original = LocalCutout::original($bottle, $data['original'], $data['photo_sha256']);
        $path = (string) $request->file('masque')->getRealPath();
        if (BottlePhoto::sniff($path) !== 'image/png') {
            throw ValidationException::withMessages(['masque' => 'Le masque doit être une image PNG.']);
        }
        try {
            $mask = BottlePhoto::decode($path);
        } catch (\RuntimeException $e) {
            throw ValidationException::withMessages(['masque' => $e->getMessage()]);
        }
        $source = LocalCutout::store($bottle, $original, $mask, $data['model']);
        AuditLog::record('bottle.cutout_proposed', $bottle, ['model' => $data['model']]);

        return response()->json(['source' => $source, 'bottle' => $this->present($bottle)]);
    }

    /** Le détourage vu (empreinte) devient la photo principale ; la fiche n'est pas publiée pour autant. */
    public function approve(Request $request, Bottle $bottle): JsonResponse
    {
        $data = $request->validate(['source' => ['required', 'string', 'size:64']]);
        VisualProposal::approveGroup($bottle->id, LocalCutout::pending($bottle), $data['source']);
        ProductPhoto::settle($bottle);
        AuditLog::record('bottle.cutout_approved', $bottle);

        return response()->json(['bottle' => $this->present($bottle)]);
    }

    public function refuse(Request $request, Bottle $bottle): JsonResponse
    {
        $data = $request->validate(['source' => ['required', 'string', 'size:64']]);
        VisualProposal::refuseGroup(LocalCutout::pending($bottle), $data['source']);
        AuditLog::record('bottle.cutout_refused', $bottle);

        return response()->json(['bottle' => $this->present($bottle)]);
    }

    private function present(Bottle $bottle): AdminBottleResource
    {
        return new AdminBottleResource($bottle->refresh()->load(AdminBottleResource::WITH));
    }
}
