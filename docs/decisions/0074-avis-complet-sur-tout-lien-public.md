# 0074 — Avis complet d'un seul geste, sur un nom ou tout lien public

Statut : proposée (retours de Lionel du 29.12, issue 26, commentaires 8180816667, 8180837608 et 8180902180). Complète 0071.

## Erreur 500 à la lecture d'un lien

- Cause établie : `PublicFetch` passait une option de transport (`CURLOPT_PROTOCOLS`) que le client HTTP installé refuse. **Toute** lecture réelle d'un lien QoQa échouait donc en 500 ; les réponses fictives des essais ne passent pas par ce contrôle.
- Correction : option prévue par le client (`protocols`). Un essai soumet désormais les options réelles au vrai client, sans réseau.
- Une panne imprévue à la lecture d'un lien est journalisée sans l'adresse et devient un message ; l'écran passe à la saisie du nom. Aucun code HTTP brut n'est plus affiché dans ces écrans.
- Recette de l'IA fermée : l'écran le dit et l'analyse locale continue, sans appel.

## Lire un lien public

- Toute page en https d'un vrai nom de domaine, sur le geste de l'hôte et une page à la fois. QoQa reste lu par son interface publique.
- Chaque adresse, redirection comprise (trois au plus), repasse tous les contrôles : ni adresse IP, ni nom interne, ni port, ni identifiant ; toutes les IP résolues publiques, puis épinglées. Connexion directe par cURL, transport imposé, proxys de l'environnement écartés ; l'adresse réellement jointe est comparée à celles contrôlées, et la réponse est refusée sans cette preuve. Ni cookie, ni script, ni compte. 8 secondes et 3 Mo au plus par requête, dix lectures par minute.
- `robots.txt` est respecté, sur le chemin normalisé réellement demandé. Seule son absence confirmée (404 ou 410) vaut autorisation ; une redirection est suivie sous les mêmes contrôles ; toute autre réponse laisse les règles inconnues et la page n'est pas lue. Un refus, une vérification anti-robot ou une réponse inattendue arrêtent la lecture. Rien n'est contourné.
- Seules sont reprises les données que la page publie pour les moteurs (JSON-LD « Product », Open Graph), comme du texte non fiable. Prix en francs suisses unique, sinon inconnu.
- Page sans fiche produit, ou illisible : le titre ou le nom écrit dans l'adresse est **proposé à la confirmation**, jamais analysé d'office.

## Un seul geste, un seul appel

- « Analyser » lit, reconnaît, puis donne l'avis. L'IA est demandée une fois au plus, seulement si la bouteille n'est pas déjà décrite. Une seule bouteille de certitude forte est retenue et le dit ; sinon l'hôte choisit.
- La même réponse porte les caractéristiques, les qualités et les points de vigilance. Adéquation, complémentarité et recommandation restent calculées ici, à partir de ses évaluations. Source et certitude sont affichées ; une phrase qui cite un montant est retirée.
- Est ajoutée à l'envoi la présentation publique du vendeur (600 caractères au plus), si un lien a été lu.
- Le rapport qualité-prix reste « inconnu » sans relevés comparables : la recherche web demeure fermée (0065).

## Selon mes goûts, ou découvrir

- Deux choix visibles avant la demande. « Découvrir autre chose » part des types et familles peu présents dans la collection disponible, sans ceux que l'hôte apprécie moins ; il fonctionne sans aucune évaluation.
- Le choix entre dans le calcul local et dans la demande à l'IA, qui reçoit alors ces styles et leur nombre, jamais les noms des bouteilles. Demande, type et exclusions passent avant l'approche. Changer un critère efface la réponse affichée et n'appelle rien.
