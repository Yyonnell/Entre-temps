# 0069 — Dégustation en direct, bouteille en cours et bilan

Date : 28.12.2026. Mandat : issue 26, commentaire 8162655392, points 5 à 7. Complète 0038, 0062, 0067 et 0068.

## Étape en cours
- L'hôte choisit le verre présenté (`current_at` sur la bouteille : l'étape la suit si l'ordre change). Démarrer présente le premier verre. Changer d'étape ne dévoile rien et ne ferme aucun verre.
- Écrans relus toutes les 6 secondes, page visible seulement, et au retour au premier plan. Aucun service ajouté. Une lecture partie avant un geste n'écrase pas son résultat.
- L'écran invité suit l'hôte. Si un avis est commencé, il reste en place avec « En ce moment : verre n · Y aller ». Un avis jamais enregistré avant la fin reste affiché, à recopier dans le carnet.
- L'écran et l'étape suivent le repère du verre, jamais son numéro : un ordre changé pendant une saisie laisse le même verre ouvert. L'avis et l'ajout au carnet portent ce repère : visant un ancien ordre, ils sont refusés plutôt qu'attribués à une autre bouteille.
- « Plus tard » replie le verre, sans rien écrire. Rouverte sans compte, l'app revient à la seule dégustation en cours de l'appareil.

## Bouteille en cours
- `TastingSheet` : extrait explicite de `PublicBottleResource`, sans avis des hôtes, notes externes, sources ni identifiant. Envoyé pour les seuls verres dévoilés d'une bouteille encore sur la carte ; toujours pour l'hôte.
- Verre masqué : numéro et état seulement. Ni nom, photo, fiche ou adresse d'image dans les réponses, la page ou le stockage.
- Photos sans accès à la carte : la route des médias accepte aussi un participant admis, pour les verres dévoilés d'une dégustation dont l'accès est ouvert. Masquer de nouveau ou couper l'accès la referme aussitôt. L'identifiant d'une image reste sans valeur seul.

## Résultats et bilan
- `results_shown` : sans choix de l'hôte, résultats montrés aux invités à la fin, comme avant ; il peut les montrer plus tôt ou les retirer.
- Pendant la soirée, un invité ne voit les résultats d'un verre qu'après son propre avis (« pas goûté » n'en est pas un), et une moyenne qu'à partir de trois avis (seuil déjà retenu pour les statistiques).
- Bilan : classement par moyenne, coups de cœur, arômes perçus par le groupe à partir de trois intensités, écarts avec le groupe d'un niveau au moins. Une bouteille sans note garde ses arômes. Avis sans note, « pas goûté » et « sans avis » sont comptés à part, jamais comme une note. Ni nom, ni commentaire chez les invités.
- L'hôte ne voit que des nombres de réponses, jamais qui manque.

Hors lot : mode présentation TV. Migration additive.

> 31.12.2026 (décision 0095) : le seuil de trois notes s'applique aussi au bilan de fin, pour la moyenne et les coups de cœur du groupe montrés aux invités.
