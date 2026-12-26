<?php

namespace App\Backup;

use App\Support\WriteLock;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use RuntimeException;

/**
 * Essai complet de restauration à blanc (décision 0031), prérequis de la mise en production :
 * export chiffré de la collection réelle, restauration dans une base d'essai distincte et un
 * dossier temporaire, puis comparaison table par table avec la base courante.
 *
 * - La base courante n'est jamais écrite ; les écritures de l'administration attendent pendant
 *   l'essai (verrou des écritures), pour que la comparaison porte sur le même état.
 * - Mot de passe de l'export aléatoire, en mémoire seulement ; export et fichiers d'essai
 *   supprimés à la fin, réussite ou échec.
 * - Le compte rendu (sans donnée personnelle ni secret) est gardé pour Plus › Sauvegarde.
 */
final class RestoreDrill
{
    /** Garde-fou de nommage : la base d'essai se reconnaît à son nom. */
    public const TRIAL_SUFFIXES = ['_essai', '_restauration'];

    public const CONNECTION = 'essai_restauration';

    public static function reportPath(): string
    {
        return storage_path('app/private/essais/restauration.json');
    }

    /** @return array<string, mixed>|null */
    public static function last(): ?array
    {
        $path = self::reportPath();
        $data = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;

        return is_array($data) ? $data : null;
    }

    /**
     * @param  bool  $reset  vider la base d'essai (migrate:fresh) si elle contient déjà des données
     * @return array<string, mixed> compte rendu
     */
    public function run(string $trialDatabase, ?string $workDir = null, bool $reset = false): array
    {
        $trial = $this->trialConnection($trialDatabase);
        $work = $this->workDirectory($workDir);
        $started = microtime(true);
        $report = ['at' => now()->toIso8601String(), 'database' => $trialDatabase, 'ok' => false, 'error' => null,
            'tables' => [], 'rows' => 0, 'files' => 0, 'bytes' => 0, 'complete' => false, 'differences' => [], 'seconds' => 0.0];

        if (! WriteLock::acquire()) {
            File::deleteDirectory($work);
            DB::purge(self::CONNECTION);
            throw new RuntimeException('Une écriture ou une restauration est en cours : réessayer dans un instant.');
        }
        try {
            $this->prepareTrial($trial, $reset);
            $password = bin2hex(random_bytes(24));
            $export = (new Exporter)->create($password, $work.'/export');
            $report['bytes'] = $export['bytes'];
            mkdir($work.'/fichiers', 0700);
            $restored = (new Restorer($trial, $work.'/fichiers'))->restore($export['path'], $password);
            unset($password);
            $report['complete'] = $restored['complete'];
            $report['files'] = $restored['files'] + $restored['skipped'];

            $live = new TableDump(DB::connection(), storage_path('app/private'));
            $copy = new TableDump($trial, $work.'/fichiers');
            foreach ($live->exportedTables() as $table) {
                $a = $live->json($table);
                $same = hash_equals(hash('sha256', $a), hash('sha256', $copy->json($table)));
                $rows = $trial->table($table)->count();
                $report['tables'][] = ['table' => $table, 'rows' => $rows, 'identical' => $same];
                $report['rows'] += $rows;
                if (! $same) {
                    $report['differences'][] = $table;
                }
            }
            foreach ($this->filesDiffering($work.'/fichiers') as $relative) {
                $report['differences'][] = 'fichier '.$relative;
            }
            $report['ok'] = $report['differences'] === [] && $report['complete'];
            if (! $report['complete']) {
                $report['error'] = 'Export incomplet : des photos référencées manquaient déjà sur le disque.';
            } elseif (! $report['ok']) {
                $report['error'] = 'La copie restaurée diffère de la base courante : '.implode(', ', array_slice($report['differences'], 0, 10)).'.';
            }
        } catch (IncompleteExport $e) {
            $report['error'] = 'Export impossible : '.count($e->missing).' photo(s) référencée(s) absente(s) du disque.';
        } catch (\Throwable $e) {
            $report['error'] = self::diagnostic($e);
        } finally {
            WriteLock::release();
            File::deleteDirectory($work);
            DB::purge(self::CONNECTION);
        }
        $report['seconds'] = round(microtime(true) - $started, 1);
        $this->keep($report);

        return $report;
    }

    /**
     * Connexion à la base d'essai, vérifiée AVANT toute écriture : sur les connexions effectives
     * (SELECT DATABASE()), pas seulement sur les noms configurés. Toute configuration qui pourrait
     * remplacer la cible (DB_URL, connexions read/write séparées) est refusée.
     */
    private function trialConnection(string $name): Connection
    {
        $default = DB::getDefaultConnection();
        $base = (array) config("database.connections.{$default}");
        $current = (string) ($base['database'] ?? '');
        $suffixed = array_filter(self::TRIAL_SUFFIXES, fn (string $s) => str_ends_with($name, $s)) !== [];
        if (! preg_match('/^[A-Za-z0-9_]+$/', $name) || $name === $current || ! $suffixed) {
            throw new RuntimeException('La base d’essai doit être distincte de la base courante et finir par '.implode(' ou ', self::TRIAL_SUFFIXES).'.');
        }
        if (! in_array($base['driver'] ?? '', ['mysql', 'mariadb'], true)) {
            throw new RuntimeException('Essai de restauration possible seulement avec MariaDB ou MySQL.');
        }
        if (filled($base['url'] ?? null) || isset($base['read']) || isset($base['write'])) {
            throw new RuntimeException('Essai refusé : la connexion est décrite par DB_URL ou par des connexions séparées. Renseigner DB_HOST, DB_PORT et DB_DATABASE.');
        }
        Config::set('database.connections.'.self::CONNECTION, ['database' => $name, 'url' => null] + $base);
        DB::purge(self::CONNECTION);
        $trial = DB::connection(self::CONNECTION);

        $effective = fn (Connection $c): string => (string) ($c->selectOne('select database() as d')->d ?? '');
        $live = $effective(DB::connection());
        $target = $effective($trial);
        if ($target !== $name || $live === '' || $target === $live) {
            DB::purge(self::CONNECTION);
            throw new RuntimeException('Essai refusé : la base d’essai réellement ouverte n’est pas la base demandée, ou c’est la base courante.');
        }

        return $trial;
    }

    /** Diagnostic borné du compte rendu : jamais de requête SQL ni de valeur (le détail va au journal du serveur). */
    private static function diagnostic(\Throwable $e): string
    {
        if ($e instanceof \PDOException) {
            report($e);

            return 'Erreur de base de données (SQLSTATE '.mb_substr((string) $e->getCode(), 0, 5).') : détail dans le journal du serveur.';
        }
        if ($e::class === RuntimeException::class) {
            return mb_substr($e->getMessage(), 0, 300);
        }
        report($e);

        return 'Erreur inattendue ('.class_basename($e).') : détail dans le journal du serveur.';
    }

    /** Dossier de travail temporaire, hors du stockage et du code (même règle qu'un essai manuel). */
    private function workDirectory(?string $base): string
    {
        $base = rtrim($base ?: sys_get_temp_dir(), '/');
        if (! is_dir($base)) {
            throw new RuntimeException('Dossier de travail absent : '.$base.'.');
        }
        $work = $base.'/et-essai-'.bin2hex(random_bytes(6));
        if (! mkdir($work, 0700)) {
            throw new RuntimeException('Dossier de travail impossible à créer.');
        }
        try {
            Restorer::checkTrialDirectory($work);
        } catch (RuntimeException $e) {
            rmdir($work);
            throw $e;
        }

        return (string) realpath($work);
    }

    /** Schéma à jour dans la base d'essai ; contenu vidé seulement sur demande explicite. */
    private function prepareTrial(Connection $trial, bool $reset): void
    {
        $hasData = false;
        if (in_array('bottles', (new TableDump($trial, sys_get_temp_dir()))->tables(), true)) {
            foreach (ExportFormat::CONTENT_TABLES as $table) {
                if ($trial->getSchemaBuilder()->hasTable($table) && $trial->table($table)->exists()) {
                    $hasData = true;
                    break;
                }
            }
        }
        if ($hasData && ! $reset) {
            throw new RuntimeException('La base d’essai contient déjà des données (essai précédent) : relancer avec --reset pour la vider.');
        }
        Artisan::call($hasData ? 'migrate:fresh' : 'migrate', ['--database' => self::CONNECTION, '--force' => true]);
    }

    /** @return list<string> fichiers restaurés absents ou différents dans le stockage courant */
    private function filesDiffering(string $dir): array
    {
        $out = [];
        if (! is_dir($dir)) {
            return $out;
        }
        $root = storage_path('app/private');
        foreach (File::allFiles($dir, true) as $file) {
            $relative = str_replace('\\', '/', $file->getRelativePathname());
            $live = $root.'/'.$relative;
            if (! is_file($live) || ! hash_equals(hash_file('sha256', $live), hash_file('sha256', $file->getPathname()))) {
                $out[] = $relative;
            }
        }

        return $out;
    }

    /** @param  array<string, mixed>  $report */
    private function keep(array $report): void
    {
        $path = self::reportPath();
        if (! is_dir(dirname($path))) {
            mkdir(dirname($path), 0700, true);
        }
        file_put_contents($path, json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX);
        @chmod($path, 0600);
    }
}
