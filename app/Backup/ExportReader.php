<?php

namespace App\Backup;

use RuntimeException;
use ZipArchive;

/**
 * Lecture contrôlée d'un export : mot de passe, format, empreintes. Les chemins viennent du
 * manifeste et sont validés (jamais de « .. » ni de chemin absolu) ; aucun nom d'entrée de
 * l'archive n'est utilisé tel quel pour écrire sur le disque.
 */
class ExportReader
{
    private ZipArchive $zip;

    /** @var array{format: string, version: int, created_at: string, migrations: list<string>, tables: array<string, array{rows: int, sha256: string, columns: list<string>}>, files: list<array{path: string, sha256: string, bytes: int}>, missing_files: list<string>, excluded: array<string, string>} */
    public array $manifest;

    public function __construct(string $path, string $password)
    {
        $this->zip = new ZipArchive;
        if (! is_file($path) || $this->zip->open($path, ZipArchive::RDONLY | ZipArchive::CHECKCONS) !== true) {
            throw new RuntimeException('Archive d’export illisible ou endommagée.');
        }
        $this->zip->setPassword($password);

        if ($this->zip->locateName('manifeste.json') === false) {
            $etif = $this->zip->locateName('manifest.json', ZipArchive::FL_NODIR) !== false;
            $this->zip->close();
            throw new RuntimeException($etif
                ? 'Ce fichier est un dossier d’import ETIF, pas une sauvegarde : importez-le depuis Plus › Imports.'
                : 'Ce fichier n’est pas une sauvegarde de L’Entre-Temps.');
        }
        $raw = $this->zip->getFromName('manifeste.json');
        if ($raw === false) {
            $this->zip->close();
            throw new RuntimeException('Mot de passe incorrect, ou archive qui n’est pas un export de L’Entre-Temps.');
        }
        $manifest = json_decode($raw, true);
        if (! is_array($manifest) || ($manifest['format'] ?? null) !== ExportFormat::FORMAT) {
            $this->zip->close();
            throw new RuntimeException('Ce fichier n’est pas un export de L’Entre-Temps.');
        }
        if (($manifest['version'] ?? null) !== ExportFormat::VERSION) {
            $this->zip->close();
            throw new RuntimeException('Version d’export non prise en charge : '.json_encode($manifest['version'] ?? null).'.');
        }
        foreach ($manifest['files'] ?? [] as $file) {
            if (! self::safePath((string) ($file['path'] ?? ''))) {
                $this->zip->close();
                throw new RuntimeException('Chemin de fichier refusé dans le manifeste.');
            }
        }
        foreach (array_keys($manifest['tables'] ?? []) as $table) {
            if (! in_array($table, ExportFormat::TABLES, true)) {
                $this->zip->close();
                throw new RuntimeException('Table refusée dans le manifeste : '.$table.'.');
            }
        }
        $this->manifest = $manifest;
    }

    public static function safePath(string $path): bool
    {
        return $path !== '' && ! str_starts_with($path, '/') && ! str_contains($path, '\\')
            && ! in_array('..', explode('/', $path), true) && ! str_contains($path, "\0");
    }

    /** @return list<array<string, mixed>> lignes de la table, après contrôle de l'empreinte */
    public function rows(string $table): array
    {
        $json = $this->zip->getFromName("base/{$table}.json");
        $expected = $this->manifest['tables'][$table]['sha256'] ?? null;
        if ($json === false || ! is_string($expected) || ! hash_equals($expected, hash('sha256', $json))) {
            throw new RuntimeException("Empreinte incorrecte pour la table {$table} : export altéré, restauration refusée.");
        }
        $rows = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        if (! is_array($rows) || count($rows) !== $this->manifest['tables'][$table]['rows']) {
            throw new RuntimeException("Nombre de lignes incohérent pour la table {$table}.");
        }

        return $rows;
    }

    /** Copie un fichier de l'archive vers $target en contrôlant son empreinte ; renvoie false si elle diffère. */
    public function extract(string $relative, string $target): bool
    {
        $stream = $this->zip->getStream('fichiers/'.$relative);
        if ($stream === false) {
            return false;
        }
        $out = fopen($target, 'xb');
        if ($out === false) {
            fclose($stream);

            return false;
        }
        $ctx = hash_init('sha256');
        while (! feof($stream)) {
            $chunk = fread($stream, 1 << 20);
            if ($chunk === false) {
                break;
            }
            hash_update($ctx, $chunk);
            fwrite($out, $chunk);
        }
        fclose($stream);
        fclose($out);

        return hash_equals($this->expected($relative), hash_final($ctx));
    }

    /** Empreinte d'un fichier de l'archive, sans l'écrire. */
    public function fileHash(string $relative): ?string
    {
        $stream = $this->zip->getStream('fichiers/'.$relative);
        if ($stream === false) {
            return null;
        }
        $ctx = hash_init('sha256');
        while (! feof($stream)) {
            $chunk = fread($stream, 1 << 20);
            if ($chunk === false) {
                break;
            }
            hash_update($ctx, $chunk);
        }
        fclose($stream);

        return hash_final($ctx);
    }

    public function expected(string $relative): string
    {
        foreach ($this->manifest['files'] as $file) {
            if ($file['path'] === $relative) {
                return $file['sha256'];
            }
        }

        return '';
    }

    /** Contrôle complet : chaque table et chaque fichier correspondent au manifeste. */
    public function checkAll(): void
    {
        foreach (array_keys($this->manifest['tables']) as $table) {
            $this->rows($table);
        }
        foreach ($this->manifest['files'] as $file) {
            $hash = $this->fileHash($file['path']);
            if ($hash === null || ! hash_equals($file['sha256'], $hash)) {
                throw new RuntimeException('Empreinte incorrecte pour le fichier '.$file['path'].' : export altéré.');
            }
        }
    }

    public function close(): void
    {
        $this->zip->close();
    }
}
