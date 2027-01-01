<?php

namespace App\Advice;

use App\Hosts\CurrentHost;
use App\Models\Bottle;
use App\Models\Category;
use App\Models\OwnerRating;
use App\Reference\ReferenceMatcher;
use Illuminate\Support\Facades\DB;

/**
 * Lot 9C (décision 0050) : lecture « sommelier » du profil de l'hôte connecté. Deux étages :
 *  - `context()` réunit, côté serveur et pour cet hôte seul, ce que le futur moteur IA recevrait : conclusions
 *    établies du profil, mots-clés et mots de commentaires récurrents, favoris et intentions de racheter,
 *    retours « juste / à corriger ». Données minimisées : ni nom d'hôte, ni invité, ni prix, ni texte libre ;
 *  - `read()` en tire une lecture prudente. Aujourd'hui moteur simulé déterministe, sans IA ni envoi.
 * Jamais de profil commun aux deux hôtes ; une conclusion « à corriger » est écartée ; peu de données = pas de conclusion.
 */
final class SommelierReading
{
    public const SOURCE = 'Moteur simulé (aucune IA, lecture déterministe de vos données)';

    /** En dessous, aucune conclusion n'est tirée (mandat 9C : prudence sur données rares). */
    public const MIN_BASIS = 3;

    /** Un mot-clé ou un mot de commentaire compte s'il revient sur au moins autant de bouteilles d'un même côté. */
    public const RECURRENT_MIN = 2;

    /** Mots de dégustation cherchés dans les commentaires (le texte libre lui-même ne sort jamais d'ici). */
    private const COMMENT_WORDS = [
        'tourbe' => 'tourbé', 'fume' => 'fumé', 'vanille' => 'vanillé', 'epice' => 'épicé', 'fruite' => 'fruité',
        'boise' => 'boisé', 'sucre' => 'sucré', 'gourmand' => 'gourmand', 'amer' => 'amer', 'sec' => 'sec',
        'floral' => 'floral', 'agrume' => 'agrumes', 'miel' => 'miel', 'chocolat' => 'chocolat', 'cafe' => 'café',
        'iode' => 'iodé', 'puissant' => 'puissant', 'doux' => 'doux', 'long' => 'long', 'court' => 'court',
    ];

    /** Mots de dégustation reconnus dans un commentaire, seuls à pouvoir en sortir. @return list<string> */
    public static function words(string $comment): array
    {
        $norm = ' '.ReferenceMatcher::normalize($comment).' ';

        return array_values(array_filter(self::COMMENT_WORDS, fn (string $stem) => preg_match('/ '.$stem.'(e|ue)? /', $norm) === 1, ARRAY_FILTER_USE_KEY));
    }

    /**
     * Conclusions utiles à une demande qui vise ces types (décision 0083) : celles de chaque type assez évalué, marquées de ce
     * type s'il y en a plusieurs. Aucun ne l'est : profil global, à titre indicatif, en le disant.
     *
     * @param  list<Category>  $types
     * @return array{conclusions: list<array<string, mixed>>, indicative: bool, note: string}
     */
    public static function forTypes(array $types): array
    {
        $names = fn (array $l) => implode(', ', array_map(fn (Category $c) => $c->name, $l));
        $own = array_map(fn (Category $c) => [$c, self::context($c)], $types);
        $known = array_values(array_filter($own, fn ($o) => $o[1]['enough']));
        $rare = $names(array_column(array_filter($own, fn ($o) => ! $o[1]['enough']), 0));
        $few = $rare === '' ? '' : "Trop peu d’évaluations en {$rare}";
        if ($known === []) {
            $fixed = array_merge(...array_map(fn ($o) => array_map(fn ($c) => $c + ['type' => $o[0]->name], $o[1]['conclusions']), $own));

            return ['conclusions' => [...$fixed, ...self::withoutSet($own)], 'indicative' => $types !== [], 'note' => $types === [] ? 'Profil global : aucun type précisé.' : "{$few} : votre profil global sert d’indication."];
        }
        // Part égale à chaque type, et au profil global s'il sert d'indice : une demande ne reçoit que douze conclusions.
        $share = max(1, intdiv(12, count($known) + ($rare === '' ? 0 : 1)));
        $conclusions = array_merge(...array_map(fn ($o) => array_map(fn ($c) => count($types) > 1 ? $c + ['type' => $o[0]->name] : $c, array_slice($o[1]['conclusions'], 0, $share)), $known));
        foreach ($own as [$type, $context]) {
            if (! $context['enough']) {
                // Trop peu d'avis, mais des niveaux fixés par l'hôte pour ce type.
                $conclusions = [...$conclusions, ...array_map(fn ($c) => $c + ['type' => $type->name], $context['conclusions'])];
            }
        }
        if ($rare !== '') {
            // Type trop peu évalué : le profil global, comme indice pour lui seul, jamais comme un goût établi.
            $conclusions = [...$conclusions, ...array_slice(self::withoutSet(array_filter($own, fn ($o) => ! $o[1]['enough']), true), 0, $share)];
        }

        return ['conclusions' => $conclusions, 'indicative' => false,
            'note' => 'D’après vos évaluations en '.$names(array_column($known, 0)).'.'.($few === '' ? '' : " {$few} : pour ce type, votre profil global sert seulement d’indication.")];
    }

    /**
     * Conclusions du profil global pour des types trop peu évalués, sans celles d'un axe que l'hôte a réglé ou ignoré pour tous
     * ces types : le réglage du type prime. Réglé pour certains seulement, l'indice ne vaut que pour les autres.
     *
     * @param  array<array{0: Category, 1: array<string, mixed>}>  $own
     * @return list<array<string, mixed>>
     */
    private static function withoutSet(array $own, bool $hint = false): array
    {
        $out = [];
        foreach (self::context()['conclusions'] as $c) {
            $axis = str_starts_with($c['key'], 'axe:') ? explode(':', $c['key'])[1] : null;
            $left = array_filter($own, fn ($o) => $axis === null || ! in_array($axis, $o[1]['set'], true));
            if ($own === [] || $left !== []) {
                $out[] = $c + ($hint || count($left) < count($own) ? ['hint' => implode(', ', array_map(fn ($o) => $o[0]->name, $left))] : []);
            }
        }

        return $out;
    }

    /** @return array<string, mixed> */
    public static function context(?Category $category = null, ?Category $subcategory = null): array
    {
        $profile = TasteProfile::build($category, $subcategory);
        $scope = $category ? $category->slug.($subcategory ? '/'.$subcategory->slug : '') : 'global';
        $host = CurrentHost::get();
        $feedback = DB::table('taste_feedback')->where('host_id', $host->id)->where('scope', $scope)
            ->pluck('verdict', 'conclusion')->all();

        $conclusions = [];
        $corrected = [];
        // Le retour suit la conclusion jugée, sens compris (`axe:fume:disliked`) : après une inversion de tendance,
        // l'ancien verdict ne s'applique pas à la nouvelle conclusion. Un retour sans sens (antérieur) reste sans effet.
        $insight = array_column($profile['insight']['tastes'] ?? [], null, 'key');
        $add = function (string $base, string $side, string $statement, string $confidence) use (&$conclusions, &$corrected, $feedback, $insight) {
            $key = $base.':'.$side;
            $verdict = $feedback[$key] ?? null;
            if ($verdict === 'wrong') {
                $corrected[] = ['key' => $key, 'statement' => $statement];

                return;
            }
            // L'analyse gardée (décision 0096) précise une conclusion, ou la ramène à un avis partagé ; elle n'en ajoute aucune.
            $known = $insight[$base] ?? null;
            $conclusions[] = ['key' => $key, 'side' => $side, 'statement' => $statement, 'confidence' => ($known['side'] ?? null) === 'partage' && $verdict !== 'right' ? 'faible' : $confidence, 'confirmed' => $verdict === 'right']
                + (isset($known['nuance']) ? ['nuance' => $known['nuance']] : []);
        };
        $fixed = [];
        foreach ($profile['axes'] as $a) {
            if ($a['correction'] !== null) {
                // Niveau fixé à la main (décision 0098) : il remplace la conclusion tirée des avis.
                if ($a['stance'] !== null) {
                    [$side, $word] = match ($a['stance']) {
                        'plutôt marqué' => ['liked', 'présent'],
                        'plutôt discret' => ['disliked', 'marqué'],
                        default => ['moyen', 'moyen'],
                    };
                    $fixed[] = $conclusions[] = ['key' => 'axe:'.$a['key'].':'.$side, 'side' => $side, 'statement' => $a['label'].' '.$word, 'confidence' => 'élevée', 'confirmed' => true, 'level' => $a['correction']];
                }
            } elseif ($a['trend'] === 'plutôt marqué') {
                $add('axe:'.$a['key'], 'liked', $a['label'].' présent', $a['confidence']);
            } elseif ($a['trend'] === 'plutôt discret') {
                $add('axe:'.$a['key'], 'disliked', $a['label'].' marqué', $a['confidence']);
            }
        }
        foreach ($profile['families'] as $f) {
            if ($f['tendency'] === 'appréciée' || $f['tendency'] === 'moins appréciée') {
                $n = count($f['liked']) + count($f['disliked']);
                $add('famille:'.$f['key'], $f['tendency'] === 'appréciée' ? 'liked' : 'disliked', 'Famille '.mb_strtolower($f['label']), TasteProfile::confidence($n));
            }
        }
        foreach ($profile['signals'] as $s) {
            if ($s['trend']) {
                $add('signal:'.$s['key'], $s['side'], $s['label'], TasteProfile::confidence($s['count']));
            }
        }

        $ids = array_merge(array_column($profile['liked'], 'id'), array_column($profile['disliked'], 'id'));
        $side = array_fill_keys(array_column($profile['liked'], 'id'), 'liked') + array_fill_keys(array_column($profile['disliked'], 'id'), 'disliked');
        $bottles = Bottle::query()->whereIn('uuid', $ids)->with('tags:id,label')->get(['id', 'uuid']);
        $tagSeen = [];
        foreach ($bottles as $b) {
            foreach ($b->tags as $t) {
                $tagSeen[$t->label][$side[$b->uuid]][$b->id] = true;
            }
        }
        $words = [];
        $comments = $host->restrict(OwnerRating::query())->whereIn('bottle_id', $bottles->pluck('id'))->whereNotNull('comment')->get(['bottle_id', 'comment']);
        $uuidOf = $bottles->pluck('uuid', 'id');
        foreach ($comments as $c) {
            foreach (self::words((string) $c->comment) as $label) {
                $words[$label][$side[$uuidOf[$c->bottle_id]]][$c->bottle_id] = true;
            }
        }

        $basis = $profile['basis'];
        $favorites = array_values(array_filter($profile['liked'], fn ($e) => $e['favorite']));
        $repurchase = ['yes' => 0, 'maybe' => 0, 'no' => 0];
        foreach ([...$profile['liked'], ...$profile['disliked']] as $e) {
            if (isset($repurchase[$e['repurchase'] ?? ''])) {
                $repurchase[$e['repurchase']]++;
            }
        }

        return [
            'scope' => $scope,
            'profile' => 'individuel',
            'basis' => $basis,
            'enough' => $basis >= self::MIN_BASIS,
            'confidence' => $profile['confidence'],
            'owned' => ['available' => $profile['owned']['available'], 'rated' => $profile['owned']['rated']],
            'conclusions' => $basis >= self::MIN_BASIS ? $conclusions : $fixed,
            'corrected' => $corrected,
            // Axes réglés ou ignorés à la main dans ce profil.
            'set' => array_values(array_column(array_filter($profile['axes'], fn ($a) => $a['correction'] !== null), 'key')),
            'tags' => self::recurrent($tagSeen),
            'comment_words' => self::recurrent($words),
            'favorites' => count($favorites),
            'repurchase' => $repurchase,
            'references' => array_slice(array_map(fn ($e) => ['name' => $e['name'], 'category' => $e['category']], $profile['liked']), 0, 5),
        ];
    }

    /**
     * Lecture prudente du contexte (moteur simulé). Chaque phrase dit sa fiabilité ; rien n'est affirmé sous le seuil.
     *
     * @param  array<string, mixed>  $ctx
     * @return array{source: string, sentences: list<string>, caveats: list<string>}
     */
    public static function read(array $ctx): array
    {
        $caveats = [];
        $sentences = [];
        if (! $ctx['enough']) {
            $caveats[] = "Trop peu d'évaluations nettes ({$ctx['basis']}) pour une lecture : au moins ".self::MIN_BASIS.' bouteilles appréciées ou moins appréciées sont nécessaires.';

            return ['source' => self::SOURCE, 'sentences' => [], 'caveats' => $caveats];
        }
        $prudence = fn (string $c) => match ($c) {
            'élevée' => 'nettement',
            'moyenne' => 'plutôt',
            default => 'peut-être',
        };
        $liked = array_values(array_filter($ctx['conclusions'], fn ($c) => $c['side'] === 'liked'));
        $disliked = array_values(array_filter($ctx['conclusions'], fn ($c) => $c['side'] === 'disliked'));
        foreach ($liked as $c) {
            $sentences[] = 'Vous appréciez '.$prudence($c['confidence']).' : '.mb_strtolower($c['statement']).($c['confirmed'] ? ' (confirmé par vous)' : '').'.';
        }
        foreach ($disliked as $c) {
            $sentences[] = 'Vous appréciez '.$prudence($c['confidence']).' moins : '.mb_strtolower($c['statement']).($c['confirmed'] ? ' (confirmé par vous)' : '').'.';
        }
        foreach (array_filter($ctx['conclusions'], fn ($c) => $c['side'] === 'moyen') as $c) {
            $sentences[] = 'Vous recherchez : '.mb_strtolower($c['statement'])." ({$c['level']}/5, fixé par vous).";
        }
        foreach (['tags' => 'Mots-clés', 'comment_words' => 'Dans vos commentaires'] as $k => $title) {
            $l = array_column(array_filter($ctx[$k], fn ($t) => $t['side'] === 'liked'), 'label');
            $d = array_column(array_filter($ctx[$k], fn ($t) => $t['side'] === 'disliked'), 'label');
            if ($l) {
                $sentences[] = "{$title} : « ".implode(' », « ', $l).' » revient chez les bouteilles appréciées.';
            }
            if ($d) {
                $sentences[] = "{$title} : « ".implode(' », « ', $d).' » revient chez les bouteilles moins appréciées.';
            }
        }
        if ($ctx['repurchase']['yes'] > 0) {
            $sentences[] = "Vous rachèteriez {$ctx['repurchase']['yes']} des bouteilles évaluées ici.";
        }
        if ($sentences === []) {
            $caveats[] = 'Pas encore de tendance nette dans ce profil.';
        }
        if ($ctx['corrected']) {
            $caveats[] = 'Écarté à votre demande : '.implode(', ', array_column($ctx['corrected'], 'statement')).'.';
        }
        if ($ctx['confidence'] === 'faible') {
            $caveats[] = 'Fiabilité faible : peu de bouteilles évaluées dans ce profil.';
        }
        $caveats[] = 'Ce que vous possédez n’est pas ce que vous appréciez : seules vos évaluations, favoris et intentions comptent.';

        return ['source' => self::SOURCE, 'sentences' => $sentences, 'caveats' => $caveats];
    }

    /**
     * @param  array<string, array<string, array<int, bool>>>  $seen
     * @return list<array{label: string, side: string, count: int}>
     */
    private static function recurrent(array $seen): array
    {
        $out = [];
        foreach ($seen as $label => $sides) {
            $l = count($sides['liked'] ?? []);
            $d = count($sides['disliked'] ?? []);
            if ($l >= self::RECURRENT_MIN && $d === 0) {
                $out[] = ['label' => (string) $label, 'side' => 'liked', 'count' => $l];
            } elseif ($d >= self::RECURRENT_MIN && $l === 0) {
                $out[] = ['label' => (string) $label, 'side' => 'disliked', 'count' => $d];
            }
        }
        usort($out, fn ($a, $b) => [$a['side'], -$a['count'], $a['label']] <=> [$b['side'], -$b['count'], $b['label']]);

        return $out;
    }
}
