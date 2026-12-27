<?php

namespace App\Http\Resources;

use App\Models\Bottle;
use App\Models\ExternalRating;
use App\Models\Host;
use App\Models\Media;
use App\Models\OwnerRating;
use App\Models\Source;
use App\Support\CategoryFields;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Projection publique d'une référence pour la carte des invités.
 *
 * LISTE BLANCHE : seuls les champs ci-dessous quittent le serveur. Tout nouveau
 * champ est privé tant qu'il n'est pas ajouté ici explicitement, avec son test.
 * Prix, achats, fournisseurs et commentaires privés n'y figurent jamais.
 *
 * @mixin Bottle
 */
class PublicBottleResource extends JsonResource
{
    /**
     * @param  list<array{host: Host, scores: bool, comments: bool, favorites: bool}>  $cardHosts  hôtes qui
     *                                                                                             publient (CardHosts::visible())
     */
    public function __construct(Bottle $bottle, private readonly array $cardHosts = [])
    {
        parent::__construct($bottle);
    }

    public function toArray(Request $request): array
    {
        /** @var Bottle $b */
        $b = $this->resource;

        $categorySlug = $b->category?->slug;

        $data = [
            'id' => $b->uuid,
            'name' => $b->name,
            'brand' => $b->brand,
            'expression' => $b->expression,
            'producer' => $b->producer,
            'distillery' => $b->distillery,
            'bottler' => $b->bottler,
            'bottlerType' => $b->bottler_type,
            'category' => $b->category?->name,
            'categoryKey' => $categorySlug,
            'subcategory' => $b->subcategory?->name,
            'country' => $b->country,
            'region' => $b->region,
            'abv' => $b->abv !== null ? (float) $b->abv : null,
            'age' => $b->age_statement,
            'ageYears' => $b->age_years,
            'vintage' => $b->vintage,
            'bottledYear' => $b->bottled_year,
            'edition' => $b->edition,
            'batch' => $b->batch,
            'cask' => $b->cask,
            'volumeMl' => $b->volume_ml,
            'character' => $b->character,
            'description' => $b->description,
            'nose' => $b->nose,
            'palate' => $b->palate,
            'finish' => $b->finish,
            'story' => $b->story_validated_at ? $b->story_text : null,
            'storyTitle' => $b->story_validated_at ? $b->story_title : null,
            'typeDetails' => CategoryFields::present($categorySlug, $b->type_details),
            'tags' => $b->tags->pluck('label')->values(),
            'aromaFamilies' => $b->aromaFamilies->sortBy('sort_order')->pluck('key')->values(),
            'signature' => $this->signature($b),
            // Échelle 0 à 5 : 0 = absent ; un axe inconnu (null) n'est pas envoyé.
            'axes' => $b->axisValues
                ->filter(fn ($v) => $v->value !== null)
                ->mapWithKeys(fn ($v) => [$v->axis->key => ['value' => $v->value, 'certainty' => $v->certainty]]),
            'certainty' => $this->certainty($b),
            'sources' => $this->sources($b),
            'externalRatings' => $this->externalRatings($b),
            'addedAt' => $b->published_at?->toDateString(),
            'photo' => $this->photo($b),
        ];

        // Lot 8b-2 : « L'avis des hôtes ». Chaque hôte publie indépendamment ses notes, commentaires et
        // favoris (privé par défaut). Présentés séparément sous le nom affiché, sans moyenne ni adresse.
        $hosts = $this->hostOpinions($b);
        if ($hosts !== []) {
            $data['hosts'] = $hosts;
        }

        return $data;
    }

    /** @return list<array{key: string, name: string, score: ?int, comment: ?string, favorite: ?bool}> */
    private function hostOpinions(Bottle $b): array
    {
        $out = [];
        foreach ($this->cardHosts as $h) {
            /** @var Host $host */
            $host = $h['host'];
            $rating = null;
            if ($h['scores'] || $h['comments']) {
                /** @var OwnerRating|null $rating */
                $rating = $host->restrictCollection($b->ownerRatings)->where('hidden_from_card', false)
                    ->sortBy([['rated_on', 'desc'], ['id', 'desc']])->first();
            }
            $score = $h['scores'] ? $rating?->score_100 : null;
            $comment = $h['comments'] ? ($rating?->comment ?: null) : null;
            $favorite = $h['favorites'] && (bool) $host->noteFor($b)?->favorite ? true : null;
            if ($score === null && $comment === null && $favorite === null) {
                continue;
            }
            // Clé publique stable et neutre (ni identifiant de compte ni adresse) : sépare deux noms identiques.
            $out[] = ['key' => $host->is_owner ? 'h1' : 'h2', 'name' => $host->cardName(), 'score' => $score, 'comment' => $comment, 'favorite' => $favorite];
        }

        return $out;
    }

    /**
     * Champs de provenance (`field_provenance.field`) dont la certitude peut être
     * montrée, avec leur nom dans la projection. Les autres restent privés.
     */
    private const CERTAINTY_FIELDS = [
        'identity.abv' => 'abv', 'identity.age_statement' => 'age', 'identity.vintage' => 'vintage',
        'identity.country' => 'country', 'identity.region' => 'region', 'identity.distillery' => 'distillery',
        'identity.producer' => 'producer', 'identity.cask' => 'cask', 'identity.edition' => 'edition',
        'tasting.description' => 'description', 'tasting.nose' => 'nose', 'tasting.palate' => 'palate',
        'tasting.finish' => 'finish', 'aromas.families' => 'aromaFamilies', 'story.text' => 'story',
    ];

    /** @return array<string, string> champ public => certitude (`estimated`, `sourced`, `verified_by_owner`) */
    private function certainty(Bottle $b): array
    {
        $out = [];
        foreach ($b->fieldProvenance as $p) {
            $key = self::CERTAINTY_FIELDS[$p->field] ?? null;
            if ($key !== null && $p->certainty !== 'unknown') {
                $out[$key] = $p->certainty;
            }
        }

        return $out;
    }

    /** @return list<array{family: string, descriptors: list<string>}> */
    private function signature(Bottle $b): array
    {
        return $b->aromaFamilies->sortBy('sort_order')->map(fn ($family) => [
            'family' => $family->key,
            'descriptors' => $b->tags->where('aroma_family_id', $family->id)->pluck('label')->values()->all(),
        ])->values()->all();
    }

    /** Sources publiables : type, titre, éditeur, date et lien http(s). Notes et extraits restent privés. */
    private function sources(Bottle $b): array
    {
        return $b->sources->map(fn (Source $s) => [
            'type' => $s->type,
            'title' => $s->title,
            'publisher' => $s->publisher,
            'url' => $this->safeUrl($s->url),
            'retrievedAt' => $s->retrieved_at?->toDateString(),
        ])->values()->all();
    }

    private function externalRatings(Bottle $b): array
    {
        return $b->externalRatings->sortByDesc('rated_on')->map(fn (ExternalRating $r) => [
            'score' => (float) $r->score,
            'scaleMax' => (float) $r->scale_max,
            'reviewer' => $r->reviewer,
            'publication' => $r->publication,
            'ratedOn' => $r->rated_on?->toDateString(),
            'source' => $r->source ? ['title' => $r->source->title, 'url' => $this->safeUrl($r->source->url)] : null,
        ])->values()->all();
    }

    private function safeUrl(?string $url): ?string
    {
        return $url !== null && preg_match('#^https?://#i', $url) ? $url : null;
    }

    /** @return array{thumb: string|null, detail: string|null, transparent: bool} */
    private function photo(Bottle $b): array
    {
        $visible = $b->media->where('kind', 'harmonized')->where('guest_visible', true)
            ->sortByDesc(fn (Media $m) => $m->is_primary ? 1 : 0);
        $url = fn (?Media $m) => $m ? route('media.show', $m) : null;

        $thumb = $visible->firstWhere('variant', 'thumb');
        $detail = $visible->firstWhere('variant', 'detail');

        return [
            'thumb' => $url($thumb),
            'detail' => $url($detail),
            // Visuel détouré (décision 0015) : affiché sans fondu des bords, le halo reste en CSS.
            'transparent' => (bool) ($detail ?? $thumb)?->has_alpha,
        ];
    }
}
