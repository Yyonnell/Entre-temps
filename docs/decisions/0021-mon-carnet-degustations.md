# 0021 — Mon carnet : dégustations et favoris (lot 3c)

Statut : proposé (PR du lot 3c, sur la base du lot 3b, décision 0020). Référence : CDC v0.16 §3.2 et §5.

## Décision

1. **Dégustation datée** (`guest_tastings`) : date locale Europe/Zurich (modifiable, jamais dans le futur), appréciation
   facultative en 5 niveaux (« Pas mon goût » … « Coup de cœur »), saveurs ressenties facultatives (familles
   aromatiques de la carte), commentaire libre (2000 caractères). Chaque dégustation est distincte : un nouvel avis
   sur la même référence ne remplace pas l'ancien, une modification ne crée pas de nouvelle dégustation.
2. **Pas de doublon involontaire** : chaque saisie porte une clé d'appareil (`client_key`, UUID) unique par invité ;
   une soumission répétée rend la dégustation déjà créée.
3. **Favoris** (`guest_favorites`) : ajout seulement sur une référence à la carte ; retrait toujours possible.
4. **Références qui quittent la carte** : les souvenirs restent, avec le nom conservé et la mention « Terminée » ou
   « Plus à la carte ». L'identifiant de la référence n'est alors plus transmis (aucun accès à une fiche hors carte).
   Aucune nouvelle dégustation ni favori sur une référence hors carte.
5. **Isolation** : toutes les routes `api/card/moi/carnet/*` exigent la session de carte, l'identité invitée et
   l'activation (`GUEST_NOTEBOOK`). Une dégustation d'un autre invité répond 404 comme un identifiant inexistant.
   Côté appareil, les données affichées sont rattachées à un repère opaque de l'invité : un second invité sur le
   même appareil ne voit jamais le carnet précédent. Rien n'est stocké sur l'appareil.
6. **Identification au moment d'enregistrer** : sur la fiche, « J'ai dégusté » et le favori sont proposés à tous ;
   l'identification n'est demandée qu'à l'enregistrement. La saisie est conservée en mémoire pendant ce temps
   (lien ouvert dans un autre onglet du même navigateur, puis « Enregistrer maintenant »).
7. **Carnet** : chronologie par date (récente d'abord), photo, nom, appréciation ou « Dégusté · Sans évaluation »,
   commentaire, saveurs ; recherche par nom ; filtre « Toutes / Coups de cœur » (note 5 ou favori) ; compléter,
   modifier, supprimer ; liste des favoris. Aucun compteur, volume ni classement.
8. **Export et suppression** : « Télécharger mon carnet (JSON) » ; l'effacement de l'identité (0020) supprime aussi
   dégustations et favoris.
9. **Sauvegarde** : `guest_tastings` et `guest_favorites` sont exportés (le carnet survit d'une année à l'autre) ;
   écritures sérialisées avec la restauration (`serialize.writes`).

## Hors de cette tranche

- Vue de Lionel « Plus › Avis invités » (historiques filtrables par bouteille, invité et date) : tranche suivante.
- Dégustations organisées (P2) et profil invité dans « Me conseiller » (3d).
- Photo des références hors carte dans le carnet.
