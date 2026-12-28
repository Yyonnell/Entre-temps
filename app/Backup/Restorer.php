<?php

namespace App\Backup;

use Illuminate\Database\Connection;
use RuntimeException;

/**
 * Restauration d'un export dans une installation neuve (sous-lot 1b-D, R12).
 *
 * Tout est contrôlé avant la moindre écriture : mot de passe, format, schéma (chaque
 * migration de l'export doit exister dans la base cible), base sans contenu, empreintes de
 * chaque table et de chaque fichier, absence de conflit avec un fichier existant. Les tables
 * sont ensuite remplacées dans une transaction et les fichiers copiés ; en cas d'échec, les
 * fichiers déjà copiés sont retirés. Enfin, chaque table est relue et son empreinte comparée
 * à celle du manifeste.
 */
class Restorer
{
    private string $root;

    public function __construct(private Connection $db, ?string $privateRoot = null)
    {
        $this->root = rtrim($privateRoot ?? storage_path('app/private'), '/');
    }

    /** Tables résumées dans l'aperçu d'une restauration (libellés pour l'administration). */
    public const SUMMARY = [
        'bottles' => 'Bouteilles', 'media' => 'Photos et visuels', 'owner_ratings' => 'Évaluations personnelles',
        'owner_bottle_notes' => 'Notes personnelles', 'acquisitions' => 'Achats', 'import_batches' => 'Dossiers d’import',
        'purchase_ideas' => 'Liste d’envies',
    ];

    /** @return array{created_at: string, complete: bool, tables: list<array{table: string, rows: int, ok: bool}>, files: int, skipped: int, missing: list<string>} */
    public function restore(string $path, string $password): array
    {
        return $this->run($path, $password, false);
    }

    /**
     * Remplacement de la collection actuelle par une sauvegarde (restauration depuis
     * l'administration). Mêmes contrôles qu'une restauration neuve, sauf la base vide : les
     * tables exportées sont vidées puis remplies dans une seule transaction. Le compte
     * administrateur, les passkeys, les sessions et les liens invités ne sont jamais touchés
     * (tables non exportées). Aucun fichier existant n'est supprimé ni écrasé.
     *
     * @return array{created_at: string, complete: bool, tables: list<array{table: string, rows: int, ok: bool}>, files: int, skipped: int, missing: list<string>}
     */
    public function replace(string $path, string $password, bool $requireComplete = false): array
    {
        return $this->run($path, $password, true, $requireComplete);
    }

    /**
     * Contrôle complet sans aucune écriture : mot de passe, format, schéma, empreinte de
     * chaque table et de chaque fichier, conflits de fichiers. Renvoie les conséquences.
     *
     * @return array{created_at: string, complete: bool, missing: int, files: int, skipped: int, tables: list<array{table: string, label: string, current: int, restored: int}>}
     */
    public function analyse(string $path, string $password): array
    {
        $reader = new ExportReader($path, $password);
        try {
            $m = $reader->manifest;
            $this->checkRoot();
            $this->checkSchema($m);
            $reader->checkAll();
            [$toWrite, $skipped] = $this->planFiles($reader);
            $tables = [];
            foreach (self::SUMMARY as $table => $label) {
                $tables[] = [
                    'table' => $table, 'label' => $label,
                    'current' => $this->db->table($table)->count(),
                    'restored' => (int) ($m['tables'][$table]['rows'] ?? 0),
                ];
            }

            return [
                'created_at' => $m['created_at'],
                'complete' => ($m['complete'] ?? true) && $m['missing_files'] === [],
                'missing' => count($m['missing_files']),
                'files' => count($toWrite),
                'skipped' => $skipped,
                'tables' => $tables,
            ];
        } finally {
            $reader->close();
        }
    }

    /** @return array{created_at: string, complete: bool, tables: list<array{table: string, rows: int, ok: bool}>, files: int, skipped: int, missing: list<string>} */
    private function run(string $path, string $password, bool $replace, bool $requireComplete = false): array
    {
        $reader = new ExportReader($path, $password);
        try {
            $m = $reader->manifest;
            if ($requireComplete && (! ($m['complete'] ?? true) || $m['missing_files'] !== [])) {
                throw new RuntimeException('Sauvegarde incomplète ('.count($m['missing_files']).' photo(s) manquaient dès l’export) : elle ne peut pas remplacer la collection.');
            }
            $this->checkRoot();
            $this->checkSchema($m);
            if (! $replace) {
                $this->checkEmpty();
            }
            $reader->checkAll();
            [$toWrite, $skipped] = $this->planFiles($reader);

            $written = [];
            try {
                foreach ($toWrite as $relative) {
                    $written[] = $this->writeFile($reader, $relative);
                }
                // Écritures et contrôle final dans la même transaction : un écart annule tout.
                $report = $this->writeTables($reader, fn () => $this->verify($m, $reader));
            } catch (\Throwable $e) {
                foreach (array_reverse($written) as $file) {
                    @unlink($file);
                }
                throw $e;
            }

            return [
                'created_at' => $m['created_at'],
                'complete' => ($m['complete'] ?? true) && $m['missing_files'] === [],
                'tables' => $report,
                'files' => count($toWrite),
                'skipped' => $skipped,
                'missing' => $m['missing_files'],
            ];
        } finally {
            $reader->close();
        }
    }

    /**
     * Dossier de restauration des fichiers : réel (pas un lien symbolique), et pour un essai,
     * entièrement séparé du stockage courant (ni dedans, ni le contenant) et vide.
     */
    public static function checkTrialDirectory(string $dir): void
    {
        $abs = rtrim(str_starts_with($dir, '/') ? $dir : getcwd().'/'.$dir, '/');
        $real = $dir === '' ? false : realpath($abs);
        if ($real === false || ! is_dir($real)) {
            throw new RuntimeException('Le dossier d’essai doit exister.');
        }
        // Aucun lien symbolique ni « .. » sur le chemin : le dossier réel est celui qui est nommé.
        if ($real !== $abs) {
            throw new RuntimeException('Le chemin du dossier d’essai ne doit passer par aucun lien symbolique.');
        }
        foreach ([storage_path(), base_path()] as $protected) {
            $p = (string) realpath($protected);
            if ($p !== '' && ($real === $p || str_starts_with($real.'/', $p.'/') || str_starts_with($p.'/', $real.'/'))) {
                throw new RuntimeException('Le dossier d’essai doit être hors du stockage et du code de l’application.');
            }
        }
        if ((new \FilesystemIterator($real))->valid()) {
            throw new RuntimeException('Le dossier d’essai doit être vide.');
        }
    }

    private function checkRoot(): void
    {
        if (! is_dir($this->root) || is_link($this->root)) {
            throw new RuntimeException('Dossier des fichiers absent ou lien symbolique : '.$this->root.'.');
        }
        $this->root = (string) realpath($this->root);
    }

    /** Copie contrôlée : aucun dossier intermédiaire ne peut mener hors du dossier cible. */
    private function writeFile(ExportReader $reader, string $relative): string
    {
        $target = $this->root.'/'.$relative;
        $dir = $this->root;
        foreach (array_slice(explode('/', $relative), 0, -1) as $part) {
            $dir .= '/'.$part;
            if (is_link($dir)) {
                throw new RuntimeException("Lien symbolique refusé dans le dossier cible : {$relative}.");
            }
            if (! is_dir($dir) && ! mkdir($dir, 0700) && ! is_dir($dir)) {
                throw new RuntimeException("Dossier impossible à créer : {$relative}.");
            }
        }
        if (! str_starts_with((string) realpath($dir).'/', $this->root.'/')) {
            throw new RuntimeException("Chemin hors du dossier cible : {$relative}.");
        }
        $tmp = $dir.'/.restauration-'.bin2hex(random_bytes(6));
        if (! $reader->extract($relative, $tmp)) {
            @unlink($tmp);
            throw new RuntimeException("Empreinte incorrecte pour le fichier {$relative}.");
        }
        chmod($tmp, 0600);
        if (file_exists($target) || is_link($target) || ! rename($tmp, $target)) {
            @unlink($tmp);
            throw new RuntimeException("Fichier impossible à placer : {$relative}.");
        }

        return $target;
    }

    /** @param  array<string, mixed>  $m */
    private function checkSchema(array $m): void
    {
        $have = $this->db->table('migrations')->pluck('migration')->all();
        $absent = array_values(array_diff($m['migrations'], $have));
        if ($absent) {
            throw new RuntimeException('La base cible n’est pas à jour : exécuter d’abord les migrations ('.implode(', ', array_slice($absent, 0, 3)).').');
        }
        $dump = new TableDump($this->db, $this->root);
        $tables = $dump->tables();
        foreach (array_keys($m['tables']) as $table) {
            if (! in_array($table, $tables, true)) {
                throw new RuntimeException("Table absente de la base cible : {$table}.");
            }
        }
    }

    private function checkEmpty(): void
    {
        foreach (ExportFormat::CONTENT_TABLES as $table) {
            if ($this->db->table($table)->exists()) {
                throw new RuntimeException("La base cible contient déjà des données ({$table}) : la restauration se fait uniquement dans une installation neuve.");
            }
        }
    }

    /** @return array{0: list<string>, 1: int} fichiers à écrire, fichiers déjà présents et identiques */
    private function planFiles(ExportReader $reader): array
    {
        $write = [];
        $skipped = 0;
        foreach ($reader->manifest['files'] as $file) {
            $target = $this->root.'/'.$file['path'];
            if (is_link($target)) {
                throw new RuntimeException('Lien symbolique refusé : '.$file['path'].'.');
            }
            if (file_exists($target)) {
                if (hash_equals($file['sha256'], (string) hash_file('sha256', $target))) {
                    $skipped++;

                    continue;
                }
                throw new RuntimeException('Un fichier différent existe déjà : '.$file['path'].'. Rien n’a été modifié.');
            }
            $write[] = $file['path'];
        }

        return [$write, $skipped];
    }

    /**
     * @template T
     *
     * @param  callable(): T  $check  contrôle final, exécuté avant le commit
     * @return T
     */
    private function writeTables(ExportReader $reader, callable $check): mixed
    {
        $dump = new TableDump($this->db, $this->root);
        $this->db->statement('SET FOREIGN_KEY_CHECKS=0');
        try {
            return $this->db->transaction(function () use ($reader, $dump, $check) {
                foreach (ExportFormat::PURGED_ON_RESTORE as $table) {
                    if ($this->db->getSchemaBuilder()->hasTable($table)) {
                        $this->db->table($table)->delete();
                    }
                }
                foreach (ExportFormat::CLEARED_WHEN_ABSENT as $table) {
                    if (! array_key_exists($table, $reader->manifest['tables']) && $this->db->getSchemaBuilder()->hasTable($table)) {
                        $this->db->table($table)->delete();
                    }
                }
                foreach (array_keys($reader->manifest['tables']) as $table) {
                    $columns = $dump->columns($table);
                    $rows = $reader->rows($table);
                    // Données de référence posées par les migrations (catégories, axes…) : remplacées par celles de l'export.
                    $this->db->table($table)->delete();
                    foreach (array_chunk($rows, 200) as $chunk) {
                        $this->db->table($table)->insert(array_map(function (array $row) use ($table, $columns, $dump) {
                            $unknown = array_diff(array_keys($row), $columns);
                            if ($unknown) {
                                throw new RuntimeException("Colonne inconnue dans {$table} : ".implode(', ', $unknown).'.');
                            }

                            return $dump->local($table, $row);
                        }, $chunk));
                    }
                    // Sauvegarde antérieure à l'inscription immédiate (0061) : ces carnets étaient tous nés d'un lien reçu par
                    // e-mail. Les laisser « non vérifiés » obligerait à passer par un hôte au premier mot de passe oublié.
                    if ($table === 'guests' && ! in_array('email_verified_at', $reader->manifest['tables'][$table]['columns'] ?? [], true)) {
                        $this->db->table($table)->update(['email_verified_at' => $this->db->raw('COALESCE(created_at, CURRENT_TIMESTAMP)')]);
                    }
                }

                return $check();
            });
        } finally {
            $this->db->statement('SET FOREIGN_KEY_CHECKS=1');
        }
    }

    /**
     * Contrôle final, dans la transaction : empreinte et nombre de lignes de chaque table,
     * intégrité référentielle (les contraintes étaient suspendues pendant l'écriture),
     * empreinte de chaque fichier réellement présent dans le dossier cible.
     *
     * @param  array<string, mixed>  $m
     * @return list<array{table: string, rows: int, ok: bool}>
     */
    private function verify(array $m, ExportReader $reader): array
    {
        $this->checkReferences(array_keys($m['tables']));
        foreach ($m['files'] as $file) {
            $target = $this->root.'/'.$file['path'];
            if (is_link($target) || ! is_file($target) || ! hash_equals($file['sha256'], (string) hash_file('sha256', $target))) {
                throw new RuntimeException('Fichier restauré absent ou différent : '.$file['path'].'.');
            }
        }

        $dump = new TableDump($this->db, $this->root);
        $report = [];
        $failed = [];
        foreach ($m['tables'] as $table => $expected) {
            // Une base cible plus récente peut avoir des colonnes en plus : seules celles de l'export comptent.
            $keep = array_flip($expected['columns'] ?? $dump->columns($table));
            $json = TableDump::encode(array_map(fn (array $row) => array_intersect_key($row, $keep), $dump->rows($table)));
            $rows = count(json_decode($json, true, 512, JSON_THROW_ON_ERROR));
            $ok = $rows === $expected['rows'] && hash_equals($expected['sha256'], hash('sha256', $json));
            $report[] = ['table' => $table, 'rows' => $rows, 'ok' => $ok];
            if (! $ok) {
                $failed[] = $table;
            }
        }
        if ($failed) {
            throw new RuntimeException('Contrôle après restauration en échec pour : '.implode(', ', $failed).'.');
        }

        return $report;
    }

    /** @param  list<string>  $tables */
    private function checkReferences(array $tables): void
    {
        $keys = $this->db->select(
            'select constraint_name as n, table_name as t, column_name as c, referenced_table_name as rt, referenced_column_name as rc
             from information_schema.key_column_usage
             where table_schema = database() and referenced_table_name is not null order by constraint_name, ordinal_position',
        );
        $groups = [];
        foreach ($keys as $k) {
            if (in_array($k->t, $tables, true)) {
                $groups[$k->t.'|'.$k->n][] = $k;
            }
        }
        $broken = [];
        foreach ($groups as $cols) {
            $first = $cols[0];
            $q = $this->db->table("{$first->t} as enfant")
                ->leftJoin("{$first->rt} as parent", function ($join) use ($cols) {
                    foreach ($cols as $c) {
                        $join->on("enfant.{$c->c}", '=', "parent.{$c->rc}");
                    }
                })
                ->whereNull("parent.{$first->rc}");
            foreach ($cols as $c) {
                $q->whereNotNull("enfant.{$c->c}");
            }
            if ($q->exists()) {
                $broken[] = "{$first->t}.".implode('+', array_map(fn ($c) => $c->c, $cols))." → {$first->rt}";
            }
        }
        if ($broken) {
            throw new RuntimeException('Intégrité référentielle rompue après restauration : '.implode(', ', $broken).'.');
        }
    }
}
