<?php

namespace App\Ai\Label;

use App\Ai\AiUsage;
use App\Ai\Live\LiveEngine;
use App\Ai\Live\LiveText;
use App\Merchant\OfferUnreadable;
use App\Merchant\PageText;
use App\Models\Category;
use App\Support\DuplicateFinder;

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

    /** Textes repris seulement s'ils sont écrits sur l'étiquette ou la page : jamais de dégustation imaginée. */
    public const TEXTS = ['character', 'description', 'nose', 'palate', 'finish'];

    /** @var list<string> */
    public const FIELDS = [...LabelRequest::FIELDS, ...self::TEXTS];

    public function __construct(private LiveEngine $engine, private PageText $pages) {}

    /**
     * @param  string  $face  JPEG réduit et sans métadonnées
     * @return array<string, mixed>
     */
    public function read(string $face, ?string $back, ?string $url): array
    {
        $empty = ['fields' => [], 'category' => null, 'subcategory' => null, 'candidates' => [], 'story' => null, 'page' => null, 'page_message' => null, 'message' => null];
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
        ]), self::schema(), jpeg: array_values(array_filter([$face, $back])), maxOutput: 3000);
        $d = $reply->data;
        $empty = ['page' => $page === null ? null : ['url' => $page['url'], 'site' => $page['site']], 'page_message' => $why] + $empty;
        if ($d === null || ($d['readable'] ?? false) !== true) {
            return ['message' => $reply->why ?? 'Étiquette illisible : reprenez la photo de plus près, ou saisissez la fiche.'] + $empty;
        }

        $fields = self::fields(is_array($d['fields'] ?? null) ? $d['fields'] : [], $page['text'] ?? '');
        $candidates = LiveText::lines($d['candidats'] ?? null, 4, 200);
        if (count($candidates) > 1 || ($d['identite_certaine'] ?? false) !== true) {
            // Identité ambiguë : le nom est choisi par l'hôte, jamais deviné.
            $candidates = $candidates ?: array_values(array_filter([collect($fields)->firstWhere('field', 'name')['value'] ?? null]));
            $fields = array_values(array_filter($fields, fn ($f) => $f['field'] !== 'name'));
        } else {
            $candidates = [];
        }
        $type = $types->whereNull('parent_id')->firstWhere('slug', $d['type'] ?? null);
        $sub = $type ? $types->where('parent_id', $type->id)->firstWhere('slug', $d['sous_type'] ?? null) : null;
        $story = self::story(is_array($d['histoire'] ?? null) ? $d['histoire'] : [], $page['text'] ?? '');

        return ['fields' => $fields, 'category' => $type?->slug, 'subcategory' => $sub?->slug, 'candidates' => $candidates, 'story' => $story,
            'message' => $fields === [] && $candidates === [] ? 'Rien d’assez lisible à proposer : saisissez la fiche.' : null] + $empty;
    }

    /**
     * @param  list<mixed>  $list
     * @return list<array{field: string, value: mixed, origin: string, confidence: float}>
     */
    private static function fields(array $list, string $page): array
    {
        $origin = [];
        $kept = [];
        foreach ($list as $f) {
            $o = is_array($f) && in_array($f['origine'] ?? null, self::ORIGINS, true) ? $f['origine'] : null;
            if ($o === null || ! is_string($f['field'] ?? null) || ! is_string($f['value'] ?? null) || isset($origin[$f['field']])) {
                continue;
            }
            // Un texte de dégustation ou de présentation sans origine écrite serait imaginé.
            if (($o === self::DEDUCED || ($o === self::PAGE && $page === '')) && in_array($f['field'], self::TEXTS, true)) {
                continue;
            }
            $origin[$f['field']] = $o;
            $kept[] = ['field' => $f['field'], 'value' => LiveText::clean($f['value'], 1000) ?? '', 'confidence' => $f['confidence'] ?? null, 'seen_on_label' => $o !== self::DEDUCED];
        }
        $items = LabelResponse::parse((string) json_encode(['readable' => true, 'fields' => $kept]), null, self::FIELDS)['items'];

        return array_map(function (array $i) use ($origin, $page) {
            // Une valeur dite « lue sur la page » doit s'y trouver ; sinon (résumé compris) elle n'est plus qu'une déduction.
            $o = $origin[$i['field']] === self::PAGE && ! self::written($i['field'], (string) $i['value'], $page) ? self::DEDUCED : $origin[$i['field']];

            return ['field' => $i['field'], 'value' => is_string($i['value']) ? mb_substr($i['value'], 0, self::LIMITS[$i['field']] ?? 160) : $i['value'],
                'origin' => $o, 'confidence' => $o === self::DEDUCED ? min($i['confidence'], LabelResponse::INFERRED_MAX_CONFIDENCE) : $i['confidence']];
        }, $items);
    }

    /** Limites de la fiche (BottleRequest), plus strictes que celles des propositions. */
    private const LIMITS = ['name' => 200, 'brand' => 120, 'country' => 80, 'region' => 120, 'age_statement' => 60, 'batch' => 80, 'cask' => 200, 'character' => 200,
        'description' => 1000, 'nose' => 1000, 'palate' => 1000, 'finish' => 1000];

    /**
     * Anecdote courte, seulement si un passage écrit la porte. Pour la page, le passage cité doit s'y trouver mot pour mot.
     *
     * @param  array<mixed>  $s
     * @return ?array{title: ?string, text: string, origin: string}
     */
    private static function story(array $s, string $page): ?array
    {
        $text = LiveText::clean($s['texte'] ?? null, 600);
        $quote = LiveText::clean($s['passage'] ?? null, 400);
        $origin = $s['origine'] ?? null;
        if ($text === null || $quote === null || mb_strlen($quote) < 15 || ! in_array($origin, [self::LABEL, self::PAGE], true)
            || ($origin === self::PAGE && ! str_contains(DuplicateFinder::normalize($page), DuplicateFinder::normalize($quote)))) {
            return null;
        }

        return ['title' => LiveText::clean($s['titre'] ?? null, 160), 'text' => $text, 'origin' => $origin];
    }

    private static function written(string $field, string $value, string $page): bool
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
- description, character, nose, palate, finish : seulement d'après un texte écrit sur l'étiquette ou la page, résumé fidèlement.
- identite_certaine = false si plusieurs références, éditions ou degrés correspondent ; donne alors leurs noms complets dans
  candidats, et omets les champs qui dépendent du choix. Ne remplace jamais une édition par une autre.
- histoire : un fait intéressant et propre à cette bouteille, son édition, sa distillerie ou son vieillissement, en deux ou trois
  phrases, seulement s'il est écrit. passage = l'extrait exact qui le prouve. Ce que la source présente comme une légende ou un
  usage reste dit comme tel. Sans fait écrit, laisse texte et passage vides, et origine « aucune ».
- Valeurs en français quand elles se traduisent (pays, région). abv en % vol., volume_ml en ml ; âges et années en nombres entiers.
- type et sous_type : une clé de « types », ou une chaîne vide.
- Étiquette illisible : readable = false.
TXT;

    /** @return array<string, mixed> */
    public static function schema(): array
    {
        $text = ['type' => 'string'];

        return LiveText::object([
            'readable' => ['type' => 'boolean'], 'identite_certaine' => ['type' => 'boolean'], 'candidats' => LiveText::list(4),
            'type' => $text, 'sous_type' => $text,
            'fields' => ['type' => 'array', 'maxItems' => count(self::FIELDS), 'items' => LiveText::object([
                'field' => ['type' => 'string', 'enum' => self::FIELDS], 'value' => $text, 'confidence' => ['type' => 'number'],
                'origine' => ['type' => 'string', 'enum' => self::ORIGINS],
            ])],
            'histoire' => LiveText::object(['titre' => $text, 'texte' => $text, 'passage' => $text, 'origine' => ['type' => 'string', 'enum' => [self::LABEL, self::PAGE, 'aucune']]]),
        ]);
    }
}
