# 0065 — API Gemini utilisable sur TEST

Statut : proposée (mandat du 28.12, issue 26 ; accord de Lionel pour TEST seulement). Complète 0046, 0050 à 0053 et 0063. La livraison du code n'active rien : sans clé sur l'hébergement et sans réglage de l'hôte, aucun appel ne part.

## Où et quand

- Environnements permis figés dans le code (`gemini_environments = ['test']`). PRODUCTION reste refusée, clé présente ou non ; l'ouvrir exige une PR et un nouvel accord.
- Clé lue par le serveur seulement (`AI_GEMINI_API_KEY`), envoyée en en-tête, jamais dans une adresse, un journal ou une réponse. Compte prépayé, sans recharge automatique.
- Arrêt immédiat : décocher « Activer la saisie assistée », ou choisir le moteur simulé. Les écrans gardent alors leurs réponses locales.

## Dépense bornée avant l'appel

- Plafond mensuel absolu de CHF 5, figé (`monthly_ceiling_chf`) : le réglage de l'écran ne peut que l'abaisser. S'y ajoutent le plafond par demande (0 par défaut, donc fermé), le plafond facultatif par usage et le nombre de demandes par jour.
- Chaque appel réserve d'abord sa **borne haute**, sous le verrou des écritures ; un appel dont la borne dépasserait un plafond ne part pas. Le verrou est rendu avant l'appel, qui ne bloque personne.
- Borne démontrable : chaque appel réserve les **limites absolues du modèle** (1 048 576 jetons d'entrée et 65 536 de sortie, image et réflexion comprises), quel que soit l'envoi réel. Aucun décompte estimé n'entre dans le calcul.
- Conversion : tarif du modèle figé, change jamais sous 1 CHF par USD, marge d'au moins 20 % (25 % par défaut) pour taxes et frais de change. Soit **CHF 0.451 par appel, donc 11 appels par mois** au plafond, pour un coût mesuré bien plus faible. La réservation n'étant jamais abaissée sans facture (0028), ce nombre est le prix de la garantie.
- La taille du texte reste limitée (20 000 octets en file, 60 000 en direct) pour éviter un envoi anormal ; la borne n'en dépend pas. Aucun réessai automatique.
- **Portée** : le plafond couvre les appels de cette application. Il suppose un projet et une clé Google dédiés à TEST, sans aucun autre consommateur, que le registre ne pourrait pas compter.
- Refus certain : réservation libérée. Issue inconnue : réservation gardée, aucun nouvel essai. Si un coût mesuré dépassait malgré tout sa borne, le calcul serait contredit : registre relevé, **IA coupée aussitôt** et événement journalisé.
- Le prépaiement Google n'est pas la garantie : sa facturation a environ dix minutes de retard et permet des dépassements. Il ne fait que s'ajouter à la borne de l'application, comme l'absence de recharge automatique.

## Recette et données

- Le moteur réel ne reçoit rien hors d'une **recette ouverte** (`TrialScope`) : fermée par défaut, ouverte par un hôte (confirmation récente, accord explicite pour l'envoi de ses données utiles), refermée seule après 4 heures ou d'un geste, sans confirmation. Gardée en cache : absente des sauvegardes.
- Elle ne vaut que pour **les demandes de l'hôte qui l'a ouverte**. « Demander au sommelier » s'essaie depuis la carte, dans son navigateur ; un invité ordinaire et l'autre hôte reçoivent la réponse locale.
- **Arbitrage du 28.12** (PR 85) : les données de cet hôte ne sont pas limitées à des données fictives. Cela ne vaut pas pour les invités : identité, carnets, avis et goûts ne partent jamais, **même en moyenne**. Le parcours par IA n'en tient pas compte ; le parcours local, si.
- Limite : un texte libre saisi par l'hôte (thème, envie) peut contenir ce qu'il y écrit ; adresses, numéros et liens en sont retirés, pas les prénoms.

## Usages

| Usage | Transmis | Garde-fous sur la réponse |
|---|---|---|
| Lecture d'étiquette | photo réencodée, fiche en liste blanche | relecture champ par champ |
| Compléter, améliorer | fiche en liste blanche, champs vides demandés | champs vides seulement, estimations sans source, relecture |
| Demander au sommelier | envie nettoyée, fiches visibles, exclusions déjà retirées, repères temporaires | références de la carte seulement, pause à l'aveugle revérifiée après l'appel |
| Avis sur une envie | nom, prix vu, critères, verdict et dimensions de l'analyse locale, sans les points qui citent des notes sur 100 ou des intentions de rachat | affiché puis oublié ; ni achat ni prix ajouté |
| Composer un parcours | thème, références disponibles | progression revérifiée, sinon parcours local ; l'hôte applique lui-même |
| Lecture du profil | tendances résumées de l'hôte connecté | affichée puis oubliée ; aucun appel si trop peu de données |

Toute réponse est traitée comme une donnée non fiable : texte brut, sans lien ni balise, longueur bornée.

## Suspendu : recherche sur le web

« Vérifier » et la recherche de prix ont besoin de la recherche Google. Le nombre de recherches facturées par appel n'est pas borné par la requête : le plafond ne peut donc pas être garanti. Ces deux appels restent refusés ; arbitrage à demander à Lionel. L'ajout manuel de prix sourcés demeure.

## Conditions vérifiées

Tarifs, facturation, conditions et confidentialité relevés dans la documentation officielle (ai.google.dev, pages pricing, billing, terms, deprecations) : `gemini-3.1-flash-lite` à 0,25 et 1,50 USD par million de jetons, réflexion comprise ; en Suisse, service payant obligatoire, contenus payants non utilisés pour l'entraînement, conservation limitée pour la lutte contre les abus. À relire le jour de l'activation.
