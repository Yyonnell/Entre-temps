# 0022 — Profil gustatif facultatif de l'invité (lot 3d)

Date : 25.12.2026. Statut : proposé (revue ChatGPT). Fonctionnalité verrouillée avec Mon carnet (`GUEST_NOTEBOOK=false`).

## Décision

- **Facultatif, désactivé par défaut** (CDC §5). L'invité l'active dans Mon carnet ; rien n'est calculé ni montré avant.
  Le désactiver efface ses corrections (`guest_profiles` : activation et corrections seulement).
- **Déduit à chaque lecture** de ses seules appréciations (`App\Advice\GuestTasteProfile`), références terminées ou
  retirées comprises :
  - appréciée : dernier avis « Très apprécié » ou « Coup de cœur », ou favori sans avis négatif ;
  - moins appréciée : dernier avis « Pas mon goût » ou « Peu apprécié » ;
  - une dégustation **sans avis n'est jamais un avis négatif** (comptée à part, non utilisée) ; une valeur d'axe
    inconnue n'est jamais une valeur faible.
- **Explicable** : pour chaque caractéristique, le niveau déduit, la tendance (appréciées contre moins appréciées),
  le degré de confiance (faible, moyenne, bonne selon le nombre de références) et les **noms** des références qui la
  justifient. S'y ajoutent les arômes récurrents (relevés par l'invité, sinon ceux de la fiche) et les types appréciés.
  Seuls des champs publiables des fiches servent ; aucune référence hors carte n'est identifiée autrement que par le
  nom déjà présent dans le carnet.
- **Corrigeable sans écraser** : par caractéristique, garder la déduction, choisir un niveau, ou « ne pas en tenir
  compte ». Les notes d'origine ne changent jamais.
- **Me conseiller** : le profil n'est utilisé que si l'invité clique « Tenir compte de mon profil gustatif » (aucune
  requête sinon). Les niveaux retenus complètent ses curseurs avec un poids moindre (0,5) ; **un curseur réglé à la
  main l'emporte**. Chaque suggestion est repérée « Déjà dans votre carnet », « Proche de vos goûts » (proximité
  ≥ 0,75 sur les axes connus) ou « Découverte ». Seules les références de la carte sont proposées ; pas d'incitation
  à boire. **Révocable à tout moment** : le profil lu n'est appliqué que s'il appartient à l'invité connecté et que
  rien n'a changé depuis sa lecture. Une activation, une correction ou une désactivation dans Mon carnet le suspend
  aussitôt et il est relu au retour sur le conseil, comme au retour au premier plan (autre onglet). Une désactivation
  ramène aux conseils sans profil. Après une sortie ou un changement d'invité, il n'est jamais réappliqué sans nouvelle
  demande. Une lecture en cours est écartée si l'invité, le consentement ou la demande a changé entre-temps.
- **Information** : l'invité est prévenu que Lionel pourra consulter un profil activé (future vue Plus › Avis invités).
- **Confidentialité** : routes `GET`/`PUT api/card/moi/carnet/profil` sous session de carte + identité invitée +
  repère obligatoire (décision 0021) ; jamais visible des autres invités ; effacé avec l'invité ; inclus dans l'export
  JSON de l'invité et dans la sauvegarde (`guest_profiles`).
- **Restauration** : les tables de Mon carnet absentes d'une archive (export antérieur à leur création) sont vidées
  dans la même transaction (`ExportFormat::CLEARED_WHEN_ABSENT`). Aucune ligne restante ne peut se rattacher à un
  identifiant d'invité réutilisé ; une archive récente les remplace normalement, et un échec annule tout.

## Hors de cette tranche

- Plus › Avis invités (vue de Lionel sur les historiques, favoris, appréciations et profils activés), CDC §5.
- Motifs qualitatifs tirés des commentaires (finesse, équilibre…) : demanderaient une analyse de texte ou une IA.

## Tests

- PHP `GuestProfileTest` : désactivé par défaut, identité exigée ; déduction citée, sans avis ignoré, valeur inconnue
  ignorée, aucun UUID exposé ; corrections validées, notes intactes, désactivation qui oublie ; isolation, export,
  effacement en cascade, sauvegarde.
- Vitest `advisor.test.ts` : sans profil rien ne change ; repères proche, découverte, déjà dégusté ; curseur prioritaire.
- Playwright `carnet-profil.spec.ts` (iPhone, Android, ordinateur) : parcours complet, sans requête avant la demande.
