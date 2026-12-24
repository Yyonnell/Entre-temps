<?php

namespace App\Backup;

use App\Import\ImportSafety;
use App\Models\AiJob;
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
        // Contrôle de l'archive (long) hors verrou ; bilan et jeton ensuite, sous les verrous.
        $sha = (string) hash_file('sha256', $path);
        $preview = (new Restorer(DB::connection()))->analyse($path, $password);

        return $this->locked(function () use ($preview, $source, $id, $path, $sha) {
            if (! hash_equals($sha, (string) hash_file('sha256', $path))) {
                throw new StalePreview('La sauvegarde a changé pendant son contrôle : relancez le contrôle.');
            }
            foreach ($preview['tables'] as &$t) {
                $t['current'] = DB::table($t['table'])->count();
            }
            unset($t);
            $preview['currentMissing'] = count($this->currentMissing());
            // Effet sur la saisie assistée : file et propositions non appliquées décrivent l'état remplacé.
            $preview['aiPurge'] = [
                'jobs' => DB::table('ai_jobs')->whereIn('status', AiJob::OPEN)->count(),
                'proposals' => DB::table('ai_proposals')->where('status', 'proposee')->count(),
            ];
            $preview['token'] = $this->token($source, $id, $sha, time());

            return $preview;
        });
    }

    /**
     * Verrous des écritures de l'administration et des imports : rien ne change pendant
     * l'aperçu (bilan + jeton) ni entre sa revalidation et la fin du remplacement.
     *
     * @template T
     *
     * @param  callable(): T  $work
     * @return T
     */
    private function locked(callable $work): mixed
    {
        if (! WriteLock::acquire()) {
            throw new RestoreRefused('Une autre opération est en cours : réessayez dans un instant.');
        }
        try {
            if ((int) (DB::selectOne('SELECT GET_LOCK(?, 0) AS ok', [ImportSafety::LOCK])->ok ?? 0) !== 1) {
                throw new RestoreRefused('Un import est en cours d’application ou d’annulation : réessayez dans un instant.');
            }
            try {
                return $work();
            } finally {
                DB::selectOne('SELECT RELEASE_LOCK(?) AS ok', [ImportSafety::LOCK]);
            }
        } finally {
            WriteLock::release();
        }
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
        $copy = null;
        try {
            $result = $this->locked(function () use ($source, $id, $path, $password, $token, &$copy) {
                // Copie privée de la source, figée : c'est elle qui est revalidée puis restaurée.
                $copy = self::uploadDirectory().'/.en-cours-'.bin2hex(random_bytes(8)).'.zip';
                if (! is_dir(dirname($copy)) && ! mkdir(dirname($copy), 0700, true) && ! is_dir(dirname($copy))) {
                    throw new RestoreRefused('Dossier des restaurations impossible à créer.');
                }
                if (! copy($path, $copy)) {
                    throw new RestoreRefused('Sauvegarde impossible à lire pour la restauration.');
                }
                chmod($copy, 0600);
                $this->checkToken($source, $id, (string) hash_file('sha256', $copy), $token);
                // Mot de passe vérifié sur la source avant la sauvegarde préalable (chiffrée avec lui).
                try {
                    (new ExportReader($copy, $password))->close();
                } catch (\Throwable $e) {
                    throw new RestoreRefused($e->getMessage(), 0, $e);
                }
                try {
                    return $this->safety->run('avant-restauration', function () use ($copy, $password) {
                        // Sauvegarde préalable COMPLÈTE de l'état actuel, avec le même mot de passe : sans elle, rien n'est fait.
                        try {
                            $snapshot = (new Exporter)->create($password, null, false);
                        } catch (IncompleteExport $e) {
                            throw new RestoreRefused(count($e->missing).' photo(s) de la collection actuelle sont absentes de l’hébergement : la sauvegarde préalable serait incomplète, le retour arrière ne serait pas garanti. Restauration refusée.');
                        }
                        try {
                            $report = (new Restorer(DB::connection()))->replace($copy, $password, requireComplete: true);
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
            });
        } finally {
            if ($copy !== null) {
                @unlink($copy);
            }
        }

        // Après le commit : ces étapes ne doivent jamais faire croire à un échec de la restauration.
        $this->quietly(fn () => AuditLog::record('restore.applied', null, [
            'source' => $label,
            'created_at' => $result['report']['created_at'],
            'snapshot' => $result['snapshot'],
            'files' => $result['report']['files'],
            'complete' => $result['report']['complete'],
        ]));
        if (str_starts_with($path, self::uploadDirectory().'/') && ! str_contains(basename($path), '.en-cours-')) {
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

    /**
     * Empreinte exacte de la collection : contenu complet et ordonné de chaque table exportée
     * (TableDump, comme l'export), donc sensible à toute modification, même dans la même seconde
     * ou dans une table sans horodatage. Le journal d'audit en est exclu : la confirmation
     * d'identité ou un refus l'alimentent entre l'aperçu et l'application sans rien changer
     * à la collection (il reste dans la sauvegarde préalable).
     */
    private function state(): string
    {
        $dump = new TableDump(DB::connection(), storage_path('app/private'));
        $ctx = hash_init('sha256');
        foreach (array_diff($dump->exportedTables(), ['audit_log']) as $table) {
            hash_update($ctx, $table."\n".$dump->json($table));
        }

        return hash_final($ctx);
    }

    private function token(string $source, string $id, string $sourceSha, int $at): string
    {
        $mac = hash_hmac('sha256', implode('|', [$at, $source, $id, $sourceSha, $this->state()]), (string) config('app.key'));

        return $at.'.'.$mac;
    }

    private function checkToken(string $source, string $id, string $sourceSha, string $token): void
    {
        [$at] = explode('.', $token, 2) + [''];
        if (! ctype_digit($at) || time() - (int) $at > self::PREVIEW_TTL || ! hash_equals($this->token($source, $id, $sourceSha, (int) $at), $token)) {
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
