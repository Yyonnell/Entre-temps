<?php

namespace App\Import;

use App\Support\CategoryFields;
use Opis\JsonSchema\Errors\ErrorFormatter;
use Opis\JsonSchema\Helper;
use Opis\JsonSchema\Validator;

/**
 * Contrôles ETIF côté serveur : mêmes règles que scripts/validate-import.mjs
 * (schémas JSON + règles métier). Les erreurs d'une fiche ne bloquent qu'elle ;
 * celles du manifeste bloquent tout le dossier.
 */
final class EtifValidator
{
    public const SUPPORTED_MINOR = 2;

    private const SCHEMA_BASE = 'https://entre-temps.invalid/import/v1/';

    /** Catégories admises par caractéristique de type (miroir du validateur Node et de CategoryFields). */
    private const TYPE_DETAIL_CATEGORIES = [
        'whisky_style' => ['whisky'], 'peat_level' => ['whisky'], 'cask_strength' => ['whisky'], 'non_chill_filtered' => ['whisky'],
        'natural_colour' => ['whisky'], 'still_type' => ['whisky', 'rhum', 'armagnac'], 'raw_material' => ['rhum'], 'added_sugar' => ['rhum'],
        'gin_style' => ['gin'], 'botanicals' => ['gin', 'vermouths-et-aperitifs'], 'tequila_class' => ['tequila'], 'mezcal_category' => ['mezcal'],
        'agave_species' => ['tequila', 'mezcal'], 'agave_cooking' => ['tequila', 'mezcal'], 'additive_free' => ['tequila'],
        'cru' => ['cognac'], 'appellation' => ['armagnac', 'calvados'], 'fruit' => ['eaux-de-vie'], 'base_material' => ['vodka'],
        'base_spirit' => ['liqueurs'],
        'vermouth_style' => ['vermouths-et-aperitifs'], 'base_wine' => ['vermouths-et-aperitifs'],
        'bitterness' => ['vermouths-et-aperitifs'], 'sweetness' => ['vermouths-et-aperitifs'],
    ];

    private Validator $schemas;

    /** @var list<string> */
    private array $errors = [];

    /** @var list<string> */
    private array $warnings = [];

    /** @var array<string, array{file: string, data: array<string, mixed>|null, errors: list<string>, warnings: list<string>}> */
    private array $records = [];

    public function __construct()
    {
        $this->schemas = new Validator;
        $this->schemas->setMaxErrors(20);
        foreach (['manifest', 'record', 'notes'] as $name) {
            $this->schemas->resolver()->registerFile(self::SCHEMA_BASE."{$name}.schema.json", base_path("docs/import/schema/v1/{$name}.schema.json"));
        }
    }

    /**
     * @return array{manifest: array<string, mixed>|null, kind: string, errors: list<string>, warnings: list<string>,
     *     records: array<string, array{file: string, data: array<string, mixed>|null, errors: list<string>, warnings: list<string>}>}
     */
    public function validate(string $dir): array
    {
        // multipleOf : même tolérance que le validateur Node (Ajv multipleOfPrecision 9),
        // et même résultat que l'extension bcmath soit présente ou non.
        Helper::$useBCMath = false;
        Helper::$numberScale = 9;

        $this->errors = $this->warnings = $this->records = [];
        $manifest = $this->readJson($dir.'/manifest.json');
        if ($manifest === null) {
            $this->errors[] = 'manifest.json : absent ou JSON illisible';

            return $this->result(null, 'catalogue');
        }
        $this->schema($manifest, 'manifest', fn ($m) => $this->errors[] = "manifest.json : {$m}");
        $m = json_decode((string) json_encode($manifest), true);
        $kind = $m['package_kind'] ?? 'catalogue';
        $minor = self::minor($m['format_version'] ?? '1.0.0');
        if (isset($m['package_kind']) && $minor < 1) {
            $this->errors[] = 'manifest.json : package_kind réservé à ETIF 1.1';
        }
        if ($minor > self::SUPPORTED_MINOR) {
            $this->errors[] = "manifest.json : version {$m['format_version']} plus récente que celles lues (1.0 à 1.".self::SUPPORTED_MINOR.')';
        }
        if ($kind === 'notes' && ($m['contains_private_data'] ?? null) !== true) {
            $this->errors[] = 'manifest.json : un dossier de notes contient des données privées : contains_private_data doit valoir true';
        }

        $identityKeys = $mediaHashes = $noteTargets = [];
        $hasPrivate = false;
        foreach ($m['records'] ?? [] as $entry) {
            $id = (string) ($entry['record_id'] ?? '');
            $file = (string) ($entry['file'] ?? '');
            if (isset($this->records[$id])) {
                $this->errors[] = "manifest.json : record_id en double : {$id}";

                continue;
            }
            $this->records[$id] = ['file' => $file, 'data' => null, 'errors' => [], 'warnings' => []];
            $err = function (string $msg) use ($id) {
                $this->records[$id]['errors'][] = $msg;
            };
            $warn = function (string $msg) use ($id) {
                $this->records[$id]['warnings'][] = $msg;
            };

            $folder = $kind === 'notes' ? 'notes/' : 'records/';
            if (! str_starts_with($file, $folder)) {
                $err("dans un dossier « {$kind} », les fichiers sont sous {$folder}");
            }
            $path = $dir.'/'.$file;
            if ($file === '' || ! self::inside($dir, $path) || ! is_file($path)) {
                $err('fichier de fiche introuvable');

                continue;
            }
            if (basename($file, '.json') !== $id) {
                $err('le nom du fichier doit être <record_id>.json');
            }
            if (isset($entry['sha256']) && $entry['sha256'] !== hash_file('sha256', $path)) {
                $err('SHA-256 différent de celui du manifeste');
            }
            $raw = $this->readJson($path);
            if ($raw === null) {
                $err('JSON illisible');

                continue;
            }
            $valid = $this->schema($raw, $kind === 'notes' ? 'notes' : 'record', $err);
            $rec = json_decode((string) json_encode($raw), true);
            if (! $valid) {
                continue;
            }
            $this->records[$id]['data'] = $rec;
            if (($rec['record_id'] ?? null) !== $id) {
                $err('record_id différent de celui du manifeste');
            }
            if (self::minor($rec['format_version']) > self::SUPPORTED_MINOR) {
                $err("version {$rec['format_version']} plus récente que celles lues (1.0 à 1.".self::SUPPORTED_MINOR.')');
            }

            if ($kind === 'notes') {
                $hasPrivate = true;
                $t = $rec['target'];
                $key = isset($t['catalogue_record_id']) ? "catalogue:{$t['catalogue_record_id']}" : "bouteille:{$t['bottle_id']}";
                if (isset($noteTargets[$key])) {
                    $err("même bouteille visée que {$noteTargets[$key]} : regrouper les notes dans une seule fiche");
                }
                $noteTargets[$key] = $id;
                $this->ratingChecks($rec['private']['ratings'] ?? [], $err, $warn);

                continue;
            }

            $this->recordChecks($dir, $rec, $err, $warn, $mediaHashes);
            if (! empty($rec['private'])) {
                $hasPrivate = true;
            }
            $i = $rec['identity'];
            $key = implode('|', array_map(self::normalize(...), [
                $i['category'], $i['brand'] ?? $i['producer'] ?? $i['distillery'] ?? null, $i['name'], $i['expression'] ?? null,
                $i['age_years'] ?? $i['age_statement'] ?? null, $i['vintage'] ?? null, $i['edition'] ?? null, $i['batch'] ?? null,
                $i['volume_ml'] ?? null, $i['abv'] ?? null,
            ]));
            if (isset($identityKeys[$key])) {
                $warn("identité identique à {$identityKeys[$key]} (doublon probable)");
            }
            $identityKeys[$key] ??= $id;
        }

        if ($hasPrivate && ($m['contains_private_data'] ?? null) === false) {
            $this->errors[] = 'manifest.json : contains_private_data = false alors que des fiches contiennent des données privées';
        }

        return $this->result($m, $kind);
    }

    /**
     * Contrôle d'une seule fiche corrigée dans la gestion (mêmes règles qu'à l'analyse,
     * médias relus dans le dossier d'attente).
     *
     * @return array{data: array<string, mixed>|null, errors: list<string>, warnings: list<string>}
     */
    public function checkRecord(string $dir, string $kind, mixed $raw): array
    {
        Helper::$useBCMath = false;
        Helper::$numberScale = 9;
        $errors = $warnings = [];
        $err = function (string $msg) use (&$errors) {
            $errors[] = $msg;
        };
        $warn = function (string $msg) use (&$warnings) {
            $warnings[] = $msg;
        };
        $raw = is_array($raw) ? json_decode((string) json_encode($raw)) : $raw;
        if (! $this->schema($raw, $kind === 'notes' ? 'notes' : 'record', $err)) {
            return ['data' => null, 'errors' => $errors, 'warnings' => $warnings];
        }
        $rec = json_decode((string) json_encode($raw), true);
        if (self::minor($rec['format_version']) > self::SUPPORTED_MINOR) {
            $err("version {$rec['format_version']} plus récente que celles lues (1.0 à 1.".self::SUPPORTED_MINOR.')');
        }
        if ($kind === 'notes') {
            $this->ratingChecks($rec['private']['ratings'] ?? [], $err, $warn);
        } else {
            $hashes = [];
            $this->recordChecks($dir, $rec, $err, $warn, $hashes);
        }

        return ['data' => $rec, 'errors' => $errors, 'warnings' => $warnings];
    }

    /** @param  array<string, mixed>  $rec */
    private function recordChecks(string $dir, array $rec, callable $err, callable $warn, array &$mediaHashes): void
    {
        $minor = self::minor($rec['format_version']);
        if (! empty($rec['private'])) {
            $minor >= 1
                ? $err('ETIF 1.1 : les données personnelles (private) vont dans un dossier de notes séparé (package_kind = notes)')
                : $warn('données personnelles dans une fiche de catalogue : à séparer dans un dossier de notes (ETIF 1.1)');
        }
        foreach (array_keys($rec) as $key) {
            if (! str_starts_with($key, 'x_')) {
                continue;
            }
            preg_match('/price|prix|cost|paid|supplier|fournisseur|purchase|achat/i', $key)
                ? $err("{$key} : donnée privée dans une extension de catalogue ; à placer dans un dossier de notes (private.market_price_chf pour le prix du marché)")
                : $warn("{$key} : extension ignorée à l'import");
        }

        // Sources citées et citantes.
        $sourceIds = [];
        foreach ($rec['sources'] as $s) {
            if (isset($sourceIds[$s['id']])) {
                $err("source en double : {$s['id']}");
            }
            $sourceIds[$s['id']] = true;
        }
        $refs = [];
        foreach ($rec['axes'] ?? [] as $k => $v) {
            foreach ($v['source_ids'] ?? [] as $sid) {
                $refs[] = ["axes.{$k}", $sid];
            }
        }
        foreach ($rec['provenance'] ?? [] as $k => $v) {
            foreach ($v['source_ids'] ?? [] as $sid) {
                $refs[] = ["provenance.{$k}", $sid];
            }
        }
        foreach ($rec['story']['source_ids'] ?? [] as $sid) {
            $refs[] = ['story', $sid];
        }
        foreach ($rec['external_ratings'] ?? [] as $n => $r) {
            $refs[] = ["external_ratings[{$n}]", $r['source_id']];
            if ($r['score'] > $r['scale_max']) {
                $err("external_ratings[{$n}] : note supérieure à l'échelle");
            }
        }
        foreach ($rec['media'] as $md) {
            if (isset($md['rights']['source_id'])) {
                $refs[] = ["media.{$md['id']}.rights", $md['rights']['source_id']];
            }
        }
        $cited = [];
        foreach ($refs as [$field, $sid]) {
            $cited[$sid] = true;
            if (! isset($sourceIds[$sid])) {
                $err("{$field} cite une source inconnue ({$sid})");
            }
        }
        foreach (array_keys($sourceIds) as $sid) {
            if (! isset($cited[$sid])) {
                $warn("source {$sid} jamais citée");
            }
        }

        // Valeurs propres à 1.1.
        $category = $rec['identity']['category'];
        if ($minor < 1) {
            if (in_array($category, ['calvados', 'eaux-de-vie'], true)) {
                $err("catégorie {$category} réservée à ETIF 1.1");
            }
            if (isset($rec['identity']['type_details'])) {
                $err('identity.type_details réservé à ETIF 1.1');
            }
            foreach ($rec['axes'] ?? [] as $k => $v) {
                if (($v['value'] ?? null) === 0) {
                    $err("axes.{$k} : la valeur 0 (absent) est réservée à ETIF 1.1");
                }
            }
        }
        if ($minor < 2 && $category === 'vermouths-et-aperitifs') {
            $err('catégorie vermouths-et-aperitifs réservée à ETIF 1.2');
        }
        $details = $rec['identity']['type_details'] ?? [];
        foreach (array_keys($details) as $key) {
            if (! in_array($category, self::TYPE_DETAIL_CATEGORIES[$key] ?? [], true)) {
                $err("identity.type_details.{$key} n'est pas admis pour la catégorie {$category}");
            }
        }
        if (isset($details['appellation'])) {
            $allowed = $category === 'calvados' ? ['calvados', 'pays_d_auge', 'domfrontais'] : ['bas_armagnac', 'tenareze', 'haut_armagnac', 'armagnac'];
            if (! in_array($details['appellation'], $allowed, true)) {
                $err("appellation {$details['appellation']} incohérente avec la catégorie {$category}");
            }
        }
        if (($details['still_type'] ?? null) === 'mixed' && $category === 'armagnac') {
            $err('still_type mixed non admis pour l’armagnac');
        }
        // Miroir côté application : une clé hors CategoryFields serait silencieusement ignorée.
        foreach (array_keys(array_diff_key($details, CategoryFields::for($category))) as $key) {
            $warn("identity.type_details.{$key} non géré par l'application pour {$category} (ignoré)");
        }
        $this->ratingChecks($rec['private']['ratings'] ?? [], $err, $warn, $minor);

        $i = $rec['identity'];
        if (isset($i['age_years'], $i['vintage'], $i['bottled_year']) && $i['age_years'] > $i['bottled_year'] - $i['vintage']) {
            $warn('âge incohérent avec millésime et année de mise en bouteille');
        }
        if ($rec['collection']['status'] === 'finished' && ($rec['collection']['publish_on_validation'] ?? false)) {
            $warn('bouteille terminée : elle ne sera pas publiée sur la carte');
        }

        // Médias.
        $ids = [];
        foreach ($rec['media'] as $md) {
            $where = $md['id'];
            if (isset($ids[$md['id']])) {
                $err("{$where} : id de média en double");
            }
            $ids[$md['id']] = $md;
            if (! str_starts_with($md['file'], "media/{$rec['record_id']}/")) {
                $err("{$where} : le fichier doit être sous media/{$rec['record_id']}/");
            }
            $path = $dir.'/'.$md['file'];
            if (! self::inside($dir, $path) || ! is_file($path)) {
                $err("{$where} : fichier introuvable ({$md['file']})");

                continue;
            }
            if (hash_file('sha256', $path) !== $md['sha256']) {
                $err("{$where} : SHA-256 incorrect");
            }
            if (isset($md['bytes']) && filesize($path) !== $md['bytes']) {
                $err("{$where} : taille en octets incorrecte");
            }
            $real = self::sniffMime($path);
            if ($real !== $md['mime']) {
                $err("{$where} : type réel ".($real ?? 'inconnu')." ≠ type déclaré {$md['mime']}");
            }
            if ($real === 'image/heic') {
                $err("{$where} : HEIC pas encore pris en charge par l'application (lot 2) : convertir en JPEG ou WebP");
            }
            if (isset($mediaHashes[$md['sha256']]) && $mediaHashes[$md['sha256']] !== $rec['record_id']) {
                $warn("{$where} : image identique à une image de {$mediaHashes[$md['sha256']]} (doublon possible)");
            }
            $mediaHashes[$md['sha256']] = $rec['record_id'];
            $method = $md['processing']['method'] ?? null;
            if ($md['kind'] === 'harmonized' && ($rec['prepared_by']['tool'] ?? null) === 'chatgpt' && $method !== 'generative_edit') {
                $warn("{$where} : visuel harmonisé par ChatGPT : à déclarer generative_edit (image régénérée)");
            }
            if ($method === 'generative_edit') {
                $warn("{$where} : retouche générative : contrôle visuel renforcé requis (étiquette, forme, couleurs)");
            }
            if (in_array(false, $md['processing']['checks'] ?? [], true)) {
                $warn("{$where} : au moins un contrôle visuel a échoué");
            }
        }
        foreach ($rec['media'] as $md) {
            if (! isset($md['derived_from'])) {
                continue;
            }
            $src = $ids[$md['derived_from']] ?? null;
            if ($src === null) {
                $err("{$md['id']} : derived_from inconnu ({$md['derived_from']})");
            } elseif ($src['kind'] === 'harmonized') {
                $err("{$md['id']} : derived_from doit désigner un original, pas un visuel harmonisé");
            }
        }
        $primaries = array_filter($rec['media'], fn ($md) => $md['kind'] === 'harmonized' && ($md['primary'] ?? false));
        if (count($primaries) > 1) {
            $err('plusieurs visuels harmonisés marqués primary');
        }
        foreach ($rec['media'] as $md) {
            if (($md['primary'] ?? false) && $md['kind'] !== 'harmonized') {
                $err('seul un visuel harmonisé peut être primary');
            }
        }
        if ($rec['preparation_status'] === 'ready') {
            if (! array_filter($rec['media'], fn ($md) => $md['kind'] === 'original')) {
                $warn('fiche prête sans photo originale');
            }
            if (! $primaries) {
                $warn('fiche prête sans visuel harmonisé principal');
            }
        }
    }

    private function ratingChecks(array $ratings, callable $err, callable $warn, int $minor = 1): void
    {
        $seen = [];
        foreach ($ratings as $n => $r) {
            if ($minor < 1 && isset($r['value_for_money_10'])) {
                $err("private.ratings[{$n}].value_for_money_10 réservé à ETIF 1.1");
            }
            if (isset($r['value_for_money'], $r['value_for_money_10'])) {
                $err("private.ratings[{$n}] : ne donner qu'une seule des deux notes qualité-prix");
            } elseif (isset($r['value_for_money'])) {
                $warn("private.ratings[{$n}].value_for_money (1 à 5) est obsolète : préférer value_for_money_10");
            }
            $d = $r['detail_20'] ?? null;
            if ($d && isset($r['score_100']) && count(array_intersect_key($d, array_flip(['nez', 'bouche', 'finale', 'equilibre', 'plaisir']))) === 5) {
                $sum = array_sum($d);
                if (abs($sum - $r['score_100']) > 1) {
                    $warn("private.ratings[{$n}] : détail ({$sum}) ≠ note sur 100 ({$r['score_100']})");
                }
            }
            $k = json_encode([$r['rated_on'], $r['score_100'] ?? null, $r['comment'] ?? '']);
            if (isset($seen[$k])) {
                $warn("private.ratings[{$n}] : évaluation en double dans la fiche (sera ignorée)");
            }
            $seen[$k] = true;
        }
    }

    private function schema(mixed $data, string $name, callable $report): bool
    {
        $result = $this->schemas->validate($data, self::SCHEMA_BASE."{$name}.schema.json");
        if ($result->isValid()) {
            return true;
        }
        foreach ((new ErrorFormatter)->format($result->error(), true) as $path => $messages) {
            foreach ((array) $messages as $message) {
                $report(($path === '' ? '/' : $path).' '.$message);
            }
        }

        return false;
    }

    private function readJson(string $path): mixed
    {
        if (! is_file($path) || filesize($path) > 2_000_000) {
            return null;
        }
        $data = json_decode((string) file_get_contents($path));

        return json_last_error() === JSON_ERROR_NONE && is_object($data) ? $data : null;
    }

    private function result(?array $manifest, string $kind): array
    {
        return ['manifest' => $manifest, 'kind' => $kind, 'errors' => $this->errors, 'warnings' => $this->warnings, 'records' => $this->records];
    }

    public static function minor(string $version): int
    {
        return (int) (explode('.', $version)[1] ?? 0);
    }

    public static function normalize(mixed $v): string
    {
        $s = is_float($v) || is_int($v) ? rtrim(rtrim(number_format((float) $v, 2, '.', ''), '0'), '.') : (string) ($v ?? '');
        $s = \Normalizer::normalize($s, \Normalizer::FORM_D) ?: $s;
        $s = (string) preg_replace('/\p{Mn}+/u', '', $s);

        return trim((string) preg_replace('/[^a-z0-9]+/', ' ', mb_strtolower($s)));
    }

    public static function sniffMime(string $path): ?string
    {
        $b = (string) file_get_contents($path, false, null, 0, 16);

        return match (true) {
            str_starts_with($b, "\xFF\xD8\xFF") => 'image/jpeg',
            str_starts_with($b, "\x89PNG\r\n\x1a\n") => 'image/png',
            substr($b, 0, 4) === 'RIFF' && substr($b, 8, 4) === 'WEBP' => 'image/webp',
            substr($b, 4, 4) === 'ftyp' && in_array(substr($b, 8, 4), ['heic', 'heix', 'mif1', 'msf1', 'hevc'], true) => 'image/heic',
            default => null,
        };
    }

    /** Le chemin résolu reste dans le dossier (aucune sortie par « .. » ni lien). */
    public static function inside(string $dir, string $path): bool
    {
        $real = realpath($path);
        $root = realpath($dir);

        return $real !== false && $root !== false && str_starts_with($real, $root.DIRECTORY_SEPARATOR);
    }
}
