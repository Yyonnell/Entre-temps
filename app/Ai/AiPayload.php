<?php

namespace App\Ai;

use App\Models\Bottle;

/**
 * Ce qu'un moteur IA peut lire d'une fiche (décision 0017, D6) : liste blanche des champs
 * descriptifs. Jamais : invités, prix d'achat, acquisitions, notes ni évaluations personnelles,
 * prix de marché, statut de publication.
 */
final class AiPayload
{
    public const FIELDS = [
        'name', 'brand', 'expression', 'producer', 'distillery', 'bottler', 'bottler_type', 'country', 'country_code',
        'region', 'abv', 'age_years', 'age_statement', 'vintage', 'bottled_year', 'edition', 'batch', 'cask', 'volume_ml',
        'character', 'description', 'nose', 'palate', 'finish', 'barcode',
    ];

    /** Champs qu'un moteur peut proposer, avec leur longueur maximale (textes) ou leur type. */
    public const PROPOSABLE = [
        'name' => 200, 'brand' => 120, 'expression' => 200, 'producer' => 200, 'distillery' => 200, 'bottler' => 200,
        'country' => 80, 'region' => 120, 'age_statement' => 80, 'edition' => 200, 'batch' => 120, 'cask' => 200,
        'character' => 300, 'description' => 3000, 'nose' => 2000, 'palate' => 2000, 'finish' => 2000,
        'abv' => 'number', 'age_years' => 'integer', 'vintage' => 'integer', 'bottled_year' => 'integer', 'volume_ml' => 'integer',
    ];

    /** Libellés des champs transmis, pour l'écran « Ce qui est envoyé au moteur ». */
    private const LABELS = [
        'name' => 'Nom', 'brand' => 'Marque', 'expression' => 'Expression', 'producer' => 'Producteur', 'distillery' => 'Distillerie',
        'bottler' => 'Embouteilleur', 'bottler_type' => 'Type d’embouteilleur', 'country' => 'Pays', 'country_code' => 'Code pays',
        'region' => 'Région', 'abv' => 'Degré', 'age_years' => 'Âge (années)', 'age_statement' => 'Mention d’âge', 'vintage' => 'Millésime',
        'bottled_year' => 'Année de mise en bouteille', 'edition' => 'Édition', 'batch' => 'Lot', 'cask' => 'Fût', 'volume_ml' => 'Contenance',
        'character' => 'Caractère', 'description' => 'Description', 'nose' => 'Nez', 'palate' => 'Bouche', 'finish' => 'Finale',
        'barcode' => 'Code-barres',
    ];

    /**
     * Description fidèle de ce qu'une demande transmet, et de ce qu'elle ne transmet jamais.
     *
     * @return array{sent: list<string>, photo: string, direct: list<string>, never: list<string>}
     */
    public static function describe(): array
    {
        return [
            'sent' => ['Identifiant technique de la fiche', 'Catégorie', ...array_map(fn (string $f) => self::LABELS[$f] ?? $f, self::FIELDS)],
            'photo' => 'Une photo de la bouteille, pour lire l’étiquette : l’original privé de préférence, sinon le visuel validé. Les photos sont réencodées dès leur téléversement, sans métadonnées (ni position GPS, ni appareil).',
            // Appels directs du moteur réel (décision 0065) : seulement si l'API Gemini est choisie et activée.
            'direct' => [
                'Seulement quand vous avez allumé l’IA, et à votre demande : l’autre hôte ne déclenche aucun envoi en votre nom',
                'Demander au sommelier, sur la carte : l’envie écrite, sans adresse, numéro ni lien, le type et les intensités choisis, les goûts du profil si la personne s’en sert (des niveaux de 1 à 5), et les fiches visibles de la carte',
                'La même chose pour vos invités, seulement si vous leur ouvrez l’IA : jamais leur nom, leur e-mail, leurs avis ni leurs dates',
                'Avis sur une envie : référence, prix vu, critères saisis et verdict de l’analyse locale, sans vos notes ni vos bouteilles',
                'Approfondir vos goûts, dans Mes goûts : les tendances affichées à l’écran, sans celles marquées « à corriger », jamais vos commentaires, vos notes ni vos bouteilles',
                'La même chose pour un invité qui le demande dans Mon carnet, si vous leur ouvrez l’IA : les tendances de son profil, sans nom, bouteille, date ni commentaire',
                'Parcours : thème et références disponibles, jamais les goûts des invités',
                'Offre à analyser : le nom de la bouteille et la présentation publique du vendeur si un lien a été lu, ou la capture d’écran que vous choisissez, réencodée sans métadonnées',
                'Ajout d’une bouteille : les photos de face et de contre-étiquette, réencodées sans métadonnées, et le texte public de la page dont vous collez le lien',
                'Recherche sur Internet : le nom et le type de la bouteille partent au moteur de recherche ; l’IA lit ensuite le texte public des pages trouvées, avec les repères d’édition de la fiche',
                'Suggestion d’achat : votre demande, le budget et vos tendances de goût, et pour « Découvrir autre chose » les styles peu présents chez vous, sans vos bouteilles ; si vous en redemandez, les noms des idées déjà montrées',
            ],
            'never' => [
                'Identité des invités, adresses e-mail, avis, commentaires et historique de leur carnet',
                'Prix d’achat, fournisseurs, dates et commentaires d’acquisition',
                'Vos notes et commentaires tels que vous les avez écrits, le détail de vos favoris et intentions de rachat',
                'Valeur de la collection et prix de marché de vos fiches',
                'Statut de publication et réglages de la carte',
            ],
        ];
    }

    /** @return array<string, mixed> */
    public static function bottle(Bottle $bottle): array
    {
        $out = ['uuid' => $bottle->uuid, 'category' => $bottle->category?->slug];
        foreach (self::FIELDS as $f) {
            $out[$f] = $bottle->getAttribute($f);
        }

        return $out;
    }
}
