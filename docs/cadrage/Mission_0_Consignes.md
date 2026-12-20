# L’Entre-Temps — Mission 0 pour Claude
**20 décembre 2026 — Lionel Emery**

## Objectif
Préparer l'architecture et le plan de développement d'une application personnelle de gestion d'environ 80 références de spiritueux. Ne pas coder, acheter de service, créer de compte ou déployer en production à ce stade. Le cahier des charges v0.15 joint est le référentiel principal ; les arbitrages sont à valider par Lionel.

## Références
- Cahier_des_charges_Spiritueux_v0.1.md, version interne **0.15**.
- Maquette hybride validée : https://carte-spiritueux-edition-nocturne.daintypistachio10.chatgpt.site
- Vue admin de démonstration : https://carte-spiritueux-edition-nocturne.daintypistachio10.chatgpt.site/?admin=1
- Kit L_Entre_Temps_Kit_Logos.zip : logo principal F, horizontal C, pressoir seul, icône application, SVG et PNG.
- Le site est une maquette privée ; Claude ne pourra pas nécessairement l'ouvrir sans autorisation. Ne pas demander de mot de passe ni de jeton ; signaler les accès manquants. Se référer au cahier des charges et aux décisions UX ci-dessous. Le code réel peut être partagé ultérieurement via un dépôt privé autorisé.

## Décisions à préserver
- Priorité : carte invité simple, catalogue personnel et consultation. Dégustations organisées secondaires.
- Trois menus invités : La carte, Me conseiller, Mes découvertes ; quatre menus admin : Collection, Achats, Dégustations, Plus. Pas de bouton admin chez les invités. Connexion admin réellement sécurisée, pas de simple paramètre URL. Bouton Vue invités côté admin.
- Identité : L’Entre-Temps — L’harmonie des sens. Charte hybride anthracite, cuivre, ambre et touches violettes ; photos harmonisées réalistes. Logo centré au repos sur mobile ; mouvement progressif vers le coin supérieur gauche et bandeau opaque fixe au scroll. Aucun visuel de bouteille ou pressoir dans le bandeau titre « La carte des spiritueux ».
- Carte galerie/liste, recherche instantanée (nom, mots-clés, goûts), catégorie visible, filtres supplémentaires repliés. Me conseiller : type de spiritueux visible immédiatement, trois échelles principales et préférences avancées repliées ; résultat automatique.
- Fiche : photo et identité, signature, nez/bouche/finale ouverts, histoire/anecdote vérifiable si pertinente, profil gustatif. Swipe précédent/suivant dans le contexte de la recherche, alternatives accessibles. Section d'avis au fond, pas de bouton en tête.
- Comparateur de 2 à 4 bouteilles, accessible depuis carte, collection ou fiche, ajout/retrait/remplacement, tableau aligné, défilement horizontal mobile, filtre différences, retour sans perte de contexte.
- Statuts Disponible et Terminée uniquement. Pas de quantité, niveau, emplacement physique. Exclusions locales par dégustation.
- Ajout photo : reconnaître la référence exacte et son édition, préremplir sur sources, harmoniser la photo sans altérer étiquette ni bouteille, présenter le brouillon, puis validation par Lionel. Ajout manuel et en série, contrôle qualité automatique.
- Notes et commentaires de Lionel : deux réglages globaux indépendants, masqués par défaut et aucun réglage par bouteille. Les évaluations externes documentées demeurent distinctes des avis personnels.
- Les invités consultent sans compte obligatoire ; ils peuvent facultativement noter/commenter et retrouver leurs données plus tard. Seuls l'auteur et Lionel y accèdent.
- Profil de Lionel évolutif, basé sur évaluations, commentaires, favoris et bouteilles appréciées (archives incluses), préférences explicites et corrections. Recommandations d'achat externes par recherche IA réelle, selon le profil et les critères ponctuels, avec catégorie, budget facultatif, affinité, redondance, intérêt pour la collection, réserves. Pour chaque résultat : prix indicatif total livré en Suisse en CHF, format, marchand livrant en Suisse, disponibilité, lien et date ; ne pas inventer de prix. Si frais/taxes non connus, préciser ce qui manque. Analyse critique d'une offre par photo, lien, nom ou lot ; aucun achat automatique.
- Dégustations : nombre, critères, goûts des participants, échelles, niveau d'exigence propre à la dégustation, exclusions, parcours modifiable, historique. Ne pas forcer une sélection si données insuffisantes.

## Livrables attendus avant tout développement
1. **Analyse du cahier des charges :** tableau des exigences par lot et écran, contradictions/questions bloquantes, proposition de valeurs par défaut justifiées. Distinguer impératif, complémentaire et optionnel.
2. **Architecture recommandée et alternatives :** PWA responsive envisagée, hébergement Infomaniak à vérifier sur l'offre réelle (runtime, base SQL, stockage, tâches, SMTP, limites). Définir les dépendances, coûts récurrents, maintenabilité ; ne pas présumer de service acheté, compte ou API. Proposer une solution simple pour une collection de 80 références.
3. **Modèle de données :** diagramme relationnel, clés, migrations, séparation catalogue/données privées, images originales et harmonisées, exigences de sources, évaluations, invités, favoris, événements, exclusions, envies et historique. Définir droits par endpoint, média et export.
4. **Stratégie IA :** reconnaissance photo, confiance, récupération de sources, présélection/brouillon et validation, normalisation photo par segmentation/composition, audit qualité, recommandations et acquisition avec prix documentés. Comparer prestataires, accès web, formats structurés, coût en CHF pour 80 ajouts initiaux, 1 ajout, 1 harmonisation, 1 conseil, 1 recherche d'acquisition ; coûts fixes/mensuels selon scénarios d'usage et limites configurables. Ne pas inventer de tarifs ni présumer d'accès. Sources et dates des estimations. Fonctionnement de base lorsque IA indisponible.
5. **Sécurité et confidentialité :** auth admin, lien carte révocable (code éventuel à décider), identification invité facultative par lien e-mail à expiration, isolation invités, projection publique filtrée côté serveur (pas simplement CSS). Protection sessions, CSRF/XSS/injection, téléversements, URL/SSRF, secrets hors dépôt, journalisation minimale, sauvegarde et restauration. La maquette statique ne constitue pas un socle de sécurité et ne doit pas être publiée avec des données réelles.
6. **Plan de réalisation et recette :** lots, jalons, critères d'acceptation et tests unitaires/intégration/E2E, environnement TEST séparé, rollback; tests réels Android Chrome et iOS Safari. Définir les tests pour 80 références, filtres/synonymes/négations, 2–4 colonnes, visibilité des avis, restauration d'archives, accès direct aux ressources, données privées, IA indisponible, prix livré non vérifiable et sauvegarde/restauration. Distinguer résultats observés et tests restant à effectuer.
7. **Décisions à soumettre à Lionel :** questions concrètes, recommandation et compromis ; identifier uniquement celles qui bloquent réellement le démarrage. Hébergement/domaine, budget, prestataires IA, accès, échelle de notes si nécessaire.

## Modalités de collaboration
- Lionel valide l'architecture et les décisions ; ChatGPT assure référentiel fonctionnel, contrôle UX, revue indépendante et recette ; Claude propose puis implémente.
- Après validation, créer/désigner un GitHub privé ; travailler sur des branches et PR, une par lot, avec critères couverts, tests et captures, pas de fusion automatique ni de déploiement PROD sans validation.
- Écrire la proposition de mission 0 dans un seul document Markdown, clair et transmissible à ChatGPT. Indiquer les hypothèses et les points nécessitant une vérification. Aucun code de production ni création de services dans cette mission.

## État des vérifications
La maquette hybride actuelle est un prototype local côté navigateur avec données fictives. Vérifications ciblées sur ordinateur et cadre mobile : catégorie visible dans Me conseiller, sélection et comparaison de quatre références, visibilité indépendante des avis, accès distincts, bandeau compact et logo fixe, champs de recherche et prix livré. Les prix restent non vérifiés et le moteur IA non connecté. La recette historique V17 (26/29 assertions) ne vaut PAS recette complète de la version actuelle. Refaire une recette complète à chaque lot, couvrir notamment taxonomie de synonymes, négations coordonnées et absence réelle de données privées dans le client invité. Aucun audit de sécurité/production ni validation sur iPhone réel n'est établi.
