<?php

namespace App\Http\Controllers\Gestion;

use App\Cutout\LocalCutout;
use App\Http\Controllers\Controller;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Modèle de détourage local (décision 0029, lot 5c) : servi à l'administrateur connecté avec TOTP
 * confirmé, jamais à une adresse publique (docs/licences/composants-tiers.md). Seuls les modèles
 * de LocalCutout::MODELS existent ; le fichier est lu dans resources/modeles/detourage/.
 */
class CutoutModelController extends Controller
{
    public function __invoke(string $model): BinaryFileResponse
    {
        $name = substr($model, 0, -strlen('.onnx'));
        $path = resource_path('modeles/detourage/'.$name.'.onnx');
        abort_unless(in_array($name, LocalCutout::MODELS, true) && is_file($path), 404);

        $response = response()->file($path, ['Content-Type' => 'application/octet-stream', 'X-Content-Type-Options' => 'nosniff']);
        // Cache du navigateur seulement (fichier fixe, empreinte vérifiée à la construction), jamais d'un intermédiaire.
        $response->setPrivate();
        $response->setMaxAge(2592000);
        $response->headers->addCacheControlDirective('immutable');

        return $response;
    }
}
