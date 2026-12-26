<?php

namespace App\Http\Controllers\Gestion;

use App\Backup\RestoreDrill;
use App\Backup\RestoreService;
use App\Backup\StalePreview;
use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Support\RecentAuth;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Plus › Sauvegarde › Restaurer (clôture du lot 1). Distinct de l'import ETIF : une
 * sauvegarde remplace toute la collection, un dossier ETIF ajoute des fiches.
 *
 * - Téléversement et contrôle : administrateur, TOTP confirmé, confirmation récente.
 * - Application : confirmation renforcée (mot de passe + code, jamais une passkey seule),
 *   saisie de « RESTAURER » et mot de passe de la sauvegarde.
 */
class RestoreController extends Controller
{
    public function __construct(private RestoreService $service) {}

    public function last(Request $request): JsonResponse
    {
        return response()->json([
            'last' => RestoreService::last(),
            'drill' => self::drill(),
            'confirmation' => RestoreService::CONFIRMATION,
            // Confirmation renforcée déjà faite : sinon l'écran la demande avant de commencer.
            'strong' => RecentAuth::isStrong($request),
        ]);
    }

    public function upload(Request $request): JsonResponse
    {
        $maxKb = (int) ceil((int) config('entretemps.restore_max_bytes') / 1024);
        $request->validate(['archive' => ['required', 'file', 'mimes:zip', "max:{$maxKb}"]], [
            'archive.max' => 'Archive trop volumineuse pour l’hébergement : restaurez-la depuis un export présent sur l’hébergement.',
            'archive.mimes' => 'Une sauvegarde est une archive .zip créée par « Exporter toute la collection ».',
        ], ['archive' => 'archive']);
        try {
            $token = RestoreService::keepUpload((string) $request->file('archive')->getRealPath());
        } catch (RuntimeException $e) {
            throw ValidationException::withMessages(['archive' => $e->getMessage()]);
        }
        AuditLog::record('restore.uploaded', null, ['bytes' => $request->file('archive')->getSize()]);

        return response()->json(['token' => $token], 201);
    }

    public function analyse(Request $request): JsonResponse
    {
        $data = $this->source($request);
        try {
            $preview = $this->service->analyse($data['source'], $data['id'], RestoreService::resolve($data['source'], $data['id']), $data['password']);
        } catch (RuntimeException $e) {
            AuditLog::record('restore.refused', null, ['step' => 'analyse', 'error' => mb_substr($e->getMessage(), 0, 300)]);
            throw ValidationException::withMessages(['password' => $e->getMessage()]);
        }

        return response()->json(['preview' => $preview]);
    }

    public function apply(Request $request): JsonResponse
    {
        $data = $this->source($request, [
            'confirmation' => ['required', 'string', Rule::in([RestoreService::CONFIRMATION])],
            'preview' => ['required', 'string', 'max:120'],
        ]);
        try {
            $path = RestoreService::resolve($data['source'], $data['id']);
            $result = $this->service->apply($data['source'], $data['id'], $path, $data['password'], $data['preview'], $data['source'] === 'export' ? $data['id'] : 'archive téléversée');
        } catch (StalePreview $e) {
            return response()->json(['message' => $e->getMessage(), 'error' => 'stale_preview'], 409);
        } catch (RuntimeException $e) {
            // Toute erreur levée ici survient avant le commit : rien n'a été modifié.
            $message = $e->getMessage();
            throw ValidationException::withMessages(['password' => str_contains($message, 'Rien n’a été modifié') ? $message : $message.' Rien n’a été modifié.']);
        }

        return response()->json($result + ['last' => RestoreService::last()]);
    }

    /**
     * @param  array<string, mixed>  $extra
     * @return array{source: string, id: string, password: string, preview?: string}
     */
    private function source(Request $request, array $extra = []): array
    {
        /** @var array{source: string, id: string, password: string, preview?: string} */
        return $request->validate([
            'source' => ['required', Rule::in(['export', 'upload'])],
            'id' => ['required', 'string', 'max:80'],
            'password' => ['required', 'string', 'max:200'],
        ] + $extra, [
            'preview.required' => 'Contrôlez la sauvegarde avant de la restaurer.',
            'confirmation.in' => 'Saisissez exactement '.RestoreService::CONFIRMATION.' pour confirmer.',
            'confirmation.required' => 'Saisissez exactement '.RestoreService::CONFIRMATION.' pour confirmer.',
        ]);
    }

    /** Dernier essai de restauration à blanc (app:restore-drill), sans le détail des tables. */
    private static function drill(): ?array
    {
        $d = RestoreDrill::last();

        return $d ? [
            'at' => $d['at'] ?? null, 'ok' => (bool) ($d['ok'] ?? false), 'error' => $d['error'] ?? null,
            'tables' => count($d['tables'] ?? []), 'rows' => (int) ($d['rows'] ?? 0), 'files' => (int) ($d['files'] ?? 0), 'seconds' => (float) ($d['seconds'] ?? 0),
        ] : null;
    }
}
