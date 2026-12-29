# 0067 — Historique des dégustations organisées et échelles aromatiques communes

Statut : proposée (mandat du 28.12, issue 26, commentaire 8162655392, points 2 et 3). Complète 0021, 0038, 0056, 0061 et 0062. **Modifiée par 0076** : le carnet se remplit dès le début, et un verre jamais servi reste « prévu ».

## Une participation devient un souvenir

- À la fin d'une dégustation, chaque verre entre dans le carnet des participants identifiés **venus pendant la soirée** (`present_at`), avec leur avis s'ils en ont donné un, sinon « À évaluer ». Une invitation jamais ouverte, un accès coupé ou un verre marqué « Pas goûté » ne crée rien.
- Une seule fois par personne (`noted_at`) : un souvenir supprimé ne revient pas. Un accès rétabli après la fin complète le carnet à ce moment-là.
- Ces entrées sont **privées**. La case « Montrer à mes hôtes » du carnet est le seul geste qui les partage, y compris après « Ajouter à mon carnet ». Rattacher une entrée déjà montrée n'ajoute rien à ce que voient les hôtes, et le titre de la soirée ne leur est jamais montré avec un nom. Pendant la soirée, les hôtes ne voient que des résultats groupés, sans nom.
- Sans compte, rien n'entre dans un carnet sans demande. « Enregistrer cette dégustation » copie désormais aussi les verres servis sans avis.
- Titre de la soirée figé sur l'entrée ; date dégustée et date de l'avis (`reviewed_at`) distinctes. Aucune évaluation n'est obligatoire.

## Même dégustation, une autre, ou la même à compléter

- Même soirée, même verre : une seule entrée (`event_glass`, unique par invité). Un avis modifié pendant la soirée la met à jour, sans toucher à ce que l'invité a réécrit dans son carnet.
- « J'ai dégusté » du même jour sur la même bouteille est repris par la soirée. Deux soirées distinctes ne sont jamais fusionnées, même le même jour.
- « J'ai dégusté » alors qu'une seule entrée du jour attend un avis : c'est elle qui est complétée. S'il y en a plusieurs, rien n'est deviné. Un autre jour crée une nouvelle dégustation.
- Sur la fiche : « Évaluer · soirée ou date » complète l'entrée d'origine, « Autre dégustation » en crée une nouvelle, jamais reprise ensuite par une soirée du même jour (`separate`).

## Échelles aromatiques

- Mêmes axes et même échelle que les fiches (0 absent à 5 intense) pour les invités, avec ou sans compte, et pour les hôtes. Champ `perceptions`, additif, sur les cinq tables d'appréciations.
- Saisie facultative et repliée. Un axe non renseigné n'est pas enregistré ; il n'est jamais lu comme zéro.
- L'intensité dit ce qui est **perçu**, l'appréciation ce qui est **aimé**. Saveurs relevées, évaluations historiques, détail sur 20 et qualité-prix des hôtes sont conservés.
- Profil de l'invité : dans une bouteille qu'il a jugée, le niveau retenu est celui qu'il a perçu, sinon celui de la fiche. Une intensité sans avis ne crée aucune préférence. « Tu perçois plus que nos fiches » est une sensibilité, affichée à part (deux bouteilles au moins).
- Profil des hôtes : la sensibilité est affichée, sans entrer dans les conseils ni dans une demande à l'IA. Rien des invités n'est envoyé à Gemini ; les verrous de 0065 sont inchangés.
- Jamais sur la carte : `PublicBottleResource` est inchangé.
