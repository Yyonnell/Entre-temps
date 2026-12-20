<?php

namespace App\Http\Controllers\Gestion;

use App\Backup\Exporter;
use App\Backup\IncompleteExport;
use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Plus › Sauvegarde (sous-lot 1b-D). Toutes les routes : administrateur, TOTP confirmé et
 * confirmation récente (mot de passe + code ou passkey). Chaque création, téléchargement et
 * suppression est journalisé. Un nom de fichier n'est accepté que s'il suit le format exact
 * des exports : rien d'autre du disque ne peut être lu ni supprimé.
 */
class ExportController extends Controller
{
    private const NAME = '/^entretemps-export-(incomplet-)?\d{8}-\d{6}(-\d{1,3})?\.zip$/';

    public function index(): JsonResponse
    {
        $dir = Exporter::directory();
        $files = is_dir($dir) ? array_values(array_filter(scandir($dir) ?: [], fn (string $f) => preg_match(self::NAME, $f) === 1)) : [];
        rsort($files);

        return response()->json([
            'exports' => array_map(fn (string $f) => $this->present($dir.'/'.$f), $files),
            'minPassword' => Exporter::MIN_PASSWORD,
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'password' => ['required', 'string', 'min:'.Exporter::MIN_PASSWORD, 'max:200', 'confirmed'],
            'allow_incomplete' => ['sometimes', 'boolean'],
        ], [
            'password.min' => 'Le mot de passe de l’export doit compter au moins :min caractères.',
            'password.confirmed' => 'Les deux mots de passe diffèrent.',
        ]);

        @set_time_limit(900);
        try {
            $r = (new Exporter)->create($data['password'], null, (bool) ($data['allow_incomplete'] ?? false));
        } catch (IncompleteExport $e) {
            return response()->json([
                'message' => $e->getMessage(),
                'errors' => ['password' => [$e->getMessage()]],
                'missing' => $e->missing,
            ], 422);
        } catch (\RuntimeException $e) {
            throw ValidationException::withMessages(['password' => $e->getMessage()]);
        }
        AuditLog::record('export.created', null, ['file' => basename($r['path']), 'tables' => $r['tables'], 'files' => $r['files'], 'complete' => $r['complete'], 'missing' => count($r['missing'])]);

        return response()->json(['export' => $this->present($r['path']), 'missing' => $r['missing']], 201);
    }

    public function download(string $name): BinaryFileResponse
    {
        $path = $this->path($name);
        AuditLog::record('export.downloaded', null, ['file' => $name]);

        return response()->download($path, $name, [
            'Content-Type' => 'application/zip',
            'Cache-Control' => 'no-store, private',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function destroy(string $name): JsonResponse
    {
        $path = $this->path($name);
        @unlink($path.'.sha256');
        unlink($path);
        AuditLog::record('export.deleted', null, ['file' => $name]);

        return response()->json(['deleted' => $name]);
    }

    private function path(string $name): string
    {
        abort_unless(preg_match(self::NAME, $name) === 1, 404);
        $path = Exporter::directory().'/'.$name;
        abort_unless(is_file($path) && ! is_link($path), 404);

        return $path;
    }

    /** @return array{name: string, bytes: int, createdAt: string, sha256: string|null, complete: bool} */
    private function present(string $path): array
    {
        $sha = is_file($path.'.sha256') ? strtok((string) file_get_contents($path.'.sha256'), ' ') : false;

        return [
            'name' => basename($path),
            'bytes' => (int) filesize($path),
            'createdAt' => date(DATE_ATOM, (int) filemtime($path)),
            'sha256' => is_string($sha) && preg_match('/^[0-9a-f]{64}$/', $sha) ? $sha : null,
            // Le caractère incomplet est porté par le nom du fichier : il ne se perd pas.
            'complete' => ! str_contains(basename($path), '-incomplet-'),
        ];
    }
}
