<?php

namespace App\Ai\Label;

use App\Ai\AiUsage;
use App\Ai\Live\LiveEngine;
use App\Ai\Live\LiveText;
use App\Merchant\OfferUnreadable;
use App\Merchant\PageText;
use App\Models\Category;
use App\Reference\ReferenceMatcher;
use App\Support\DuplicateFinder;
use Illuminate\Database\Eloquent\Collection;

/**
 * Ajout d'une bouteille par photo (décision 0078) : UN appel lit la face et, si elle est là, la contre-étiquette et la page
 * publique collée par l'hôte. La réponse préremplit le formulaire et n'écrit rien. Aucune recherche sur le web n'est faite ni
 * prétendue ; chaque valeur garde son origine, revérifiée ici quand elle vient de la page.
 */
final class BottleReading
{
    public const LABEL = 'etiquette';

    public const PAGE = 'page';

    public const DEDUCED = 'deduit';

    public const ORIGINS = [self::LABEL, self::PAGE, self::DEDUCED];

    /** Textes repris mot pour mot de la page, retrouvés par le serveur : jamais un résumé, dont rien ne prouverait la fidélité. */
    public const TEXTS = ['character', 'description', 'nose', 'palate', 'finish'];

    /** Seuls champs communs à deux éditions voisines : gardés quand l'identité reste à choisir. */
    private const COMMON = ['brand', 'producer', 'distillery', 'country', 'region'];

    /** @var list<string> */
    public const FIELDS = [...LabelRequest::FIELDS, ...self::TEXTS];

    public function __construct(private LiveEngine $engine, private PageText $pages) {}

    /**
     * @param  string  $face  JPEG réduit et sans métadonnées
     * @return array<string, mixed>
     */
    public function read(string $face, ?string $back, ?string $url): array
    {
        $empty = ['fields' => [], 'category' => null, 'subcategory' => null, 'candidates' => [], 'unsure' => false, 'proposal' => null, 'story' => null, 'page' => null, 'page_message' => null, 'message' => null];
        // Sans moteur, inutile d'aller lire une page.
        $state = $this->engine->state(AiUsage::ENRICHMENT);
        if (! $state->available()) {
            return ['message' => $state->message] + $empty;
        }
        $page = null;
        $why = null;
        if ($url !== null) {
            try {
                $page = $this->pages->read($url);
            } catch (OfferUnreadable $e) {
                $why = 'Lien non lu : '.$e->getMessage().' L’analyse s’appuie sur les photos.';
            }
        }
        $types = Category::query()->orderBy('id')->get(['id', 'parent_id', 'slug', 'name']);
        $reply = $this->engine->ask(AiUsage::LABELS_READ, self::SYSTEM."\n".LiveText::RULES, array_filter([
            'images' => $back === null ? ['étiquette de face'] : ['étiquette de face', 'contre-étiquette de la même bouteille'],
            'page' => $page === null ? null : ['site' => $page['site'], 'texte' => $page['text']],
            'types' => $types->whereNull('parent_id')->mapWithKeys(fn ($c) => [$c->slug => $types->where('parent_id', $c->id)->pluck('name', 'slug')->all()])->all(),
        ]), self::schema(), repeatable: true, jpeg: array_values(array_filter([$face, $back])), maxOutput: 4000);
        $d = $reply->data;
        $empty = ['page' => $page === null ? null : ['url' => $page['url'], 'site' => $page['site']], 'page_message' => $why] + $empty;
        if ($d === null || ($d['readable'] ?? false) !== true) {
            return ['message' => $reply->why ?? 'Étiquette illisible : reprenez la photo de plus près, ou saisissez la fiche.'] + $empty;
        }

        $this->engine->remember($reply);
        $fields = self::fields(is_array($d['fields'] ?? null) ? $d['fields'] : [], $page['text'] ?? '');
        $candidates = LiveText::lines($d['candidats'] ?? null, 4, 200);
        $sure = count($candidates) <= 1 && ($d['identite_certaine'] ?? false) === true;
        if (count($candidates) > 1 || ($d['identite_certaine'] ?? false) !== true) {
            // Identité ambiguë : le nom est choisi par l'hôte, jamais deviné.
            $candidates = $candidates ?: array_values(array_filter([collect($fields)->firstWhere('field', 'name')['value'] ?? null]));
            // Degré, fût, âge… peuvent être ceux de l'autre édition : écartés avec lui.
            $fields = array_values(array_filter($fields, fn ($f) => in_array($f['field'], self::COMMON, true)));
        } else {
            $candidates = [];
        }
        $type = $types->whereNull('parent_id')->firstWhere('slug', $d['type'] ?? null);
        $sub = $type && $sure ? $types->where('parent_id', $type->id)->firstWhere('slug', $d['sous_type'] ?? null) : null;
        $proposal = null;
        if ($sure && $sub === null) {
            [$type, $sub, $proposal] = self::newNotion($d, $type, $types);
        }
        $quote = $sure ? self::excerpt($d['histoire']['passage'] ?? null, $page['text'] ?? '', 15) : null;
        $story = $quote === null ? null : ['title' => null, 'text' => $quote, 'origin' => self::PAGE];
        // La contre-étiquette raconte souvent la bouteille : son récit, rédigé sans rien ajouter de chiffré.
        $told = $sure && $story === null ? LiveText::clean($d['histoire']['texte'] ?? null, 600) : null;
        $said = LiveText::clean($d['histoire']['passage'] ?? null, 600);
        if ($told !== null && ($d['histoire']['origine'] ?? null) === self::LABEL && mb_strlen($told) >= 15 && LabelFact::faithful($told, $said)) {
            $story = ['title' => null, 'text' => $told, 'origin' => self::LABEL, 'passage' => $said];
        }

        return ['proposal' => $proposal, 'fields' => $fields, 'category' => $type?->slug, 'subcategory' => $sub?->slug, 'candidates' => $candidates, 'story' => $story,
            // Identité incertaine et aucun nom à choisir : l'hôte le saisit avant toute recherche.
            'unsure' => ! $sure && $candidates === [],
            'message' => $fields === [] && $candidates === [] ? 'Rien d’assez lisible à proposer : saisissez la fiche.' : null] + $empty;
    }

    /**
     * Type ou sous-catégorie absents du référentiel (décision 0102) : une proposition, jamais une création. Une notion qui
     * existe déjà est réutilisée ; un nom ambigu, ou déjà pris dans un autre type, n'est pas proposé.
     *
     * @param  array<string, mixed>  $d
     * @param  Collection<int, Category>  $types
     * @return array{0: ?Category, 1: ?Category, 2: ?array{kind: string, label: string, parent: ?string, why: string}}
     */
    private static function newNotion(array $d, ?Category $type, Collection $types): array
    {
        $label = LiveText::clean($d['notion_nouvelle'] ?? null, 60);
        $why = LiveText::clean($d['notion_pourquoi'] ?? null, 280);
        if ($label === null) {
            return [$type, null, null];
        }
        $m = $type === null ? ReferenceMatcher::type($label) : ReferenceMatcher::subcategory($label, $type);
        if ($m['status'] === 'exact') {
            $known = $types->firstWhere('slug', $m['match']['slug'] ?? null);

            return $type === null ? [$known, null, null] : [$type, $known, null];
        }
        // Sans raison donnée, ou au moindre doute : rien n'est proposé.
        if ($m['status'] !== 'new' || mb_strlen((string) $why) < 10) {
            return [$type, null, null];
        }

        return [$type, null, ['kind' => $type === null ? 'category' : 'subcategory', 'label' => $label, 'parent' => $type?->slug, 'why' => (string) $why]];
    }

    /**
     * @param  list<mixed>  $list
     * @return list<array{field: string, value: mixed, origin: string, confidence: float, passage: ?string, certain: bool}>
     */
    private static function fields(array $list, string $page): array
    {
        $origin = $seen = $said = $disputed = [];
        $kept = [];
        foreach ($list as $f) {
            $o = is_array($f) && in_array($f['origine'] ?? null, self::ORIGINS, true) ? $f['origine'] : null;
            if ($o === null || ! is_string($f['field'] ?? null) || ! is_string($f['value'] ?? null)) {
                continue;
            }
            $passage = $o === self::LABEL ? LiveText::clean($f['passage'] ?? null, 400) : null;
            if (isset($origin[$f['field']])) {
                // Face et dos qui ne disent pas la même chose : la première valeur reste, à vérifier.
                $disputed[$f['field']] = ($disputed[$f['field']] ?? false) || mb_strtolower(trim($f['value'])) !== $said[$f['field']];

                continue;
            }
            if (in_array($f['field'], self::TEXTS, true)) {
                $f['value'] = match ($o) {
                    self::PAGE => self::excerpt($f['value'], $page),
                    self::LABEL => LabelFact::faithful($f['value'], $passage) ? $f['value'] : null,
                    default => null,
                };
                if ($f['value'] === null) {
                    continue;
                }
            }
            $origin[$f['field']] = $o;
            $seen[$f['field']] = $passage;
            $said[$f['field']] = mb_strtolower(trim($f['value']));
            $kept[] = ['field' => $f['field'], 'value' => LiveText::clean($f['value'], 1000) ?? '', 'confidence' => $f['confidence'] ?? null, 'seen_on_label' => $o !== self::DEDUCED];
        }
        $items = LabelResponse::parse((string) json_encode(['readable' => true, 'fields' => $kept]), null, self::FIELDS)['items'];

        return array_map(function (array $i) use ($origin, $page, $seen, $disputed) {
            // Une valeur dite « lue sur la page » doit s'y trouver ; sinon elle n'est plus qu'une déduction.
            $o = $origin[$i['field']] === self::PAGE && ! in_array($i['field'], self::TEXTS, true) && ! self::written($i['field'], (string) $i['value'], $page) ? self::DEDUCED : $origin[$i['field']];
            $value = self::fit($i['field'], $i['value']);
            $passage = $o === self::LABEL ? ($seen[$i['field']] ?? null) : null;

            return ['field' => $i['field'], 'value' => $value,
                'origin' => $o, 'confidence' => $o === self::DEDUCED ? min($i['confidence'], LabelResponse::INFERRED_MAX_CONFIDENCE) : $i['confidence'], 'passage' => $passage,
                // Écrit en toutes lettres, lu sans hésitation ni contradiction : sourcé par l'étiquette (décision 0104).
                'certain' => $o === self::LABEL && ! ($disputed[$i['field']] ?? false) && $i['confidence'] >= LabelFact::MIN_CONFIDENCE && LabelFact::legible($i['field'], $value, $passage)];
        }, $items);
    }

    /** Limites de la fiche (BottleRequest), plus strictes que celles des propositions. */
    private const LIMITS = ['name' => 200, 'brand' => 120, 'country' => 80, 'region' => 120, 'age_statement' => 60, 'batch' => 80, 'cask' => 200, 'character' => 200,
        'description' => 1000, 'nose' => 1000, 'palate' => 1000, 'finish' => 1000];

    /**
     * Passage cité, tel que la page l'écrit : mêmes mots dans le même ordre, ponctuation et casse de la page. Le texte proposé
     * est ainsi sa propre preuve ; aucun récit rédigé par le modèle n'est repris.
     */
    public static function excerpt(mixed $quote, string $page, int $min = 8): ?string
    {
        $quote = LiveText::clean($quote, 600);
        $words = $quote === null ? [] : preg_split('/[^\p{L}\p{N}]+/u', $quote, -1, PREG_SPLIT_NO_EMPTY);
        if (! $words || mb_strlen((string) $quote) < $min) {
            return null;
        }
        $pattern = '/(?<![\p{L}\p{N}])'.implode('[^\p{L}\p{N}]+', array_map(fn (string $w) => preg_quote($w, '/'), $words)).'(?![\p{L}\p{N}])[.!?…»]*/iu';

        return preg_match($pattern, $page, $m) ? $m[0] : null;
    }

    /** Valeur ramenée à la longueur admise par la fiche. */
    public static function fit(string $field, mixed $value): mixed
    {
        return is_string($value) ? mb_substr($value, 0, self::LIMITS[$field] ?? 160) : $value;
    }

    public static function written(string $field, string $value, string $page): bool
    {
        $hay = ' '.DuplicateFinder::normalize($page).' ';
        if (in_array($field, ['abv', 'volume_ml', 'age_years', 'vintage', 'bottled_year'], true)) {
            $forms = $field === 'volume_ml' ? [[(float) $value, 'ml'], [(float) $value / 10, 'cl'], [(float) $value / 1000, 'l']] : [[(float) $value, $field === 'abv' ? '%' : '']];
            foreach ($forms as [$v, $unit]) {
                if (preg_match('/(?<![\d.,])'.str_replace('\.', '[.,]', preg_quote((string) $v, '/')).'(?:[.,]0+)?(?![\d]|[.,]\d)\s*'.preg_quote($unit, '/').($unit === 'l' ? '(?![a-z])' : '').'/iu', $page)) {
                    return true;
                }
            }

            return false;
        }
        $needle = DuplicateFinder::normalize($value);

        return $needle !== '' && str_contains($hay, ' '.$needle.' ');
    }

    private const SYSTEM = <<<'TXT'
Tu prépares la fiche d'UNE bouteille de spiritueux photographiée par son propriétaire, qui relira tout. La première image est
l'étiquette de face ; la seconde, si elle existe, est la contre-étiquette. « page » est le texte d'une page publique qu'il a
choisie : utilise-la seulement si elle parle exactement de cette bouteille et de cette édition.
- origine = « etiquette » si la valeur est écrite sur une photo, « page » si elle est écrite sur la page, « deduit » si elle en
  découle sans doute raisonnable. N'ajoute rien de mémoire : ce qui n'est pas écrit et ne se déduit pas est omis.
- Lis entièrement les deux étiquettes, petits caractères compris : tout ce qu'elles écrivent et qui correspond à un champ est donné.
- passage : pour « etiquette », les mots exacts lus sur la photo, dans leur langue, qui contiennent la valeur ; sinon chaîne vide.
  Une valeur mal lisible ou contredite par l'autre étiquette a une confidence inférieure à 0.8.
- description, character, nose, palate, finish : d'après la page, un extrait exact et court, recopié mot pour mot, origine « page » ;
  d'après l'étiquette, une ou deux phrases courtes en français, fidèles au passage cité, origine « etiquette ». Jamais « deduit ».
- identite_certaine = false si plusieurs références, éditions ou degrés correspondent ; donne alors leurs noms complets dans
  candidats, et omets les champs qui dépendent du choix. Ne remplace jamais une édition par une autre.
- histoire.origine : « page » ou « etiquette ». Pour « etiquette », passage recopie les mots de l'étiquette et texte les rend en deux
  à quatre phrases françaises, sans rien ajouter ; pour « page », texte reste vide.
- histoire.passage : une à trois phrases entières de la page ou de l'étiquette, recopiées mot pour mot, qui disent un fait intéressant et propre à
  cette bouteille, son édition, sa distillerie ou son vieillissement. Sans fait écrit : chaîne vide.
- Valeurs en français quand elles se traduisent (pays, région). abv en % vol., volume_ml en ml ; âges et années en nombres entiers.
- type et sous_type : une clé de « types », ou une chaîne vide.
- notion_nouvelle : vide presque toujours. Seulement si aucun type de « types » ne convient (type vide), le nom courant du
  spiritueux ; ou, type choisi, une sous-catégorie reconnue qui manque vraiment. Jamais une marque, une cuvée, un fût, un argument
  commercial, ni une notion voisine d'une clé existante. Au moindre doute : vide.
- notion_pourquoi : une phrase, le fait lu sur la photo ou la page qui la justifie ; vide si notion_nouvelle est vide.
- Étiquette illisible : readable = false.
TXT;

    /** @return array<string, mixed> */
    public static function schema(): array
    {
        $text = ['type' => 'string'];

        return LiveText::object([
            'readable' => ['type' => 'boolean'], 'identite_certaine' => ['type' => 'boolean'], 'candidats' => LiveText::list(4),
            'type' => $text, 'sous_type' => $text, 'notion_nouvelle' => $text, 'notion_pourquoi' => $text,
            'fields' => ['type' => 'array', 'maxItems' => count(self::FIELDS), 'items' => LiveText::object([
                'field' => ['type' => 'string', 'enum' => self::FIELDS], 'value' => $text, 'confidence' => ['type' => 'number'],
                'origine' => ['type' => 'string', 'enum' => self::ORIGINS], 'passage' => $text,
            ])],
            'histoire' => LiveText::object(['passage' => $text, 'texte' => $text, 'origine' => $text]),
        ]);
    }
}
