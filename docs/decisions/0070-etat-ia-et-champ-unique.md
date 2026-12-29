# 0070 — État de l'IA lisible, un seul champ « Ton envie », pas d'appel répété

Statut : proposée (mandats du 29.12, issue 26, commentaires 8168967187, 8169437175 et 8169501773). Complète 0051 et 0065 ; aucun plafond, verrou ni périmètre d'envoi ne change.

## Un état unique

- `LiveState` dit au même endroit si le moteur réel peut répondre à la personne connectée, sinon le **premier obstacle** : IA coupée, moteur simulé, verrou ou clé absente, recette fermée ou ouverte par l'autre hôte, plafond, nombre du jour. Aucun appel, aucun secret.
- Constat corrigé : avec un plafond par demande de 0 CHF (valeur de départ), « Composer avec l'IA » s'affichait alors qu'aucun appel ne pouvait partir. Les boutons d'IA n'apparaissent plus que si un appel est possible ; sinon une ligne discrète dit pourquoi et mène à Paramètres › IA.
- L'état est relu après chaque demande et au retour sur la page, la recette se refermant seule. Il est revérifié sous le verrou des écritures avant toute réservation.
- Un refus du moteur porte son code (« refus HTTP 400 »), jamais le contenu envoyé. Un invité ne voit jamais ces motifs.

## Coûts

- Paramètres › IA distingue le montant **réservé** (seul compté pour le plafond) et le coût **mesuré** par les jetons, indicatif. Le mesuré n'abaisse jamais le réservé (0028 et 0065 inchangées).
- « Derniers appels » : date, usage, issue, réservé, mesuré. Ni nom, ni texte, ni identité. Écriture `mesure` à montant nul dans le registre, colonne `measured_chf` (migration additive).

## Pas d'appel répété

- Une réponse **validée** par le serveur (avis sur une envie, parcours, lecture du profil) resservira quatre heures pour des données identiques, avec la mention « aucun nouvel appel ».
- Le repère couvre le compte, l'usage, le modèle, les consignes et toutes les données envoyées : un changement de note, de fiche, de profil, de prix ou de version donne un autre repère. Contenu chiffré en cache, absent des sauvegardes. Les droits sont revérifiés avant toute reprise ; la recette refermée, rien n'est resservi.
- Exclu : le texte libre de « Ton envie », jamais conservé. L'écran évite seulement de renvoyer une envie inchangée.

## Me conseiller

- Un seul champ, « Ton envie ». Il nourrit les suggestions locales sans aucun appel ; « Demander au sommelier IA » envoie ce même texte, sur ce geste seulement, avec le type choisi. Une réponse disparaît dès que l'envie change.
- Le bouton n'existe que si le moteur réel peut répondre à cette personne : aujourd'hui, l'hôte qui a ouvert une recette. Un invité garde les suggestions locales. L'ancienne réponse simulée n'est plus proposée à l'écran.
- Textes d'aide retirés à la demande ; le nettoyage côté serveur (adresses, numéros, liens) reste.
