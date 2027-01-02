<?php

namespace App\Quality;

use App\Http\Resources\AdminBottleResource;
use App\Models\Bottle;
use App\Models\FieldProvenance;
use App\Models\Media;
use App\Support\BottleWriter;
use App\Support\DuplicateFinder;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;

/**
 * Contrôle qualité des fiches (décision 0032) : déterministe, local, gratuit, sans IA ni réseau,
 * en lecture seule. Il signale ; il ne corrige rien. Pour chaque fiche, il distingue le contenu
 * vérifié, incertain et non renseigné. Une anecdote absente n'est pas un défaut.
 */
final class QualityReport
{
    /** Champs d'identité attendus sur toute fiche. */
    public const IDENTITY = ['name', 'country', 'abv', 'volume_ml'];

    /** Au moins un de ces champs nomme qui fait la bouteille. */
    public const MAKER = ['brand', 'producer', 'distillery'];

    public const LABELS = [
        'identity_missing' => 'Identité incomplète',
        'uncertain' => 'Identité non vérifiée ni sourcée',
        'no_source' => 'Aucune source',
        'duplicate' => 'Doublon probable',
        'photo_missing' => 'Aucun visuel publiable',
        'photo_incomplete' => 'Visuel de la carte incomplet',
        'photo_pending' => 'Visuel en attente de validation',
        'photo_opaque' => 'Visuel publiable non détouré',
        'description_missing' => 'Sans description',
        'profile_missing' => 'Sans profil gustatif',
        'story_unvalidated' => 'Anecdote non validée',
    ];

    /** « a_corriger » bloque une bonne fiche ; « a_verifier » demande un regard ; « info » est un confort. */
    public const SEVERITY = [
        'identity_missing' => 'a_corriger', 'duplicate' => 'a_corriger', 'photo_missing' => 'a_corriger', 'photo_incomplete' => 'a_corriger', 'description_missing' => 'a_corriger',
        'uncertain' => 'a_verifier', 'no_source' => 'a_verifier', 'photo_pending' => 'a_verifier', 'profile_missing' => 'a_verifier', 'story_unvalidated' => 'a_verifier',
        'photo_opaque' => 'a_verifier',
    ];

    private const FIELD_LABELS = [
        'name' => 'nom', 'country' => 'pays', 'abv' => 'degré', 'volume_ml' => 'contenance', 'maker' => 'marque ou producteur',
        'brand' => 'marque', 'producer' => 'producteur', 'distillery' => 'distillerie',
    ];

    /**
     * @return array{generated_at: string, bottles: int, with_issues: int, counts: array<string, int>, labels: array<string, string>, severity: array<string, string>, items: list<array<string, mixed>>}
     */
    public static function build(): array
    {
        $bottles = self::active()->orderBy('name')->get();
        $provenance = FieldProvenance::query()->whereIn('bottle_id', $bottles->pluck('id'))->get(['bottle_id', 'field', 'certainty', 'note'])->groupBy('bottle_id');
        $keys = $bottles->groupBy(fn (Bottle $b) => DuplicateFinder::key($b->getAttributes()));

        $counts = array_fill_keys(array_keys(self::LABELS), 0);
        $items = [];
        foreach ($bottles as $b) {
            $issues = self::issues($b, $provenance->get($b->id, collect()), $keys->get(DuplicateFinder::key($b->getAttributes()), collect()));
            foreach ($issues['issues'] as $i) {
                $counts[$i['code']]++;
            }
            if ($issues['issues']) {
                $items[] = $issues;
            }
        }
        $rank = ['a_corriger' => 0, 'a_verifier' => 1, 'info' => 2];
        usort($items, fn ($x, $y) => [$rank[$x['worst']], -count($x['issues']), $x['name']] <=> [$rank[$y['worst']], -count($y['issues']), $y['name']]);

        return [
            'generated_at' => now()->toIso8601String(),
            'bottles' => $bottles->count(),
            'with_issues' => count($items),
            'counts' => $counts,
            'labels' => self::LABELS,
            'severity' => self::SEVERITY,
            'items' => $items,
            'actions' => ['labels' => QualityActions::LABELS, 'hints' => QualityActions::HINTS],
        ];
    }

    /**
     * Contrôle d'une seule fiche (bandeau de la fiche privée, lot 5d) : mêmes règles que le rapport.
     * Les doublons sont cherchés parmi les fiches du rapport (en cours, hors simulations).
     *
     * @return array<string, mixed>
     */
    public static function forBottle(Bottle $bottle): array
    {
        $b = Bottle::query()->whereKey($bottle->getKey())
            ->with(self::WITH)->withCount(['sources', 'axisValues'])->firstOrFail();
        $provenance = FieldProvenance::query()->where('bottle_id', $b->id)->get(['bottle_id', 'field', 'certainty', 'note']);
        $key = DuplicateFinder::key($b->getAttributes());
        $sameKey = self::active()->get()->filter(fn (Bottle $o) => DuplicateFinder::key($o->getAttributes()) === $key)->values();

        return self::issues($b, $provenance, $sameKey) + ['labels' => self::LABELS];
    }

    private const WITH = ['category:id,slug,name', 'media:id,uuid,bottle_id,kind,variant,path,guest_visible,has_alpha,is_primary,needs_owner_review'];

    /** @return Builder<Bottle> */
    private static function active(): Builder
    {
        return Bottle::query()->whereNull('archived_at')
            ->where(fn ($w) => $w->whereNull('draft_source')->orWhere('draft_source', '<>', Bottle::DRAFT_SIMULATION))
            ->with(self::WITH)->withCount(['sources', 'axisValues']);
    }

    /**
     * @param  Collection<int, FieldProvenance>  $provenance
     * @param  Collection<int, Bottle>  $sameKey
     * @return array<string, mixed>
     */
    private static function issues(Bottle $b, Collection $provenance, Collection $sameKey): array
    {
        $certainty = $provenance->mapWithKeys(fn (FieldProvenance $p) => [str_contains($p->field, '.') ? substr($p->field, strpos($p->field, '.') + 1) : $p->field => $p->certainty]);
        // Sourcé par l'étiquette de la bouteille elle-même (décision 0104) : dit autrement qu'une page lue.
        $label = $provenance->filter(fn (FieldProvenance $p) => $p->certainty === 'sourced' && str_starts_with((string) $p->note, BottleWriter::LABEL_NOTE))->map(fn (FieldProvenance $p) => substr($p->field, (int) strpos($p->field, '.') + 1))->all();
        $state = ['verified' => [], 'uncertain' => [], 'missing' => []];
        // Mandat ergonomie du 27.12 : statut vérifié / estimé / inconnu de chaque champ d'identité, avec sa provenance.
        $fields = [];
        $mark = function (string $field, string $bucket, ?string $provenance) use (&$state, &$fields, $label) {
            $state[$bucket][] = $field;
            $fields[] = [
                'field' => $field, 'label' => self::FIELD_LABELS[$field] ?? $field,
                'status' => ['verified' => 'verified', 'uncertain' => 'estimated', 'missing' => 'unknown'][$bucket],
                'provenance' => $bucket === 'missing' ? null : ($provenance === 'sourced' && in_array($field, $label, true) ? 'label' : ($provenance ?? 'unknown')),
            ];
        };
        foreach ([...self::IDENTITY, 'maker'] as $field) {
            if ($field === 'maker') {
                $present = array_values(array_filter(self::MAKER, fn ($f) => self::filled($b->getAttribute($f))));
                if (! $present) {
                    $mark('maker', 'missing', null);

                    continue;
                }
                $c = collect($present)->map(fn ($f) => $certainty->get($f))->first(fn ($c) => in_array($c, ['verified_by_owner', 'sourced'], true));
                $mark('maker', $c ? 'verified' : 'uncertain', $c ?? $certainty->get($present[0]));

                continue;
            }
            if (! self::filled($b->getAttribute($field))) {
                $mark($field, 'missing', null);

                continue;
            }
            $c = $certainty->get($field);
            $mark($field, in_array($c, ['verified_by_owner', 'sourced'], true) ? 'verified' : 'uncertain', $c);
        }

        $issues = [];
        $add = function (string $code, ?string $detail = null) use (&$issues) {
            $issues[] = ['code' => $code, 'severity' => self::SEVERITY[$code], 'label' => self::LABELS[$code], 'detail' => $detail];
        };
        $names = fn (array $fields) => implode(', ', array_map(fn ($f) => self::FIELD_LABELS[$f] ?? $f, $fields));
        if ($state['missing']) {
            $add('identity_missing', $names($state['missing']));
        }
        if ($state['uncertain']) {
            $add('uncertain', $names($state['uncertain']));
        }
        if ($b->sources_count === 0) {
            $add('no_source');
        }
        $others = $sameKey->reject(fn (Bottle $o) => $o->id === $b->id);
        if ($others->isNotEmpty()) {
            $add('duplicate', 'même référence que '.$others->pluck('name')->take(3)->implode(', '));
        }
        // Mêmes variantes que la carte (PublicBottleResource::photo) : miniature et détail visibles, principale d'abord.
        $visible = $b->media->filter(fn (Media $m) => $m->kind === 'harmonized' && $m->guest_visible)->sortByDesc(fn (Media $m) => $m->is_primary ? 1 : 0);
        $used = array_filter(['miniature' => $visible->firstWhere('variant', 'thumb'), 'détail' => $visible->firstWhere('variant', 'detail')]);
        if ($used === []) {
            $add('photo_missing');
        } else {
            $disk = Storage::disk('local');
            $problems = [];
            foreach (['miniature', 'détail'] as $variant) {
                if (! isset($used[$variant])) {
                    $problems[] = $variant.' absente';
                } elseif (! $disk->exists($used[$variant]->path)) {
                    $problems[] = $variant.' : fichier introuvable';
                }
            }
            if ($problems) {
                $add('photo_incomplete', implode(', ', $problems));
            }
            $opaque = array_keys(array_filter($used, fn (Media $m) => ! $m->has_alpha));
            if ($opaque) {
                $add('photo_opaque', implode(', ', $opaque));
            }
        }
        if ($b->media->contains(fn (Media $m) => $m->needs_owner_review)) {
            $add('photo_pending');
        }
        if (! self::filled($b->description)) {
            $add('description_missing');
        }
        if ($b->axis_values_count === 0) {
            $add('profile_missing');
        }
        if (self::filled($b->story_text) && $b->story_validated_at === null) {
            $add('story_unvalidated');
        }
        $worst = collect($issues)->pluck('severity')->sortBy(fn ($s) => ['a_corriger' => 0, 'a_verifier' => 1, 'info' => 2][$s])->first();

        return [
            'id' => $b->uuid,
            'name' => $b->name,
            'thumb' => AdminBottleResource::thumb($b),
            'category' => $b->category?->name,
            'published' => $b->published_at !== null,
            'status' => $b->status,
            'state' => [
                'verified' => count($state['verified']),
                'uncertain' => count($state['uncertain']),
                'missing' => count($state['missing']),
            ],
            'fields' => $fields,
            'issues' => $issues,
            'worst' => $worst ?? 'info',
            // Actions qualité conseillées (lot 6g) : à préparer avec estimation du coût.
            'actions' => QualityActions::suggested(array_column($issues, 'code')),
        ];
    }

    private static function filled(mixed $v): bool
    {
        return $v !== null && (! is_string($v) || trim($v) !== '');
    }
}
