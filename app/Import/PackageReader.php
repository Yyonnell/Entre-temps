<?php

namespace App\Import;

use Illuminate\Support\Str;
use RuntimeException;
use ZipArchive;

/**
 * Ouverture défensive d'un dossier ETIF (répertoire ou archive .zip).
 *
 * Archive : pas de chemin absolu ni de « .. » (zip-slip), pas de lien
 * symbolique, extensions autorisées seulement, plafonds du nombre de fichiers
 * et de la taille décompressée (bombe zip). Extraction dans le disque privé.
 */
final class PackageReader
{
    public const ALLOWED_EXTENSIONS = ['json', 'jpg', 'jpeg', 'png', 'webp', 'heic'];

    /** @return string chemin du dossier prêt à lire */
    public static function open(string $path): string
    {
        if (is_dir($path)) {
            return rtrim($path, '/');
        }
        if (! is_file($path)) {
            throw new RuntimeException('Dossier ou archive introuvable.');
        }

        return self::extract($path, storage_path('app/private/imports/'.Str::uuid7()));
    }

    public static function extract(string $zipPath, string $target): string
    {
        $zip = new ZipArchive;
        if ($zip->open($zipPath, ZipArchive::RDONLY) !== true) {
            throw new RuntimeException('Archive illisible.');
        }
        // Une sauvegarde complète n'est pas un dossier ETIF : elle se restaure, elle ne s'importe pas.
        if ($zip->locateName('manifeste.json') !== false && $zip->locateName('manifest.json') === false) {
            $zip->close();
            throw new RuntimeException('Ce fichier est une sauvegarde complète de L’Entre-Temps, pas un dossier d’import ETIF : restaurez-la depuis Plus › Sauvegarde › Restaurer une sauvegarde.');
        }

        $maxFiles = (int) config('entretemps.import_max_files');
        $maxBytes = (int) config('entretemps.import_max_bytes');
        if ($zip->numFiles > $maxFiles) {
            throw new RuntimeException("Archive refusée : plus de {$maxFiles} fichiers.");
        }

        $entries = [];
        $total = 0;
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $stat = $zip->statIndex($i);
            $name = (string) $stat['name'];
            if (str_ends_with($name, '/')) {
                continue; // dossier
            }
            $zip->getExternalAttributesIndex($i, $opsys, $attr);
            if ($opsys === ZipArchive::OPSYS_UNIX && (($attr >> 16) & 0170000) === 0120000) {
                throw new RuntimeException("Archive refusée : lien symbolique ({$name}).");
            }
            if (str_starts_with($name, '/') || str_contains($name, '\\') || preg_match('#(^|/)\.\.(/|$)#', $name) || preg_match('#^[A-Za-z]:#', $name)) {
                throw new RuntimeException("Archive refusée : chemin interdit ({$name}).");
            }
            if (str_starts_with(basename($name), '.') || str_starts_with($name, '__MACOSX/')) {
                continue; // fichiers système ignorés (.DS_Store, __MACOSX)
            }
            $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
            if (! in_array($ext, self::ALLOWED_EXTENSIONS, true)) {
                throw new RuntimeException("Archive refusée : type de fichier non autorisé ({$name}).");
            }
            $total += (int) $stat['size'];
            if ($total > $maxBytes) {
                throw new RuntimeException('Archive refusée : taille décompressée trop grande.');
            }
            $entries[$i] = $name;
        }

        // Un dossier racine unique (« xxx.etimport/ ») est accepté et retiré.
        $prefix = '';
        $first = reset($entries);
        if ($first !== false && ! in_array('manifest.json', $entries, true)) {
            $prefix = explode('/', $first)[0].'/';
            foreach ($entries as $name) {
                if (! str_starts_with($name, $prefix)) {
                    throw new RuntimeException('Archive refusée : manifest.json absent de la racine.');
                }
            }
        }

        if (! is_dir($target) && ! mkdir($target, 0700, true)) {
            throw new RuntimeException('Dossier de travail impossible à créer.');
        }
        $actual = 0; // taille réellement écrite : la taille annoncée par l'archive peut mentir
        foreach ($entries as $i => $name) {
            $relative = substr($name, strlen($prefix));
            $dest = $target.'/'.$relative;
            if (! is_dir(dirname($dest))) {
                mkdir(dirname($dest), 0700, true);
            }
            $in = $zip->getStream($name);
            if ($in === false) {
                throw new RuntimeException("Lecture impossible ({$name}).");
            }
            $out = fopen($dest, 'wb');
            $written = stream_copy_to_stream($in, $out, $maxBytes - $actual + 1);
            fclose($in);
            fclose($out);
            $actual += (int) $written;
            if ($written === false || $actual > $maxBytes) {
                throw new RuntimeException('Archive refusée : taille décompressée trop grande.');
            }
        }
        $zip->close();

        return $target;
    }
}
