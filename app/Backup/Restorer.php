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

    /** @return array{created_at: string, tables: list<array{table: string, rows: int, ok: bool}>, files: int, skipped: int, missing: list<string>} */
    public function restore(string $path, string $password): array
    {
        $reader = new ExportReader($path, $password);
        try {
            $m = $reader->manifest;
            $this->checkSchema($m);
            $this->checkEmpty();
            $reader->checkAll();
            [$toWrite, $skipped] = $this->planFiles($reader);

            $written = [];
            try {
                foreach ($toWrite as $relative) {
                    $target = $this->root.'/'.$relative;
                    $dir = dirname($target);
                    if (! is_dir($dir) && ! mkdir($dir, 0700, true) && ! is_dir($dir)) {
                        throw new RuntimeException("Dossier impossible à créer : {$relative}.");
                    }
                    $tmp = $dir.'/.restauration-'.bin2hex(random_bytes(6));
                    $ok = $reader->extract($relative, $tmp);
                    if (! $ok) {
                        @unlink($tmp);
                        throw new RuntimeException("Empreinte incorrecte pour le fichier {$relative}.");
                    }
                    chmod($tmp, 0600);
                    rename($tmp, $target);
                    $written[] = $target;
                }
                $this->writeTables($reader);
            } catch (\Throwable $e) {
                foreach ($written as $file) {
                    @unlink($file);
                }
                throw $e;
            }

            return [
                'created_at' => $m['created_at'],
                'tables' => $this->verify($m),
                'files' => count($toWrite),
                'skipped' => $skipped,
                'missing' => $m['missing_files'],
            ];
        } finally {
            $reader->close();
        }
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

    private function writeTables(ExportReader $reader): void
    {
        $dump = new TableDump($this->db, $this->root);
        $this->db->statement('SET FOREIGN_KEY_CHECKS=0');
        try {
            $this->db->transaction(function () use ($reader, $dump) {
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
                }
            });
        } finally {
            $this->db->statement('SET FOREIGN_KEY_CHECKS=1');
        }
    }

    /**
     * @param  array<string, mixed>  $m
     * @return list<array{table: string, rows: int, ok: bool}>
     */
    private function verify(array $m): array
    {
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
}
