<?php

namespace App\Advice;

use App\Ai\AiUsage;
use App\Ai\Live\LiveEngine;
use App\Ai\Live\LiveReply;
use App\Ai\Live\LiveText;
use App\Models\PurchaseIdea;

/**
 * Conseils du moteur réel (décision 0065) : envie d'un invité, avis sur une offre, lecture du profil de l'hôte.
 * Chaque usage envoie un contexte minimisé et ne garde de la réponse que ce que le serveur valide.
 */
final class LiveAdvice
{
    public const SOURCE = 'Sommelier IA (Gemini) : suggestions à prendre comme telles';

    public function __construct(private LiveEngine $engine) {}

    /**
     * @param  list<array<string, mixed>>  $candidates  carte autorisée, exclusions de l'invité déjà retirées
     * @param  ?string  $why  motif du repli, à ne montrer qu'à un hôte
     * @return ?array{recommendations: list<array{id: string, reasons: list<string>}>} null : garder la réponse locale
     */
    public function forGuest(string $text, array $candidates, ?string &$why = null): ?array
    {
        if ($candidates === []) {
            return null;
        }
        // Repères courts et temporaires : aucun identifiant de fiche ne sort du serveur.
        $refs = [];
        $rows = [];
        foreach (array_values($candidates) as $i => $c) {
            $refs['r'.($i + 1)] = $c['id'];
            $axes = array_filter(array_map(fn ($a) => $a['value'] ?? null, $c['axes'] ?? []), fn ($v) => $v !== null);
            $rows[] = array_filter(['ref' => 'r'.($i + 1), 'nom' => $c['name'], 'type' => $c['category'] ?? null, 'sous_type' => $c['subcategory'] ?? null, 'pays' => $c['country'] ?? null,
                'caractere' => $c['character'] ?? null, 'mots' => $c['tags'] ?? [], 'aromes' => $c['aromaFamilies'] ?? [], 'intensites_sur_5' => $axes, 'tourbe' => $c['peat'] ?? null], fn ($v) => $v !== null && $v !== []);
        }
        $reply = $this->engine->ask(AiUsage::GUEST_ADVICE,
            "Tu es le sommelier d'une carte privée de spiritueux et tu tutoies l'invité. Choisis au plus trois références de la liste « carte » qui répondent à son « envie », la meilleure d'abord, avec une ou deux raisons tirées de la fiche. Respecte toute exclusion. Si rien ne convient, renvoie une liste vide.\n".LiveText::RULES,
            ['envie' => $text, 'carte' => $rows],
            LiveText::object(['recommendations' => ['type' => 'array', 'maxItems' => GuestAiAdvisor::MAX_RESULTS, 'items' => LiveText::object(['ref' => ['type' => 'string'], 'reasons' => LiveText::list(2)])]]));
        if (! is_array($reply->data['recommendations'] ?? null)) {
            $why = $reply->why ?? 'Réponse du moteur inexploitable.';

            return null;
        }
        $out = [];
        foreach ($reply->data['recommendations'] as $r) {
            $id = is_array($r) && is_string($r['ref'] ?? null) ? ($refs[$r['ref']] ?? null) : null;
            if ($id !== null) {
                $out[] = ['id' => $id, 'reasons' => LiveText::lines($r['reasons'] ?? null, 2, 160)];
            }
        }

        return ['recommendations' => $out];
    }

    /**
     * Ce qui est envoyé pour une envie : ni note, ni lien, ni vendeur, ni nom d'hôte. Les points pour et contre de
     * l'analyse locale restent ici : ils citent vos bouteilles, leurs notes sur 100 et vos intentions de rachat.
     */
    public static function offerPayload(PurchaseIdea $idea): array
    {
        $c = $idea->criteria;
        $a = $idea->analysis ?? [];
        $prices = PriceEvidence::summarize($idea->price_observations ?? [], isset($c['price_chf']) ? (float) $c['price_chf'] : null, $c['price_volume_cl'] ?? null);

        return array_filter([
            'reference' => $idea->name, 'categorie' => $c['category'] ?? null, 'intensites_sur_5' => $c['axes'] ?? [], 'aromes' => $c['families'] ?? [],
            'prix_vu_chf' => $c['price_chf'] ?? null, 'format_cl' => $c['price_volume_cl'] ?? null, 'releves_de_prix' => $prices['summary'] ?? null,
            'analyse_locale' => array_filter(['verdict' => $a['verdict'] ?? null, 'objectif' => $a['goal'] ?? null, 'dimensions' => $a['dimensions'] ?? []]),
        ], fn ($v) => $v !== null && $v !== []);
    }

    /** @return array{source: string, summary: ?string, for: list<string>, against: list<string>, unknown: list<string>, message: ?string} */
    public function onOffer(PurchaseIdea $idea): array
    {
        $reply = $this->engine->ask(AiUsage::OFFER,
            "Tu aides un collectionneur à juger une bouteille envisagée, et tu le vouvoies. À partir de l'analyse locale, donne un avis nuancé : résumé en deux phrases, points pour, points contre, et ce qu'il reste à vérifier. Ne conclus jamais à une bonne affaire sans relevés de prix. La décision lui appartient.\n".LiveText::RULES,
            self::offerPayload($idea),
            LiveText::object(['summary' => ['type' => 'string'], 'for' => LiveText::list(4), 'against' => LiveText::list(4), 'unknown' => LiveText::list(4)]), repeatable: true);
        $opinion = [
            'summary' => LiveText::clean($reply->data['summary'] ?? null, 500),
            'for' => LiveText::lines($reply->data['for'] ?? null, 4, 220),
            'against' => LiveText::lines($reply->data['against'] ?? null, 4, 220),
            'unknown' => LiveText::lines($reply->data['unknown'] ?? null, 4, 220),
        ];
        // Une réponse sans rien d'utilisable n'est pas un avis, et n'est pas retenue.
        $useful = array_filter($opinion) !== [];
        if ($useful) {
            $this->engine->remember($reply);
        }

        return ['source' => 'Avis IA (Gemini), à vérifier : aucune recherche sur le web, aucun achat'.self::repeated($reply)] + $opinion
            + ['message' => $useful ? null : (self::message($reply) ?? 'IA non utilisée : réponse du moteur inexploitable.')];
    }

    /**
     * Lecture rédigée du profil de l'hôte connecté, à partir du seul contexte minimisé.
     *
     * @param  array<string, mixed>  $context  SommelierReading::context()
     * @return array{source: string, sentences: list<string>, caveats: list<string>}
     */
    public function onProfile(array $context): array
    {
        $local = SommelierReading::read($context);
        // Trop peu de données : aucune conclusion, donc aucun appel.
        if (! $context['enough']) {
            return $local;
        }
        $reply = $this->engine->ask(AiUsage::PROFILE,
            "Tu rédiges la lecture d'un profil de goûts en spiritueux, en vouvoyant son propriétaire : cinq phrases au plus. Reprends la prudence de chaque conclusion (« nettement », « plutôt », « peut-être »). N'affirme rien qui ne figure pas dans le contexte et ne reprends jamais une conclusion corrigée.\n".LiveText::RULES,
            array_diff_key($context, ['scope' => 1]),
            LiveText::object(['sentences' => LiveText::list(5)]), repeatable: true);
        $sentences = LiveText::lines($reply->data['sentences'] ?? null, 5, 300);
        if ($sentences === []) {
            return ['caveats' => array_values(array_filter([self::message($reply) ?? 'IA non utilisée : réponse du moteur inexploitable.', ...$local['caveats']]))] + $local;
        }

        $this->engine->remember($reply);

        return ['source' => 'Lecture rédigée par IA (Gemini) à partir de vos évaluations, à vérifier'.self::repeated($reply), 'sentences' => $sentences, 'caveats' => $local['caveats']];
    }

    /** Réponse reprise telle quelle : le dire, puisqu'aucun appel n'a eu lieu. */
    public static function repeated(LiveReply $reply): string
    {
        return $reply->repeated ? ' (réponse déjà obtenue, aucun nouvel appel)' : '';
    }

    public static function message(LiveReply $reply): ?string
    {
        return $reply->data === null ? 'IA non utilisée : '.$reply->why : null;
    }
}
