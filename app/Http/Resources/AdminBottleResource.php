<?php

namespace App\Http\Resources;

use App\Cutout\LocalCutout;
use App\Hosts\CardHosts;
use App\Hosts\CurrentHost;
use App\Models\Acquisition;
use App\Models\Bottle;
use App\Models\Host;
use App\Models\Media;
use App\Models\OwnerRating;
use App\Models\Source;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Projection ADMINISTRATEUR d'une référence (gestion de la collection).
 * Contient des données privées : ne doit jamais servir à la carte des invités.
 * Elle reprend la fiche invité (`card`, toujours avec notes et commentaires de
 * Lionel) et ajoute l'état, les valeurs du formulaire et les données privées.
 *
 * @mixin Bottle
 */
class AdminBottleResource extends JsonResource
{
    public const WITH = [
        'category', 'subcategory', 'tags', 'aromaFamilies', 'axisValues.axis', 'media', 'fieldProvenance',
        'sources', 'externalRatings.source', 'ownerRatings', 'acquisitions', 'ownerNote', 'hostNotes',
    ];

    /** Vignette de gestion, publiée ou non ; `media` chargé au préalable pour une liste. */
    public static function thumb(Bottle $b): ?string
    {
        $thumb = $b->media->where('kind', 'harmonized')->where('variant', 'thumb')->sortByDesc('is_primary')->first();

        return $thumb ? route('media.show', $thumb) : null;
    }

    /** Ligne de liste : léger, sans les textes longs. */
    public static function row(Bottle $b): array
    {
        // Lot 8b : note et favori de l'hôte connecté.
        $host = CurrentHost::get();
        $rating = $b->ownerRatings->filter(fn (OwnerRating $r) => $host->owns($r))->sortByDesc('rated_on')->first();

        return [
            'id' => $b->uuid,
            'name' => $b->name,
            'brand' => $b->brand,
            'expression' => $b->expression,
            'category' => $b->category?->name,
            'categoryKey' => $b->category?->slug,
            'country' => $b->country,
            'region' => $b->region,
            'age' => $b->age_statement,
            'vintage' => $b->vintage,
            'abv' => $b->abv !== null ? (float) $b->abv : null,
            'status' => $b->status,
            'published' => $b->published_at !== null,
            'archivedAt' => $b->archived_at?->toIso8601String(),
            'updatedAt' => $b->updated_at?->toIso8601String(),
            'thumb' => self::thumb($b),
            'score' => $rating?->score_100,
            'favorite' => (bool) $host->noteFor($b)?->favorite,
        ];
    }

    public function toArray(Request $request): array
    {
        /** @var Bottle $b */
        $b = $this->resource;
        $host = CurrentHost::get();
        $note = $host->noteFor($b);
        $rating = fn (OwnerRating $r) => [
            'id' => $r->id,
            'ratedOn' => $r->rated_on?->toDateString(),
            'score100' => $r->score_100,
            'detail20' => $r->detail_20,
            'valueForMoney10' => $r->value_for_money,
            'likedSignals' => $r->liked_signals ?? [],
            'dislikedSignals' => $r->disliked_signals ?? [],
            'perceptions' => (object) ($r->perceptions ?? []),
            'comment' => $r->comment,
            'hiddenFromCard' => (bool) $r->hidden_from_card,
        ];

        return [
            'id' => $b->uuid,
            'status' => $b->status,
            'published' => $b->published_at !== null,
            'onCard' => $b->isOnCard(),
            'storyValidated' => $b->story_validated_at !== null,
            'archivedAt' => $b->archived_at?->toIso8601String(),
            'createdAt' => $b->created_at?->toIso8601String(),
            'updatedAt' => $b->updated_at?->toIso8601String(),
            'card' => (new PublicBottleResource($b, CardHosts::preview()))->toArray($request),
            'form' => $this->form($b),
            'photos' => $b->media->sortBy('id')->map(fn (Media $m) => [
                'id' => $m->uuid,
                'kind' => $m->is_reference ? 'reference' : $m->kind,
                'variant' => $m->variant,
                'guestVisible' => $m->guest_visible,
                'needsReview' => (bool) $m->needs_owner_review,
                'primary' => $m->is_primary,
                'origin' => $m->origin,
                'processing' => $m->processing_method,
                // Détourage local en attente : empreinte du groupe exigée pour le valider ou le refuser.
                'cutout' => ($m->processing['engine'] ?? null) === LocalCutout::ENGINE ? ['source' => $m->source_sha256, 'model' => $m->processing['model'] ?? null] : null,
                // Cadrage manuel appliqué à la photo publiable (rotation, zone retenue de l'original).
                'framing' => $m->processing['framing'] ?? null,
                // Photo d'une source citée (décision 0105), et visuel tiré d'une photo donnée : pour dire d'où vient l'image.
                'source' => $m->is_reference ? ['site' => $m->processing['site'] ?? null, 'page' => $m->processing['page'] ?? null, 'license' => $m->rights_license, 'retrievedAt' => $m->processing['retrieved_at'] ?? null] : null,
                'from' => $m->kind === 'harmonized' ? ($m->processing['original'] ?? null) : null,
                'width' => $m->width,
                'height' => $m->height,
                'url' => route('media.show', $m),
            ])->values(),
            'private' => [
                'acquisitions' => $b->acquisitions->sortByDesc('acquired_on')->map(fn (Acquisition $a) => [
                    'id' => $a->id,
                    'priceChf' => $a->price_chf !== null ? (float) $a->price_chf : null,
                    'acquiredOn' => $a->acquired_on?->toDateString(),
                    'precision' => $a->acquired_on_precision,
                    'supplier' => $a->supplier,
                    'comment' => $a->comment,
                ])->values(),
                // Lot 8b : mes évaluations (hôte connecté), modifiables par moi seul.
                'ratings' => $b->ownerRatings->filter(fn (OwnerRating $r) => $host->owns($r))->sortByDesc('rated_on')->map($rating)->values(),
                'favorite' => (bool) $note?->favorite,
                'repurchaseIntent' => $note?->repurchase_intent,
                'notes' => $note?->notes,
                // Avis de l'autre hôte, en lecture seule : évaluations, favori, intention. Ses notes libres restent à lui.
                'otherHosts' => Host::query()->whereKeyNot($host->id)->orderBy('id')->get()->map(fn (Host $h) => [
                    'name' => $h->label(),
                    // Prénom choisi par cet hôte, ou rien : la fiche affiche alors un titre neutre.
                    'displayName' => $h->display_name,
                    'ratings' => $b->ownerRatings->filter(fn (OwnerRating $r) => $h->owns($r))->sortByDesc('rated_on')->map($rating)->values(),
                    'favorite' => (bool) $h->noteFor($b)?->favorite,
                    'repurchaseIntent' => $h->noteFor($b)?->repurchase_intent,
                ])->filter(fn (array $o) => $o['ratings']->isNotEmpty() || $o['favorite'] || $o['repurchaseIntent'] !== null)->values(),
                // Estimation du marché suisse (import ETIF 1.1), distincte du prix payé. Administration seulement.
                'marketPriceChf' => $b->ownerNote?->market_price_chf !== null ? (float) $b->ownerNote->market_price_chf : null,
            ],
            'fromRevertedImport' => (bool) $b->from_reverted_import,
            'importQuality' => $b->import_quality,
        ];
    }

    /** Valeurs brutes pour le formulaire de modification (mêmes clés que BottleRequest). */
    private function form(Bottle $b): array
    {
        $fields = [
            'name', 'brand', 'expression', 'producer', 'distillery', 'bottler', 'bottler_type', 'country', 'country_code',
            'region', 'age_years', 'age_statement', 'vintage', 'bottled_year', 'edition', 'batch', 'cask', 'volume_ml',
            'character', 'description', 'nose', 'palate', 'finish', 'story_title', 'story_text',
        ];
        $form = ['category' => $b->category?->slug, 'subcategory' => $b->subcategory?->slug, 'abv' => $b->abv !== null ? (float) $b->abv : null];
        foreach ($fields as $f) {
            $form[$f] = $b->getAttribute($f);
        }

        return $form + [
            'story_validated' => $b->story_validated_at !== null,
            'published' => $b->published_at !== null,
            'type_details' => (object) ($b->type_details ?? []),
            'families' => $b->aromaFamilies->sortBy('sort_order')->pluck('key')->values(),
            'tags' => $b->tags->pluck('label')->values(),
            'axes' => (object) $b->axisValues->mapWithKeys(fn ($v) => [
                $v->axis->key => ['value' => $v->value, 'certainty' => $v->certainty],
            ])->all(),
            'sources' => $b->sources->map(fn (Source $s) => [
                'id' => $s->id,
                'type' => $s->type,
                'title' => $s->title,
                'url' => $s->url,
                'publisher' => $s->publisher,
                'retrieved_at' => $s->retrieved_at?->toDateString(),
                'notes' => $s->notes,
            ])->values(),
        ];
    }
}
