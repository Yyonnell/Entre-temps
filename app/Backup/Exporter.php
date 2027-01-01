<?php

namespace App\Backup;

use App\Import\ImportSafety;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Symfony\Component\Finder\Finder;
use ZipArchive;

/**
 * Export complet et chiffré (sous-lot 1b-D) : base (un fichier JSON par table), photos
 * et dossiers d'import, tableur lisible, manifeste d'empreintes SHA-256.
 *
 * - Archive ZIP chiffrée en AES-256 par un mot de passe choisi par Lionel (ouvrable aussi
 *   avec 7-Zip ou Keka) ; seul LISEZMOI.txt reste lisible sans mot de passe.
 * - Ni secret, ni session, ni jeton d'accès (ExportFormat::EXCLUDED).
 * - Lecture cohérente (une transaction), jamais pendant l'application d'un import.
 * - L'archive est relue et chaque fichier contrôlé contre le manifeste avant d'être proposée.
 */
class Exporter
{
    public const MIN_PASSWORD = 12;

    private Connection $db;

    private string $root;

    public function __construct(?Connection $db = null, ?string $privateRoot = null)
    {
        $this->db = $db ?? DB::connection();
        $this->root = rtrim($privateRoot ?? storage_path('app/private'), '/');
    }

    public static function directory(): string
    {
        return storage_path('app/private/exports');
    }

    /**
     * @param  bool  $allowIncomplete  accepter des photos référencées mais absentes du disque :
     *                                 l'export est alors marqué « incomplet » (nom, manifeste, LISEZMOI)
     * @return array{path: string, sha256: string, bytes: int, tables: int, rows: int, files: int, missing: list<string>, complete: bool}
     *
     * @throws IncompleteExport si des fichiers manquent et que l'export incomplet n'est pas accepté
     */
    public function create(string $password, ?string $directory = null, bool $allowIncomplete = false): array
    {
        if (mb_strlen($password) < self::MIN_PASSWORD) {
            throw new RuntimeException('Le mot de passe de l’export doit compter au moins '.self::MIN_PASSWORD.' caractères.');
        }
        $directory = rtrim($directory ?? self::directory(), '/');
        if (! is_dir($directory) && ! mkdir($directory, 0700, true)) {
            throw new RuntimeException('Dossier des exports impossible à créer.');
        }

        $got = (int) ($this->db->selectOne('SELECT GET_LOCK(?, 0) AS ok', [ImportSafety::LOCK])->ok ?? 0);
        if ($got !== 1) {
            throw new RuntimeException('Un import est en cours d’application ou d’annulation : réessayer dans un instant.');
        }

        $previousUmask = umask(0077);
        $path = null;

        try {
            // Fichiers manquants : connus avant d'écrire quoi que ce soit.
            $missing = array_values(array_filter($this->files(), fn (string $p) => ! is_file($this->root.'/'.$p)));
            if ($missing && ! $allowIncomplete) {
                throw new IncompleteExport($missing);
            }
            // Écriture sous un nom provisoire (jamais listé) : le nom définitif suit le manifeste écrit.
            $path = $directory.'/.export-en-cours-'.bin2hex(random_bytes(8)).'.zip';
            $result = $this->write($path, $password);
            // Un fichier a pu disparaître pendant l'écriture : le résultat fait foi, pas le contrôle préalable.
            if (! $result['complete'] && ! $allowIncomplete) {
                throw new IncompleteExport($result['missing']);
            }
            $this->verify($path, $password);

            $prefix = $directory.'/entretemps-export-'.($result['complete'] ? '' : 'incomplet-').now()->format('Ymd-His');
            $final = $prefix.'.zip';
            for ($i = 2; file_exists($final); $i++) {
                $final = "{$prefix}-{$i}.zip";
            }
            if (! rename($path, $final)) {
                throw new RuntimeException('Archive d’export impossible à nommer.');
            }
            $path = $final;
        } catch (\Throwable $e) {
            if ($path !== null) {
                @unlink($path);
            }
            throw $e;
        } finally {
            umask($previousUmask);
            $this->db->selectOne('SELECT RELEASE_LOCK(?) AS ok', [ImportSafety::LOCK]);
        }

        chmod($path, 0600);
        $sha = (string) hash_file('sha256', $path);
        file_put_contents($path.'.sha256', $sha.'  '.basename($path)."\n");
        chmod($path.'.sha256', 0600);

        return ['path' => $path, 'sha256' => $sha, 'bytes' => (int) filesize($path)] + $result;
    }

    /** @return array{tables: int, rows: int, files: int, missing: list<string>, complete: bool} */
    private function write(string $path, string $password): array
    {
        $zip = new ZipArchive;
        if ($zip->open($path, ZipArchive::CREATE | ZipArchive::EXCL) !== true) {
            throw new RuntimeException('Archive d’export impossible à créer.');
        }

        $dump = new TableDump($this->db, $this->root);
        $add = function (string $name, string $content, bool $compress = true) use ($zip, $password): void {
            $zip->addFromString($name, $content);
            $this->protect($zip, $name, $password, $compress);
        };

        $manifest = [
            'format' => ExportFormat::FORMAT,
            'version' => ExportFormat::VERSION,
            'created_at' => now()->toIso8601String(),
            'migrations' => $this->db->table('migrations')->orderBy('id')->pluck('migration')->all(),
            'tables' => [],
            'files' => [],
            'complete' => true,
            'missing_files' => [],
            'excluded' => ExportFormat::EXCLUDED,
        ];
        $rows = 0;

        // Une seule transaction de lecture : toutes les tables reflètent le même instant.
        $own = $this->db->transactionLevel() === 0;
        if ($own) {
            $this->db->beginTransaction();
        }
        try {
            foreach ($dump->exportedTables() as $table) {
                $json = $dump->json($table);
                $count = count(json_decode($json, true, 512, JSON_THROW_ON_ERROR));
                $rows += $count;
                $add("base/{$table}.json", $json);
                $manifest['tables'][$table] = ['rows' => $count, 'sha256' => hash('sha256', $json), 'columns' => $dump->columns($table)];
            }
            $add('tableur/collection.csv', (new CollectionCsv($this->db))->build());
            $files = $this->files();
        } finally {
            if ($own) {
                $this->db->rollBack();
            }
        }

        foreach ($files as $relative) {
            $absolute = $this->root.'/'.$relative;
            if (! is_file($absolute)) {
                $manifest['missing_files'][] = $relative;

                continue;
            }
            $zip->addFile($absolute, 'fichiers/'.$relative);
            $this->protect($zip, 'fichiers/'.$relative, $password, ! preg_match('/\.(jpe?g|png|webp|avif|heic|gif|zip)$/i', $relative));
            $manifest['files'][] = ['path' => $relative, 'sha256' => (string) hash_file('sha256', $absolute), 'bytes' => (int) filesize($absolute)];
        }

        $manifest['complete'] = $manifest['missing_files'] === [];
        $add('manifeste.json', json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n");
        $zip->addFromString('LISEZMOI.txt', ($manifest['complete'] ? '' : self::incompleteNotice($manifest['missing_files'])).self::readme());

        if (! $zip->close()) {
            throw new RuntimeException('Écriture de l’archive d’export échouée.');
        }

        return ['tables' => count($manifest['tables']), 'rows' => $rows, 'files' => count($manifest['files']), 'missing' => $manifest['missing_files'], 'complete' => $manifest['complete']];
    }

    private function protect(ZipArchive $zip, string $name, string $password, bool $compress): void
    {
        if (! $zip->setEncryptionName($name, ZipArchive::EM_AES_256, $password)) {
            throw new RuntimeException('Chiffrement AES-256 indisponible : export annulé.');
        }
        $zip->setCompressionName($name, $compress ? ZipArchive::CM_DEFLATE : ZipArchive::CM_STORE);
    }

    /**
     * Photos référencées par la base et dossiers des lots d'import. Les sauvegardes SQL et
     * les exports précédents ne sont jamais repris.
     *
     * @return list<string> chemins relatifs au disque privé
     */
    protected function files(): array
    {
        $ideas = $this->db->table('purchase_ideas')->get(['photo_path', 'cutout_path'])->flatMap(fn (object $i) => [$i->photo_path, $i->cutout_path]);
        $paths = $this->db->table('media')->orderBy('path')->distinct()->pluck('path')->concat($ideas)
            ->map(fn ($p) => ltrim((string) $p, '/'))
            ->filter(fn (string $p) => $p !== '' && ! str_contains($p, '..'))
            ->all();

        $imports = $this->root.'/'.ExportFormat::IMPORT_DIR;
        if (is_dir($imports)) {
            foreach ((new Finder)->files()->in($imports)->ignoreDotFiles(false)->sortByName() as $file) {
                if (! $file->isLink()) {
                    $paths[] = ExportFormat::IMPORT_DIR.'/'.str_replace('\\', '/', $file->getRelativePathname());
                }
            }
        }

        $paths = array_values(array_unique($paths));
        sort($paths);

        return $paths;
    }

    /** Relit l'archive avec le mot de passe et contrôle chaque fichier contre le manifeste. */
    public function verify(string $path, string $password): void
    {
        $reader = new ExportReader($path, $password);
        try {
            $reader->checkAll();
        } finally {
            $reader->close();
        }
    }

    /** @param  list<string>  $missing */
    private static function incompleteNotice(array $missing): string
    {
        return '!!! EXPORT INCOMPLET : '.count($missing)." fichier(s) référencé(s) par la base étaient absents du disque lors de l'export\n"
            ."(liste dans manifeste.json, clé missing_files). Cette archive ne permet pas une restauration complète.\n\n";
    }

    public static function readme(): string
    {
        return <<<'TXT'
            L'Entre-Temps — export complet de la collection
            ================================================

            Contenu (chiffré en AES-256 par le mot de passe choisi lors de l'export) :
            - manifeste.json : version, liste des tables et des fichiers avec leurs empreintes SHA-256 ;
            - base/*.json : une table par fichier (données de la collection, notes, évaluations,
              sources, historique des imports, journal) ;
            - fichiers/ : photos et visuels, dossiers des lots d'import ;
            - tableur/collection.csv : vue lisible dans un tableur (séparateur « ; »).

            Ne contient jamais : mot de passe ni secret TOTP du compte, passkeys, sessions,
            liens ou QR codes d'accès des invités.

            Ouvrir sans l'application : 7-Zip (Windows), Keka (macOS) ou `7z x` (Linux), avec le
            mot de passe de l'export. L'utilitaire d'archive intégré de macOS ne gère pas l'AES-256.

            Restaurer dans une installation neuve (base migrée, sans bouteilles) :
              php artisan app:restore-export <fichier.zip>
            puis recréer le compte (php artisan admin:create <email>), ses passkeys et les liens invités.
            Gardez une copie hors de l'hébergement et le mot de passe à part : sans lui, l'export est
            illisible.
            TXT;
    }
}
