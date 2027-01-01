<?php

namespace App\Advice;

use App\Ai\Label\BottleReading;
use App\Ai\Label\BottleResearch;
use App\Models\AromaFamily;
use App\Models\Axis;
use App\Models\PurchaseIdea;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Validation\Rule;

/**
 * Ce qu'une recherche déjà faite a appris d'une bouteille envisagée (décision 0098) : gardé avec l'envie, privé, puis repris dans
 * la fiche après achat avec sa provenance, sans nouvel appel. Liste fermée de champs bornés : rien d'autre n'est conservé, ni
 * photo de marchand, ni jeton.
 */
final class WishEnrichment
{
    /** Champs repris dans la fiche, avec leurs règles (celles du formulaire de la collection). */
    private const FIELDS = [
        'country' => ['string', 'max:80'], 'region' => ['string', 'max:120'], 'distillery' => ['string', 'max:160'], 'cask' => ['string', 'max:200'],
        'age_statement' => ['string', 'max:60'], 'age_years' => ['integer', 'between:0,100'], 'abv' => ['numeric', 'between:0,99.9'], 'volume_ml' => ['integer', 'between:20,6000'],
        'description' => ['string', 'max:2000'], 'nose' => ['string', 'max:1000'], 'palate' => ['string', 'max:1000'], 'finish' => ['string', 'max:1000'],
    ];

    /** @return array<string, mixed>|null  null : rien à garder */
    public static function from(Request $request): ?array
    {
        $url = ['nullable', 'url:https', 'max:500'];
        $points = fn (string $k) => ["enrichment.$k" => ['sometimes', 'array', 'list', 'max:12'], "enrichment.$k.*" => ['array:text,url,site'],
            "enrichment.$k.*.text" => ['required', 'string', 'max:600'], "enrichment.$k.*.url" => $url, "enrichment.$k.*.site" => ['nullable', 'string', 'max:160']];
        $lines = fn (string $k) => ["enrichment.$k" => ['sometimes', 'array', 'list', 'max:20'], "enrichment.$k.*" => ['string', 'max:300']];
        $fields = [];
        foreach (self::FIELDS as $f => $rules) {
            $fields += ["enrichment.fields.$f.value" => ["required_with:enrichment.fields.$f", ...$rules]];
        }
        $data = $request->validate([
            'enrichment' => ['sometimes', 'nullable', 'array:source,read,about,qualities,cautions,facts,sources,passages,absent,aside,fields,profile'],
            'enrichment.source' => ['required_with:enrichment', 'string', 'max:300'],
            'enrichment.read' => ['required_with:enrichment', 'boolean'],
            'enrichment.about' => ['nullable', 'string', 'max:2000'],
            ...$points('qualities'), ...$points('cautions'), ...$lines('absent'), ...$lines('aside'),
            'enrichment.facts' => ['sometimes', 'array', 'list', 'max:12'], 'enrichment.facts.*' => ['array:label,value'],
            'enrichment.facts.*.label' => ['required', 'string', 'max:40'], 'enrichment.facts.*.value' => ['required', 'string', 'max:1000'],
            'enrichment.sources' => ['sometimes', 'array', 'list', 'max:12'], 'enrichment.sources.*' => ['array:url,site'],
            'enrichment.sources.*.url' => ['required', 'url:https', 'max:500'], 'enrichment.sources.*.site' => ['required', 'string', 'max:160'],
            'enrichment.passages' => ['sometimes', 'array', 'list', 'max:30'], 'enrichment.passages.*' => ['array:label,passage,url'],
            'enrichment.passages.*.label' => ['required', 'string', 'max:60'], 'enrichment.passages.*.passage' => ['required', 'string', 'max:1000'], 'enrichment.passages.*.url' => ['required', 'url:https', 'max:500'],
            'enrichment.fields' => ['sometimes', 'array:'.implode(',', array_keys(self::FIELDS))],
            'enrichment.fields.*' => ['array:value,origin,url,passage'],
            'enrichment.fields.*.origin' => ['required', Rule::in(BottleReading::ORIGINS)],
            'enrichment.fields.*.url' => $url, 'enrichment.fields.*.passage' => ['nullable', 'string', 'max:1000'],
            ...$fields,
            // D'où vient chaque intensité ou famille estimée.
            'enrichment.profile' => ['sometimes', 'array', 'list', 'max:30'], 'enrichment.profile.*' => ['array:kind,key,url,passage'],
            'enrichment.profile.*.kind' => ['required', Rule::in(['axes', 'families'])],
            'enrichment.profile.*.key' => ['required', 'string', Rule::in([...Axis::query()->pluck('key'), ...AromaFamily::query()->pluck('key')])],
            'enrichment.profile.*.url' => ['required', 'url:https', 'max:500'], 'enrichment.profile.*.passage' => ['required', 'string', 'max:1000'],
        ]);
        $e = $data['enrichment'] ?? null;
        if ($e === null) {
            return null;
        }
        array_walk_recursive($e, function (mixed &$v) {
            $v = is_string($v) ? trim(strip_tags($v)) : $v;
        });

        return $e;
    }

    /** Champs à remettre à BottleWriter : ce qui a été lu, avec sa page et son passage. @return array<string, mixed> */
    public static function forBottle(PurchaseIdea $idea): array
    {
        $e = $idea->enrichment ?? [];
        $fields = $e['fields'] ?? [];
        $axes = array_keys($idea->criteria['axes'] ?? []);
        $families = $idea->criteria['families'] ?? [];
        $proofs = collect($e['profile'] ?? [])->filter(fn (array $p) => in_array($p['key'], $p['kind'] === 'axes' ? $axes : $families, true))
            ->groupBy('kind')->map(fn ($list) => $list->map(fn (array $p) => Arr::only($p, ['key', 'url', 'passage']))->values()->all())->all();
        $origins = array_map(fn (array $f) => $f['origin'], $fields);
        $urls = array_filter(array_map(fn (array $f) => $f['url'] ?? null, $fields));
        if (isset($proofs['families'])) {
            $origins['families'] = BottleReading::DEDUCED;
            $urls['families'] = $proofs['families'][0]['url'];
        }

        return array_map(fn (array $f) => $f['value'], $fields) + [
            'ai_origins' => $origins,
            'ai_sources' => $urls,
            'ai_proofs' => array_filter(array_map(fn (array $f) => $f['passage'] ?? null, $fields)),
            'ai_choices' => array_filter(['families' => $proofs['families'] ?? [], BottleResearch::AXES => $proofs['axes'] ?? []]),
        ];
    }
}
