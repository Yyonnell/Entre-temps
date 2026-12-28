# 0065 — API Gemini utilisable sur TEST

Statut : proposée (mandat du 28.12, issue 26 ; accord de Lionel pour TEST seulement). Complète 0046, 0050 à 0053 et 0063. La livraison du code n'active rien : sans clé sur l'hébergement et sans réglage de l'hôte, aucun appel ne part.

## Où et quand

- Environnements permis figés dans le code (`gemini_environments = ['test']`). PRODUCTION reste refusée, clé présente ou non ; l'ouvrir exige une PR et un nouvel accord.
- Clé lue par le serveur seulement (`AI_GEMINI_API_KEY`), envoyée en en-tête, jamais dans une adresse, un journal ou une réponse. Compte prépayé, sans recharge automatique.
- Arrêt immédiat : décocher « Activer la saisie assistée », ou choisir le moteur simulé. Les écrans gardent alors leurs réponses locales.

## Dépense bornée avant l'appel

- Plafond mensuel absolu de CHF 5, figé (`monthly_ceiling_chf`) : le réglage de l'écran ne peut que l'abaisser. S'y ajoutent le plafond par demande (0 par défaut, donc fermé), le plafond facultatif par usage et le nombre de demandes par jour.
- Chaque appel réserve d'abord sa **borne haute**, sous le verrou des écritures ; un appel dont la borne dépasserait un plafond ne part pas. Le verrou est rendu avant l'appel, qui ne bloque personne.
- Borne : un jeton d'entrée par octet envoyé (60 000 octets au plus), trois fois le plafond de sortie (des dépassements par la réflexion ont été signalés publiquement), tarif du modèle figé, change jamais sous 1, marge d'au moins 20 % pour taxes et change. Soit moins de CHF 0.03 par appel direct et CHF 0.02 par lecture d'étiquette.
- Refus certain : réservation libérée. Issue inconnue : réservation gardée, aucun nouvel essai. Coût mesuré supérieur : registre relevé. Aucune réservation n'est abaissée sans facture.
- Limite honnête : la facture fait foi. Le prépaiement sans recharge borne la perte côté fournisseur.

## Usages

| Usage | Transmis | Garde-fous sur la réponse |
|---|---|---|
| Lecture d'étiquette | photo réencodée, fiche en liste blanche | relecture champ par champ |
| Compléter, améliorer | fiche en liste blanche, champs vides demandés | champs vides seulement, estimations sans source, relecture |
| Demander au sommelier | envie nettoyée, fiches visibles, exclusions déjà retirées, repères temporaires | références de la carte seulement, pause à l'aveugle revérifiée après l'appel |
| Avis sur une envie | nom, prix vu, critères, verdict et dimensions de l'analyse locale, sans les points qui citent des notes ou des bouteilles | affiché puis oublié ; ni achat ni prix ajouté |
| Composer un parcours | thème, références disponibles, moyenne du groupe dès deux profils partagés | progression revérifiée, sinon parcours local ; l'hôte applique lui-même |
| Lecture du profil | tendances résumées de l'hôte connecté | affichée puis oubliée ; aucun appel si trop peu de données |

La moyenne d'un seul profil serait ce profil : elle n'est jamais transmise. Le texte de l'invité lui est annoncé comme lisible par une IA. Toute réponse est traitée comme une donnée non fiable : texte brut, sans lien ni balise, longueur bornée.

## Suspendu : recherche sur le web

« Vérifier » et la recherche de prix ont besoin de la recherche Google. Le nombre de recherches facturées par appel n'est pas borné par la requête : le plafond ne peut donc pas être garanti. Ces deux appels restent refusés ; arbitrage à demander à Lionel. L'ajout manuel de prix sourcés demeure.

## Conditions vérifiées

Tarifs, facturation, conditions et confidentialité relevés dans la documentation officielle (ai.google.dev, pages pricing, billing, terms, deprecations) : `gemini-3.1-flash-lite` à 0,25 et 1,50 USD par million de jetons, réflexion comprise ; en Suisse, service payant obligatoire, contenus payants non utilisés pour l'entraînement, conservation limitée pour la lutte contre les abus. À relire le jour de l'activation.
