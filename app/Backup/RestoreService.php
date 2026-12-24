<?php

namespace App\Backup;

use App\Import\ImportSafety;
use App\Models\AuditLog;
use App\Support\WriteLock;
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
 * Le tout sous le verrou des écritures (WriteLock) et seulement avec un jeton d'aperçu encore
 * valide : la source et la collection doivent être celles qui ont été contrôlées.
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

    /** Validité d'un aperçu : au-delà, il faut contrôler à nouveau. */
    public const PREVIEW_TTL = 900;

    /**
     * Contrôle complet sans écriture, et jeton d'aperçu lié à la source exacte (empreinte du
     * fichier) et à l'état de la collection : toute modification de l'une ou de l'autre le périme.
     *
     * @return array<string, mixed>
     */
    public function analyse(string $source, string $id, string $path, string $password): array
    {
        $preview = (new Restorer(DB::connection()))->analyse($path, $password);
        $preview['currentMissing'] = count($this->currentMissing());
        $preview['token'] = $this->token($source, $id, $path, time());

        return $preview;
    }

    /**
     * @return array{snapshot: string, report: array<string, mixed>}
     *
     * @throws RestoreRefused rien n'a été modifié
     * @throws StalePreview la source ou la collection a changé depuis l'aperçu
     */
    public function apply(string $source, string $id, string $path, string $password, string $token, string $label): array
    {
        @set_time_limit(1800);
        // Aucune écriture de l'administration ne peut s'intercaler jusqu'à la fin du remplacement.
        if (! WriteLock::acquire()) {
            throw new RestoreRefused('Une autre opération est en cours : réessayez dans un instant.');
        }
        try {
            $this->checkToken($source, $id, $path, $token);
            // Mot de passe vérifié sur la source avant la sauvegarde préalable (chiffrée avec lui).
            try {
                (new ExportReader($path, $password))->close();
            } catch (\Throwable $e) {
                throw new RestoreRefused($e->getMessage(), 0, $e);
            }
            try {
                $result = $this->safety->run('avant-restauration', function () use ($path, $password) {
                    // Sauvegarde préalable COMPLÈTE de l'état actuel, avec le même mot de passe : sans elle, rien n'est fait.
                    try {
                        $snapshot = (new Exporter)->create($password, null, false);
                    } catch (IncompleteExport $e) {
                        throw new RestoreRefused(count($e->missing).' photo(s) de la collection actuelle sont absentes de l’hébergement : la sauvegarde préalable serait incomplète, le retour arrière ne serait pas garanti. Restauration refusée.');
                    }
                    try {
                        $report = (new Restorer(DB::connection()))->replace($path, $password, requireComplete: true);
                    } catch (\Throwable $e) {
                        $this->quietly(fn () => AuditLog::record('restore.failed', null, ['snapshot' => basename($snapshot['path']), 'error' => mb_substr($e->getMessage(), 0, 300)]));
                        throw $e;
                    }

                    return ['snapshot' => basename($snapshot['path']), 'report' => $report];
                });
            } catch (RestoreRefused|StalePreview $e) {
                throw $e;
            } catch (\Throwable $e) {
                // Avant le commit : la transaction a tout annulé, les fichiers copiés ont été retirés.
                throw new RestoreRefused($e->getMessage(), 0, $e);
            }
        } finally {
            WriteLock::release();
        }

        // Après le commit : ces étapes ne doivent jamais faire croire à un échec de la restauration.
        $this->quietly(fn () => AuditLog::record('restore.applied', null, [
            'source' => $label,
            'created_at' => $result['report']['created_at'],
            'snapshot' => $result['snapshot'],
            'files' => $result['report']['files'],
            'complete' => $result['report']['complete'],
        ]));
        if (str_starts_with($path, self::uploadDirectory().'/')) {
            $this->quietly(fn () => unlink($path));
        }

        return $result;
    }

    private function quietly(callable $step): void
    {
        try {
            $step();
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /** Photos référencées par la collection actuelle mais absentes du disque. @return list<string> */
    private function currentMissing(): array
    {
        $root = storage_path('app/private');

        return DB::table('media')->distinct()->pluck('path')
            ->map(fn ($p) => ltrim((string) $p, '/'))
            ->filter(fn (string $p) => $p !== '' && ! is_file($root.'/'.$p))
            ->values()->all();
    }

    /** Empreinte de l'état de la collection : nombre de lignes, plus grand identifiant, dernière modification. */
    private function state(): string
    {
        $schema = DB::connection()->getSchemaBuilder();
        $parts = [];
        foreach (ExportFormat::TABLES as $table) {
            if (! $schema->hasTable($table)) {
                continue;
            }
            $columns = $schema->getColumnListing($table);
            $select = ['COUNT(*) AS n'];
            if (in_array('id', $columns, true)) {
                $select[] = 'MAX(id) AS i';
            }
            if (in_array('updated_at', $columns, true)) {
                $select[] = 'MAX(updated_at) AS u';
            }
            $parts[$table] = (array) DB::table($table)->selectRaw(implode(', ', $select))->first();
        }

        return hash('sha256', json_encode($parts, JSON_THROW_ON_ERROR));
    }

    private function token(string $source, string $id, string $path, int $at): string
    {
        $mac = hash_hmac('sha256', implode('|', [$at, $source, $id, hash_file('sha256', $path), $this->state()]), (string) config('app.key'));

        return $at.'.'.$mac;
    }

    private function checkToken(string $source, string $id, string $path, string $token): void
    {
        [$at] = explode('.', $token, 2) + [''];
        if (! ctype_digit($at) || time() - (int) $at > self::PREVIEW_TTL || ! hash_equals($this->token($source, $id, $path, (int) $at), $token)) {
            throw new StalePreview('La sauvegarde ou la collection a changé depuis le contrôle, ou le contrôle date de plus de 15 minutes : contrôlez à nouveau avant de restaurer.');
        }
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
