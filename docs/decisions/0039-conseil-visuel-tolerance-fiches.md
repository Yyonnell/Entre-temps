# 0039 — « Me conseiller » visuel, tolérance élargie, détails techniques visibles (lot 7a)

Date : 27.12.2026. Source : mandat groupé du 27.12 (issue 26, commentaire 8107301507), confirmé par Lionel (« ok », 27.12 00h23).

## Décisions

1. **Préférences aromatiques** : tous les axes sont visibles d'office ; « Plus d’arômes » est supprimé. Chaque axe est un groupe de boutons radio natifs (`role="radiogroup"`) présenté en cinq pastilles et un choix « Peu importe » (sans préférence, par défaut). Les cinq niveaux et l'état sans préférence sont conservés, ainsi que le clavier (flèches) et les lecteurs d'écran (nom de l'axe et niveau choisi). Il y a une colonne sur smartphone, et deux dès que la place le permet.
2. **Tolérance élargie** : le classement par proximité ne change pas (`MIN_SCORE`, `MAX_RESULTS`). Une liste distincte « Proches aussi de ton envie » (au plus `NEARBY_MAX` = 3) apparaît en complément, derrière les meilleures correspondances. Elle contient les références qui sont à un niveau près au plus sur **chaque** envie d'axe exprimée, par exemple fruité 3 pour une envie à 2. Il faut qu'aucune donnée ne soit inconnue (axe ou notion du texte) et que le texte libre corresponde. Une inconnue n'est donc jamais prise pour une correspondance. Il n'y a aucun voisin sans envie d'axe. Le compromis est dit « un peu plus/moins marqué que souhaité ».
3. Le pied de page « Des idées, sans obligation… » est supprimé.
4. **Fiches** : les détails techniques sont visibles d'emblée, dans une grille compacte. Cela annule le repli du mandat du 26.12. Les sources restent repliées.

## Tests
Vitest « tolérance élargie » (axe isolé, plusieurs axes, inconnue, mot non correspondant) ; e2e conseiller (tous les axes, pastilles, réinitialisation, aucun appel réseau hors état de pause) et carte-fiche (détails visibles).
