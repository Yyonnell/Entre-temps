# 0094 — Avis et profils des invités visibles des hôtes ; carnet et profil simplifiés

Date : 31.12.2026. Statut : accepté (issue 26 : 8250637625, 8250655580, 8250706423, 8250739576). Modifie 0056 et 0061 pour l'avenir seulement ; complète 0067, 0069, 0082 et 0089.

## Évaluations

- Toute nouvelle évaluation enregistrée par un invité est visible des hôtes, sans case à cocher. C'est dit juste avant d'enregistrer : « Ton évaluation sera visible par les hôtes, jamais par les autres invités. »
- Une bouteille gardée sans avis, un favori ou un verre prévu n'est pas une évaluation : l'entrée est privée jusqu'au premier avis, et le redevient si l'avis est effacé.
- Sans compte, l'évaluation part d'elle-même, sans nom, par le mécanisme de 0056. Un échec est dit, un nouvel essai ne crée pas de doublon, et l'invité peut modifier, supprimer ou retirer l'envoi. Avant un rattachement à un carnet, les envois en attente partent d'abord ; un envoi non confirmé (réseau, limite, accès expiré) laisse l'évaluation sur l'appareil avec sa preuve, le dit et se réessaie. Seul un refus définitif (bouteille retirée de la carte) la fait entrer au carnet, privée, et c'est dit aussi. Au rattachement, l'avis sans nom reprend le contenu du souvenir.
- La règle est appliquée par le serveur. Les pages actuelles disent qui verra l'avis et envoient `informed` ; sans lui, une première évaluation n'est jamais rendue visible. Une page d'avant la règle qui demande « privé » pour ce qui serait visible est refusée, avec l'invitation à recharger la page, sans rien enregistrer. Si elle demande de montrer une évaluation privée, elle est suivie : c'est un geste explicite de son auteur. « J'ai dégusté » saisi directement avec un avis sur une page ancienne garde la visibilité qu'il a toujours eue, sans case de confidentialité : cette compatibilité ne prouve pas que cette page l'avait annoncée.
- Dégustations organisées : les hôtes voient les avis donnés pendant la soirée sans nom, comme avant. Leur copie dans le carnet reste privée. Un verre resté sans avis, évalué ensuite dans le carnet, est une nouvelle évaluation, visible avec son auteur, sans le titre de la soirée (0067). Un même avis n'est jamais compté des deux façons.

## Rien de rétroactif

- Une évaluation privée le reste, même corrigée. Un avis envoyé sans nom reste sans nom. Un souvenir de l'appareil évalué avant cette règle ne part que si l'invité l'envoie.
- Aucune donnée existante n'est modifiée. Une reprise des anciens avis demanderait une décision de Lionel et l'accord de leurs auteurs.

## Profil gustatif

- La case de partage disparaît. Un profil actif est visible des hôtes ; le désactiver le retire et n'en laisse rien.
- `shared` reste en base : un profil actif gardé privé avant cette règle le demeure jusqu'à « Valider mon profil » ou une nouvelle activation. Corriger un goût ne le montre pas. Une page ancienne qui voudrait couper le partage, ou réactiver un profil en le disant privé, est refusée de la même façon ; sans `informed`, une réactivation reste privée.
- Les hôtes ne voient toujours, dans un profil, que ce que permettent les avis et favoris qui leur sont visibles.

## Présentation du profil

- Type de spiritueux, puis une synthèse tirée des seuls axes étayés (deux bouteilles appréciées au moins, ou une correction). Un axe aussi présent dans ce que l'invité aime moins est dit partagé. Moins de trois avis marqués : « Profil en construction ».
- La confiance est dite une fois. Radar, huit échelles compactes où l'inconnu n'est pas un zéro, puis « Tu apprécies » et « Tu apprécies moins ».
- Corrections et preuves sous « Ajuster mes préférences », désactivation sous « Paramètres ». « Me conseiller selon mes goûts » ouvre le conseil avec le profil et le type en cours, sans lancer l'IA.

## Accueil du carnet

- La tuile « Mes dégustations organisées » disparaît. À sa place : « Rejoindre une dégustation », ou « Reprendre ma dégustation » s'il y en a une d'active ; s'il y en a plusieurs, chacune a son bouton.
- Une soirée terminée se retrouve dans « Mes dégustations », avec son bilan, même sans bouteille au carnet et même sans compte. Elle n'est jamais ajoutée aux totaux, et une participation sans compte n'est toujours pas reliée au carnet.
