# 0068 — Préparation guidée et tableau de bord d'une dégustation

Date : 28.12.2026. Mandat : issue 26, commentaire 8162655392, point 4 (et duplication du point 7).

- **Quatre étapes** : La dégustation, Les invités, Les bouteilles, Récapitulatif. Barre Précédent / Suivant fixe. Seul le nom est requis.
- **Brouillon** : créé en base dès la première étape quittée ; chaque étape quittée est enregistrée, l'ordre et les bouteilles le sont au geste. Une fermeture ramène au tableau de bord de la dégustation.
- **Bouteilles** : recherche avec vignettes, ou composition assistée (moteur local existant ; l'IA réelle reste soumise à ses verrous). Ordre par glisser-déposer, flèches du clavier sur la poignée, ou boutons Monter et Descendre.
- **Déroulement** : Classique ou À l'aveugle ; l'ancienne « révélation progressive » devient l'option avancée « Révéler dans l'ordre du parcours ». Valeurs en base inchangées.
- **Tableau de bord** : actions selon l'état, QR, participants, progression par bouteille, résultats groupés. `answered` est un nombre : jamais qui a répondu.
- **Dupliquer** reprend nom, thème, niveau, déroulement, notes privées de l'hôte, réglage de « Me conseiller » et bouteilles encore disponibles, dans l'ordre. Ni date, participants, avis, QR, accès, révélations ni résultats. Les bouteilles non reprises sont comptées à l'écran.
- **Adresses** : `/gestion/degustations/nouvelle` et `/gestion/degustations/{uuid}`, réservées à l'administrateur avec TOTP comme toute la gestion.

Aucune migration.
