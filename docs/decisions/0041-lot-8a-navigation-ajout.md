# 0041 — Lot 8a : barre mobile, accueil rapide, formulaire Ajouter

- **Date** : 27.12.2026
- **Statut** : accepté. Il s'agit du mandat ChatGPT du 27.12 (issue 26, commentaire 8117596298), confirmé par Lionel. Le 27.12 à 11h19, Lionel a donné son « ok » pour la publication par défaut à la création.

## Décisions
1. **Navigation sur smartphone** (PR 63) :
   - une barre fixe en bas : Accueil, Collection, Dégustations, Sommelier, Plus ;
   - « Plus » mène aux Paramètres et à la déconnexion ;
   - le menu de l'ordinateur ne change pas ;
   - la barre s'efface pendant une saisie ou sous un panneau, puis revient avec un délai de 0,3 s.
2. **Accueil** :
   - recherche rapide, dernières fiches consultées et dernières dégustations personnelles ;
   - seuls des identifiants de fiches sont gardés dans le navigateur, et les noms sont relus par l'API.
3. **Collection** : les raccourcis Contrôle qualité, Statistiques et Ajouter sont retirés ; ils restent accessibles par les tuiles. Les comptes invités sont regroupés dans Paramètres.
4. **Formulaire Ajouter** :
   - photo (avec aperçu local) et identification en tête : nom, catégorie et sous-catégorie, marque, distillerie, expression, pays, région, degré, âge et mention ;
   - sections repliables : description, nez/bouche/finale, signature et profil, histoire, détails techniques, sources et fiabilité ;
   - chaque champ n'apparaît qu'une fois.
5. **Dérivations sûres** :
   - le code pays est déduit d'un nom connu, sans ambiguïté ; un nom inconnu ne change rien, et une saisie manuelle prime ;
   - « 12 ans » et 12 sont reliés ; une mention non numérique (XO, NAS, VSOP) n'est jamais remplacée ;
   - une contradiction est signalée, jamais corrigée d'office ;
   - une valeur de profil inconnue reste inconnue.
6. **Visibilité par défaut à la création seulement** :
   - le décochage reste possible avant l'enregistrement ;
   - la publication n'a lieu qu'après un enregistrement réussi, photo comprise : un échec de photo garde la fiche non publiée, comme avant ;
   - une fiche existante garde sa valeur, et rien ne la republie implicitement ;
   - les garde-fous de la carte restent inchangés : bouteille terminée, masquage pendant une dégustation à l'aveugle, histoire non validée, liste blanche.
   - Cette décision remplace celle du 20.12, « saisie rapide sans publication automatique ».
7. **Détourage local à l'ajout** :
   - il est facultatif, et le choix est mémorisé sur l'appareil ;
   - il est gratuit et ne fait aucun envoi de la photo vers un tiers (décision 0029) ;
   - il tourne après l'enregistrement sans bloquer la saisie ;
   - le résultat reste masqué aux invités jusqu'à sa validation dans la fiche, et le détourage manuel reste disponible.
8. Aucun bouton d'identification ou d'enrichissement assisté n'est ajouté tant que l'IA réelle est verrouillée : pas de fonction factice.

## Reporté
L'ordre des tuiles configurable n'a pas été fait : il n'était demandé que « si simple ».
