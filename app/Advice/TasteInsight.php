<?php

namespace App\Advice;

use App\Ai\Live\LiveText;
use App\Models\Category;
use App\Models\Guest;
use App\Models\Host;
use App\Models\TasteEnrichment;
use Illuminate\Support\Facades\DB;

/**
 * Analyse de Charles gardée dans le profil (décision 0096), pour un invité ou un hôte.
 *  - `subject()` réduit un profil déjà calculé aux constats que le moteur peut nuancer : ni nom, ni bouteille, ni date, ni note.
 *  - `validate()` ne garde de la réponse que des constats envoyés, dans leur sens, à un niveau d'écart au plus. L'IA nuance ou
 *    prend du recul ; elle n'invente aucun goût.
 *  - `current()` relit l'analyse face aux avis d'aujourd'hui : ce qu'ils ne justifient plus n'est ni montré ni utilisé.
 * Déductions, corrections et évaluations ne sont jamais modifiées ; une correction de la personne passe toujours avant.
 */
final class TasteInsight
{
    public const FRESH = 'a_jour';

    /** De nouveaux avis depuis : elle reste lisible, et le dit. */
    public const DATED = 'a_actualiser';

    /** Des avis qui la fondaient ont changé ou disparu : seuls les constats encore vrais restent. */
    public const UNFOUNDED = 'depassee';

    /** Types analysés en plus du profil global, les mieux étayés d'abord : la réponse reste courte. */
    public const MAX_TYPES = 4;

    private const RANKS = ['faible' => 1, 'moyenne' => 2, 'bonne' => 3, 'élevée' => 3];

    private const SIDES = ['apprecie', 'moins', 'partage', 'niveau'];

    /** Structure de la réponse, volontairement simple : chaque valeur est revue par `validate()`. */
    public static function schema(): array
    {
        $list = fn (array $items) => ['type' => 'array', 'items' => $items];

        return LiveText::object(['profils' => $list(LiveText::object([
            'ref' => ['type' => 'string'], 'synthese' => ['type' => 'string'],
            'gouts' => $list(LiveText::object(['cle' => ['type' => 'string'], 'sens' => ['type' => 'string'], 'niveau' => ['type' => ['integer', 'null']], 'nuance' => ['type' => 'string']])),
            'contradictions' => $list(['type' => 'string']), 'pistes' => $list(['type' => 'string']),
        ]))]);
    }

    /** Consigne commune ; `$voice` dit à qui l'analyse s'adresse. */
    public static function instructions(string $voice): string
    {
        $name = config('entretemps.sommelier.name');

        return "Tu es {$name}, sommelier virtuel. Tu approfondis un profil de goûts en spiritueux et {$voice}. Pour chaque profil reçu, reprends son « ref » et donne : « synthese », une seule phrase qui dit ce que les constats donnent ensemble ; « gouts », les constats que tu peux préciser (six au plus), avec leur « cle » exacte, leur « sens » repris tel quel, ou « partage » si tu en doutes, leur « niveau » de 1 à 5 (null si inconnu) et une « nuance » de quinze mots au plus ; « contradictions », deux au plus ; « pistes », deux styles au plus à découvrir, présentés comme des hypothèses. Garde la prudence de chaque « fiabilite ». N'affirme rien qui ne découle des constats, n'emprunte rien d'un profil à l'autre, ne contredis jamais un constat « corrige » par la personne et ne nomme aucune bouteille.\n".LiveText::RULES;
    }

    /**
     * Constats d'un profil d'invité, tel que GuestTasteProfile::build() le donne.
     *
     * @param  array<string, mixed>  $p
     * @return array<string, array<string, mixed>>
     */
    public static function guestFacts(array $p): array
    {
        $facts = [];
        foreach ($p['axes'] as $a) {
            if ($a['correction'] === 'ignore' || ($a['correction'] === null && $a['suggested'] === null)) {
                continue;
            }
            $facts['axe:'.$a['key']] = [
                'label' => $a['label'], 'level' => $a['correction'] ?? $a['suggested'], 'fixed' => $a['correction'] !== null, 'confidence' => $a['confidence'],
                'side' => $a['correction'] !== null ? 'niveau' : match (true) {
                    $a['trend'] === 'up' => 'apprecie', $a['trend'] === 'down' => 'moins', $a['disliked'] !== [] => 'partage', default => 'niveau'
                },
            ];
        }
        foreach (['liked' => 'apprecie', 'disliked' => 'moins'] as $list => $side) {
            foreach ($p['families'][$list] as $f) {
                $key = 'famille:'.$f['key'];
                $facts[$key] = ['label' => 'Arômes : '.mb_strtolower($f['label']), 'level' => null, 'fixed' => false, 'confidence' => $f['count'] >= 4 ? 'bonne' : ($f['count'] >= 2 ? 'moyenne' : 'faible'),
                    'side' => isset($facts[$key]) ? 'partage' : $side];
            }
        }

        return $facts;
    }

    /**
     * Constats du profil d'un hôte : conclusions qu'il n'a pas corrigées, puis niveaux appréciés sans tendance.
     *
     * @param  array<string, mixed>  $profile  TasteProfile::build()
     * @param  array<string, string>  $verdicts  retours « right » ou « wrong » par conclusion
     * @return array<string, array<string, mixed>>
     */
    public static function hostFacts(array $profile, array $verdicts): array
    {
        $facts = [];
        $add = function (string $key, string $label, string $side, ?int $level, string $confidence) use (&$facts, $verdicts) {
            $verdict = $verdicts[$key.':'.($side === 'moins' ? 'disliked' : 'liked')] ?? null;
            if ($verdict !== 'wrong') {
                $facts[$key] = ['label' => $label, 'side' => $side, 'level' => $level, 'fixed' => false, 'confidence' => $confidence];
            }
        };
        foreach ($profile['axes'] as $a) {
            if (($a['correction'] ?? null) !== null) {
                // Niveau fixé par l'hôte : dit au moteur comme tel, jamais nuancé. « Ignoré » : rien ne part.
                if ($a['correction'] !== 'ignore') {
                    $facts['axe:'.$a['key']] = ['label' => $a['label'], 'side' => 'niveau', 'level' => $a['correction'], 'fixed' => true, 'confidence' => $a['confidence']];
                }

                continue;
            }
            $level = $a['liked_mean'] === null ? null : GuestTasteProfile::level($a['liked_mean']);
            if ($a['trend'] !== null) {
                $add('axe:'.$a['key'], $a['label'], $a['trend'] === 'plutôt marqué' ? 'apprecie' : 'moins', $level, $a['confidence']);
            } elseif ($level !== null && count($a['liked']) >= 2) {
                $add('axe:'.$a['key'], $a['label'], $a['disliked'] === [] ? 'niveau' : 'partage', $level, TasteProfile::confidence(count($a['liked'])));
            }
        }
        foreach ($profile['families'] as $f) {
            if ($f['tendency'] !== 'partagée') {
                $add('famille:'.$f['key'], 'Famille '.mb_strtolower($f['label']), $f['tendency'] === 'appréciée' ? 'apprecie' : 'moins', null, TasteProfile::confidence(count($f['liked']) + count($f['disliked'])));
            }
        }
        foreach ($profile['signals'] as $s) {
            if ($s['trend']) {
                $add('signal:'.$s['key'], $s['label'], $s['side'] === 'liked' ? 'apprecie' : 'moins', null, TasteProfile::confidence($s['count']));
            }
        }

        return $facts;
    }

    /**
     * Profil tel qu'il part : un repère court et ses constats, sans rien qui identifie la personne ni ses bouteilles.
     *
     * @param  array<string, array<string, mixed>>  $facts
     * @return array<string, mixed>
     */
    public static function payload(string $ref, string $label, array $facts): array
    {
        return ['ref' => $ref, 'perimetre' => $label, 'constats' => array_map(fn (string $key, array $f) => array_filter([
            'cle' => $key, 'libelle' => $f['label'], 'sens' => $f['side'], 'niveau_sur_5' => $f['level'], 'fiabilite' => $f['confidence'], 'corrige' => $f['fixed'] ?: null,
        ], fn ($v) => $v !== null), array_keys($facts), $facts)];
    }

    /**
     * Réponse contrôlée, profil par profil ; un profil sans rien d'utilisable est absent.
     *
     * @param  array<mixed>|null  $reply
     * @param  array<string, array{scope: string, facts: array<string, array<string, mixed>>}>  $subjects  par repère
     * @return array<string, array<string, mixed>> par périmètre
     */
    public static function validate(?array $reply, array $subjects): array
    {
        $out = [];
        foreach (is_array($reply['profils'] ?? null) ? $reply['profils'] : [] as $p) {
            $subject = is_array($p) && is_string($p['ref'] ?? null) ? ($subjects[$p['ref']] ?? null) : null;
            if ($subject === null || isset($out[$subject['scope']])) {
                continue;
            }
            $tastes = [];
            foreach (is_array($p['gouts'] ?? null) ? $p['gouts'] : [] as $g) {
                $key = is_array($g) && is_string($g['cle'] ?? null) ? $g['cle'] : '';
                $fact = $subject['facts'][$key] ?? null;
                $side = $g['sens'] ?? null;
                // Un constat jamais envoyé, corrigé par la personne ou retourné n'est pas une nuance.
                if ($fact === null || $fact['fixed'] || isset($tastes[$key]) || ! in_array($side, self::SIDES, true) || ! in_array($side, [$fact['side'], 'partage'], true)) {
                    continue;
                }
                $level = is_int($g['niveau'] ?? null) && $fact['level'] !== null && $g['niveau'] >= 1 && $g['niveau'] <= 5 && abs($g['niveau'] - $fact['level']) <= 1 ? $g['niveau'] : null;
                $nuance = LiveText::clean($g['nuance'] ?? null, 160);
                if ($nuance !== null || $level !== null) {
                    $tastes[$key] = ['key' => $key, 'label' => $fact['label'], 'side' => $side, 'level' => $level, 'nuance' => $nuance, 'confidence' => $fact['confidence'], 'from' => ['side' => $fact['side'], 'level' => $fact['level']]];
                }
            }
            $summary = LiveText::clean($p['synthese'] ?? null, 300);
            // Une phrase seule n'est rattachée à aucun constat : ce n'est pas une analyse.
            if ($tastes !== []) {
                $out[$subject['scope']] = ['facts' => self::marks($subject['facts']), 'summary' => $summary, 'tastes' => array_slice(array_values($tastes), 0, 6),
                    'contradictions' => LiveText::lines($p['contradictions'] ?? null, 2, 200), 'leads' => LiveText::lines($p['pistes'] ?? null, 2, 200)];
            }
        }

        return $out;
    }

    /**
     * Ce qu'un constat affirme, sans son libellé : gardé avec l'analyse, comparé à chaque lecture.
     *
     * @param  array<string, array<string, mixed>>  $facts
     * @return array<string, array<string, mixed>>
     */
    private static function marks(array $facts): array
    {
        return array_map(fn (array $f) => ['side' => $f['side'], 'level' => $f['level'], 'fixed' => $f['fixed'], 'confidence' => $f['confidence']], $facts);
    }

    /**
     * Tous les constats envoyés tiennent-ils encore ? Une fiabilité en baisse, une correction ou un sens différent défait la
     * synthèse. Seuls de nouveaux avis peuvent déplacer un niveau d'un cran : l'analyse se dit alors à actualiser.
     *
     * @param  array<string, array<string, mixed>>  $sent
     * @param  array<string, array<string, mixed>>  $now
     */
    private static function stands(array $sent, array $now, bool $more): bool
    {
        foreach ($sent as $key => $was) {
            $is = $now[$key] ?? null;
            if ($is === null || $is['side'] !== $was['side'] || $is['fixed'] !== $was['fixed'] || self::RANKS[$is['confidence']] < self::RANKS[$was['confidence']]
                || ($is['level'] !== $was['level'] && ($was['fixed'] || ! $more || $is['level'] === null || $was['level'] === null || abs($is['level'] - $was['level']) > 1))) {
                return false;
            }
        }

        return true;
    }

    /**
     * Remplace les analyses de cette personne pour ces périmètres ; une analyse d'un autre périmètre reste. À appeler dans une transaction.
     *
     * @param  array<string, array<string, mixed>>  $insights  par périmètre
     * @param  array<string, list<string>>  $proofs  par périmètre
     */
    public static function store(Guest|Host $owner, array $insights, array $proofs): void
    {
        $key = $owner instanceof Guest ? 'guest_id' : 'host_id';
        foreach ($insights as $scope => $data) {
            TasteEnrichment::query()->updateOrCreate([$key => $owner->id, 'scope' => (string) $scope], ['data' => $data, 'proofs' => $proofs[$scope]])->touch();
        }
    }

    /**
     * Analyse encore justifiée par les avis d'aujourd'hui ; null s'il n'y en a pas.
     *
     * @param  array<string, array<string, mixed>>  $facts  constats actuels du même périmètre
     * @param  \Closure(): list<string>  $proofs  avis actuels du même périmètre
     * @return ?array{state: string, at: string, summary: ?string, tastes: list<array<string, mixed>>, contradictions: list<string>, leads: list<string>}
     */
    public static function current(Guest|Host $owner, string $scope, array $facts, \Closure $proofs): ?array
    {
        $row = TasteEnrichment::query()->where($owner instanceof Guest ? 'guest_id' : 'host_id', $owner->id)->where('scope', $scope)->first();
        if ($row === null) {
            return null;
        }
        $proofs = $proofs();
        $more = count($proofs) > count($row->proofs);
        // Le stockage JSON ne garde pas l'ordre des clés : la comparaison n'en tient pas compte.
        $state = match (true) {
            array_diff($row->proofs, $proofs) !== [] || ! self::stands($row->data['facts'], $facts, $more) => self::UNFOUNDED,
            $more || $row->data['facts'] != self::marks($facts) => self::DATED,
            default => self::FRESH,
        };
        $tastes = array_values(array_filter($row->data['tastes'], function (array $t) use ($facts) {
            $now = $facts[$t['key']] ?? null;

            return $now !== null && ! $now['fixed'] && $now['side'] === $t['from']['side'] && $now['level'] === $t['from']['level'];
        }));
        $whole = $state !== self::UNFOUNDED;

        return ['state' => $state, 'at' => $row->updated_at->toIso8601String(), 'summary' => $whole ? $row->data['summary'] : null,
            // Fiabilité d'aujourd'hui, jamais celle du jour de l'analyse.
            'tastes' => array_map(fn (array $t) => ['confidence' => $facts[$t['key']]['confidence']] + array_diff_key($t, ['from' => 1]), $tastes), 'contradictions' => $whole ? $row->data['contradictions'] : [], 'leads' => $whole ? $row->data['leads'] : []];
    }

    /**
     * Niveaux utilisables par une recommandation : précisés par l'analyse, étayés par au moins deux avis.
     *
     * @param  ?array<string, mixed>  $insight  `current()`
     * @return array<string, int> par axe
     */
    public static function levels(?array $insight): array
    {
        $out = [];
        foreach ($insight['tastes'] ?? [] as $t) {
            if ($t['level'] !== null && $t['side'] !== 'partage' && $t['confidence'] !== 'faible' && str_starts_with($t['key'], 'axe:')) {
                $out[substr($t['key'], 4)] = $t['level'];
            }
        }

        return $out;
    }

    /** Une évaluation nouvelle et marquée, jamais comprise dans une analyse : seule raison d'en permettre une à un invité. */
    public static function pending(Guest $guest): bool
    {
        return $guest->tastings()->whereNotNull('bottle_id')->where('planned', false)->whereNull('analysed_at')
            ->where(fn ($q) => $q->where('rating', '>=', GuestTasteProfile::LIKED_MIN)->orWhere('rating', '<=', GuestTasteProfile::DISLIKED_MAX))->exists();
    }

    /**
     * Ce qui part pour un invité, figé avec les avis dont il est tiré : profil global, puis types assez étayés.
     *
     * @return array{subjects: array<string, array{scope: string, facts: array<string, array<string, mixed>>}>, proofs: array<string, list<string>>, payload: array<string, mixed>, tastings: list<int>}
     */
    public static function snapshot(Guest $guest): array
    {
        $corrections = $guest->profile->corrections ?? [];
        // Les identifiants d'abord : un avis enregistré ensuite reste à analyser.
        $tastings = $guest->tastings()->whereNotNull('rating')->where('planned', false)->pluck('id')->all();
        $all = GuestTasteProfile::build($guest, $corrections);
        $profiles = ['global' => [$all, 'tous les spiritueux']];
        $types = [];
        foreach (Category::query()->whereNull('parent_id')->whereIn('slug', array_column($all['types'], 'key'))->orderBy('sort_order')->get() as $c) {
            $own = GuestTasteProfile::build($guest, $corrections, category: $c);
            $n = $own['basis']['liked'] + $own['basis']['disliked'];
            if ($n >= GuestTasteProfile::CATEGORY_MIN) {
                $types[] = [$n, $c->slug, $own, $c->name];
            }
        }
        usort($types, fn ($a, $b) => $b[0] <=> $a[0]);
        foreach (array_slice($types, 0, self::MAX_TYPES) as [, $slug, $own, $name]) {
            $profiles[$slug] = [$own, $name];
        }
        $out = ['subjects' => [], 'proofs' => [], 'payload' => ['profils' => []], 'tastings' => $tastings];
        foreach ($profiles as $scope => [$p, $label]) {
            $facts = self::guestFacts($p);
            // Rien, ou seulement des niveaux fixés par la personne : aucune nuance possible.
            if (array_filter($facts, fn (array $f) => ! $f['fixed']) === []) {
                continue;
            }
            $ref = 'p'.(count($out['subjects']) + 1);
            $out['subjects'][$ref] = ['scope' => (string) $scope, 'facts' => $facts];
            $out['proofs'][$scope] = GuestTasteProfile::proofs($guest, $scope === 'global' ? null : Category::query()->whereNull('parent_id')->where('slug', $scope)->first());
            $out['payload']['profils'][] = self::payload($ref, $label, $facts);
        }

        return $out;
    }

    /** Verdicts de l'hôte sur les conclusions d'un périmètre. @return array<string, string> */
    public static function verdicts(Host $host, string $scope): array
    {
        return DB::table('taste_feedback')->where('host_id', $host->id)->where('scope', $scope)->pluck('verdict', 'conclusion')->all();
    }
}
