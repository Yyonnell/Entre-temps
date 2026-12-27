# 0052 — Achats : prix suisses sourcés et datés, diversification (lot 9E)

Statut : proposée (mandat lot 9, point 9E). Moteur simulé ; aucune recherche réelle, aucune dépense.

## Contexte

L'analyse critique locale (lot 4) disait déjà affinité, redondance et incertitudes, mais aucun prix ne pouvait être documenté. Le mandat demande des prix indicatifs suisses sourcés et datés, la diversification et l'absence de toute décision d'achat automatique, avec des données privées.

## Décision

- **Relevés de prix** (`purchase_ideas.price_observations`, JSON, colonne additive) : montant en CHF (> 0), vendeur, date d'observation (jamais future), format en cl facultatif, lien http(s) facultatif pour une saisie manuelle et obligatoire pour une proposition de moteur acceptée. 20 relevés au plus par envie, ajout et retrait sous verrou, journalisés. Le lien n'est jamais consulté par le serveur.
- **Synthèse** (`PriceEvidence`) : fourchette ramenée à 70 cl seulement avec au moins deux vendeurs distincts, relevés récents (90 jours au plus) et de format connu. Un relevé ancien est affiché et signalé, hors fourchette. Le prix vu est situé « sous », « dans » ou « au-dessus de » la fourchette, sans jamais conclure à une bonne affaire. Mention permanente : l'application ne décide ni ne passe aucun achat.
- **Diversification** : nouvelle dimension de l'analyse, constat chiffré de la place de la catégorie dans la collection disponible (aucune, peu représentée, bien représentée). Les analyses déjà conservées restent lisibles sans elle.
- **Recherche préparée** (`PriceResearch`) : moteur simulé, aucune proposition. Charge utile minimale : nom, catégorie, pays, devise ; jamais note, lien personnel, évaluation ni historique. Toute réponse de moteur est une donnée non fiable : seules les entrées en CHF, avec vendeur, lien https, date récente et non future sont gardées (balises retirées, 10 au plus), comme propositions à accepter une par une. Rien n'est enregistré automatiquement.
- Routes sous `/gestion/api/conseils/envies/{idea}/prix` (administrateur avec TOTP, limites nommées `envies-prix`, `envies-prix-recherche`). Rien n'est exposé à la carte. Les relevés suivent la liste d'envies dans l'export et la restauration (même table).

## Avant activation réelle

Choix du fournisseur de recherche, coût et plafond, conditions d'utilisation des sites consultés, accord distinct de Lionel.

## Complément (revue 1/2)

- Le prix vu peut porter son format (`price_volume_cl`, facultatif). Il n'est situé par rapport à la fourchette que ramené à 70 cl, dans la même unité ; format inconnu, y compris pour les envies déjà conservées : fourchette affichée, aucune position, et c'est dit.
- Le formulaire de relevé ne suppose plus 70 cl : format vide par défaut (relevé alors hors fourchette).
