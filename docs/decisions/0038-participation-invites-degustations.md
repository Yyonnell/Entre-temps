# 0038 — Participation des invités aux dégustations organisées (lot 6e-2)

Date : 26.12.2026. Statut : proposé, soumis à la revue ChatGPT. Livré désactivé avec Mon carnet.

## Contexte

Le CDC v0.17 (§5, §6, §10) prévoit plusieurs éléments :
- un lien ou un QR dédié pour participer ;
- des appréciations simples ;
- les résultats du groupe ;
- le rattachement explicite à Mon carnet ;
- l'exclusion des suggestions pendant l'événement ;
- aucune fuite d'identité à l'aveugle, côté serveur.

Le socle de gestion a été fusionné avec la PR 56 (décision 0036). La revue ChatGPT de cette PR a demandé un invariant de fin avant d'ouvrir l'événement aux invités.

## Décision

1. **Accès** : il faut à la fois la session de carte, Mon carnet activé (`GUEST_NOTEBOOK`) et un invité identifié. Les routes vivent sous `/api/card/moi/degustations-organisees`. Sans Mon carnet, elles répondent 404 et le bundle invité n'affiche rien.
2. **Lien dédié** :
   - Lionel crée le lien depuis l'événement. Comme pour les QR de la carte, une confirmation récente est exigée.
   - L'URL `…/#degustation=<jeton>` et son QR (SVG) ne sont montrés qu'une fois. Le jeton reste dans le fragment : il n'est jamais envoyé au serveur par le navigateur et disparaît de l'adresse.
   - Seule l'empreinte du jeton est conservée, dans `tasting_event_links`. Cette table n'est jamais exportée et elle est vidée à la restauration.
   - Un nouveau lien révoque l'ancien. Terminer l'événement révoque tous ses liens.
3. **Inscription** :
   - Rejoindre crée une inscription unique par invité et par événement. Aucune dégustation n'est enregistrée à ce stade.
   - Un identifiant d'événement n'est pas une autorisation : un non-participant reçoit 404.
4. **Confidentialité à l'aveugle** :
   - Tant qu'un verre est masqué, l'API ne renvoie que son numéro et l'appréciation de l'invité : ni nom, ni identifiant de bouteille, ni média.
   - Une fois le verre dévoilé, elle renvoie le nom figé, plus l'identifiant de la fiche si celle-ci est encore sur la carte.
5. **Appréciations** :
   - Elles sont facultatives : échelle à 5 niveaux de Mon carnet et commentaire de 1 000 caractères au plus.
   - Elles sont modifiables seulement pendant que l'événement est « en cours ».
   - Elles sont stockées dans `tasting_event_ratings`, distinctes des évaluations de Lionel.
6. **Résultats du groupe** :
   - Les invités les voient seulement une fois l'événement terminé, pour ne pas orienter les avis : nombre, moyenne, coups de cœur.
   - Lionel les voit à tout moment, avec les commentaires, sans nom ni adresse.
7. **Mon carnet** : « Ajouter à mon carnet » se fait verre par verre, sur un verre dévoilé. L'action crée une dégustation datée du jour de l'événement (ou d'aujourd'hui si la date est future), avec l'appréciation donnée. Répétée, elle ne crée pas de doublon.
8. **Exclusion des suggestions** :
   - L'option est activée par défaut et réglable par événement.
   - Pendant un événement en cours, `suggestion_exclusions` (catalogue de la carte) liste les références à écarter de « Me conseiller ».
   - Une référence encore masquée n'y figure jamais, sinon la liste dévoilerait la sélection. En mode classique, toutes les références sont écartées ; à l'aveugle, une référence ne l'est qu'une fois dévoilée. Pour ne rien dévoiler sans laisser suggérer une référence masquée (revue ChatGPT de la PR 59), « Me conseiller » est **suspendu** tant qu'une dégustation à l'aveugle ou à révélation progressive en cours garde une référence masquée (`advisor_paused`). Les invités voient alors un court message. Ce choix du 26.12 vient du coordinateur, sur recommandation de Claude ; Lionel peut le changer.
   - La liste est vide tant que Mon carnet est désactivé : la carte n'est pas modifiée.
9. **Invariant de fin** (revue ChatGPT de la PR 56) :
   - Une dégustation terminée ne se rouvre pas et ne change pas de mode.
   - Elle ne remasque aucune référence et n'accepte plus de lien.
   - Son titre et ses notes restent modifiables.
10. **Sauvegarde** :
    - `tasting_event_participants` et `tasting_event_ratings` sont exportées. Une archive antérieure les vide (`CLEARED_WHEN_ABSENT`).
    - L'effacement d'un invité efface ses inscriptions et ses appréciations (cascade).

## Conséquences

- Rien n'est visible pour les invités tant que Mon carnet n'est pas activé sur TEST.
- Un QR de dégustation scanné sur un appareil sans accès à la carte affiche la marche à suivre (ouvrir la carte, puis scanner de nouveau).
- Le bloc « Dégustations organisées » est recréé à chaque changement d'invité et ignore les réponses d'un invité précédent.
- Les suggestions de sélection par l'IA restent au lot Activation.
