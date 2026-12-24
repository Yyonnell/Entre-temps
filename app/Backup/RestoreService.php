<?php

namespace App\Backup;

use App\Import\ImportSafety;
use App\Models\AuditLog;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Restauration d'une sauvegarde depuis l'administration (clôture du lot 1, 24.12).
 *
 * Source : un export présent sur l'hébergement, ou une archive téléversée (dossier privé
 * « restaurations », nom aléatoire, jamais listée ni servie). Séquence de l'application :
 * 1. verrou des imports et sauvegarde SQL vérifiée de la base (ImportSafety) ;
 * 2. sauvegarde préalable complète de l'état actuel (export chiffré avec le même mot de passe,
 *    listée dans les exports : c'est elle qui permet le retour arrière) ;
 * 3. remplacement contrôlé (Restorer::replace) : tout est vérifié avant, une transaction,
 *    contrôle des empreintes après ; le moindre écart annule tout.
 */
class RestoreService
{
    public const UPLOAD_DIR = 'app/private/restaurations';

    public const CONFIRMATION = 'RESTAURER';

    public function __construct(private ImportSafety $safety) {}

    public static function uploadDirectory(): string
    {
        return storage_path(self::UPLOAD_DIR);
    }

    /** Chemin d'une source validée : nom exact d'un export, ou jeton d'un téléversement. */
    public static function resolve(string $source, string $id): string
    {
        $path = match ($source) {
            'export' => preg_match(ExportFiles::NAME, $id) === 1 ? Exporter::directory().'/'.$id : null,
            'upload' => preg_match('/^[0-9a-f]{32}$/', $id) === 1 ? self::uploadDirectory().'/'.$id.'.zip' : null,
            default => null,
        };
        if ($path === null || ! is_file($path) || is_link($path)) {
            throw new RuntimeException('Sauvegarde introuvable : choisissez-la à nouveau.');
        }

        return $path;
    }

    /** Conserve une archive téléversée ; les téléversements de plus d'un jour sont retirés. */
    public static function keepUpload(string $tmp): string
    {
        $dir = self::uploadDirectory();
        if (! is_dir($dir) && ! mkdir($dir, 0700, true) && ! is_dir($dir)) {
            throw new RuntimeException('Dossier des restaurations impossible à créer.');
        }
        foreach (glob($dir.'/*.zip') ?: [] as $old) {
            if (filemtime($old) < time() - 86400) {
                @unlink($old);
            }
        }
        $token = bin2hex(random_bytes(16));
        if (! copy($tmp, $dir.'/'.$token.'.zip')) {
            throw new RuntimeException('Archive impossible à conserver pour la restauration.');
        }
        chmod($dir.'/'.$token.'.zip', 0600);

        return $token;
    }

    /** @return array<string, mixed> */
    public function analyse(string $path, string $password): array
    {
        return (new Restorer(DB::connection()))->analyse($path, $password);
    }

    /**
     * @return array{snapshot: string, report: array<string, mixed>}
     */
    public function apply(string $path, string $password, string $label): array
    {
        @set_time_limit(1800);
        $result = $this->safety->run('avant-restauration', function () use ($path, $password) {
            // Sauvegarde préalable de l'état actuel : même mot de passe, photos absentes signalées.
            $snapshot = (new Exporter)->create($password, null, true);
            try {
                $report = (new Restorer(DB::connection()))->replace($path, $password);
            } catch (\Throwable $e) {
                AuditLog::record('restore.failed', null, ['snapshot' => basename($snapshot['path']), 'error' => mb_substr($e->getMessage(), 0, 300)]);
                throw $e;
            }

            return ['snapshot' => basename($snapshot['path']), 'report' => $report];
        });

        // Le journal restauré est celui de la sauvegarde : l'opération y est inscrite ensuite.
        AuditLog::record('restore.applied', null, [
            'source' => $label,
            'created_at' => $result['report']['created_at'],
            'snapshot' => $result['snapshot'],
            'files' => $result['report']['files'],
            'complete' => $result['report']['complete'],
        ]);
        if (str_starts_with($path, self::uploadDirectory().'/')) {
            @unlink($path);
        }

        return $result;
    }

    /** Dernière restauration (journal) : sauvegarde préalable à proposer pour un retour arrière. */
    public static function last(): ?array
    {
        $entry = AuditLog::query()->where('action', 'restore.applied')->latest('id')->first();
        if ($entry === null) {
            return null;
        }
        $context = (array) $entry->context;
        $snapshot = (string) ($context['snapshot'] ?? '');

        return [
            'at' => $entry->created_at?->toIso8601String(),
            'source' => $context['source'] ?? null,
            'restoredFrom' => $context['created_at'] ?? null,
            'snapshot' => $snapshot,
            'snapshotAvailable' => preg_match(ExportFiles::NAME, $snapshot) === 1 && is_file(Exporter::directory().'/'.$snapshot),
        ];
    }
}
