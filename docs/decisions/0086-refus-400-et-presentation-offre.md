# 0086 – Refus HTTP 400 de Gemini, prix introuvables et présentation d'une offre

Date : 31.12.2026. Mandat : issue 26, commentaires 8234502686 et 8234872864 (retour de recette de Lionel sur 8ae6d31).

## Constat

- La recherche d'une offre était refusée par Gemini (`400 INVALID_ARGUMENT`). Les autres demandes du même moteur, avec le même modèle
  et les mêmes réglages, passaient. Seule différence : une structure de réponse très contrainte (huit tableaux d'objets, listes de
  choix allant jusqu'à 120 mots-clés, longueurs imposées). La documentation de Google dit qu'un schéma trop grand ou trop
  contraint peut être refusé, sans donner de seuil. **Cause probable, pas prouvée** : aucun appel réel n'a été fait ; le journal du
  serveur donnera maintenant l'explication du fournisseur.
- Des titres de boutique ordinaires (« 16 Years Old », « Aged », « 16 Jahre », « Geschenkbox », « Islay ») comptaient comme des
  mots étrangers, donc comme une autre édition : leurs prix étaient écartés.
- Une page de rubrique pouvait prendre la place de la fiche produit du même marchand.

## Décisions

1. La structure demandée ne contient plus ni liste de choix ni longueur. Les choix admis sont dits dans les consignes et, comme
   avant, chaque valeur est contrôlée par le serveur.
2. Sur un refus 400, la même demande repart **une** fois sans structure imposée. Un 400 n'est pas facturé et la réservation reste
   unique ; tout autre échec n'est jamais renvoyé. Le détail du fournisseur va au journal, sans clé ni texte cité ; l'écran dit qu'il y
   a eu refus, en clair.
3. Le type et le degré que toutes les pages lues disent sont relevés sans IA. Ils restent acquis si le moteur refuse.
4. Type inconnu : aucune comparaison avec les bouteilles de l'hôte n'entre dans l'avis, et le verdict reste réservé.
5. Prix : une seconde recherche, autrement formulée, seulement si la première ne donne aucun prix comparable (une recherche
   Tavily de plus, dans le même quota gratuit). Les contrôles de la décision 0085 restent : même nom, même degré, pas de lot, ni
   d'occasion, ni de conditions contradictoires. Une provenance ajoutée au nom n'est admise qu'à degré connu et égal. Le nombre de
   pages écartées et leurs motifs sont dits.
6. Présentation validée par Lionel : carte d'identité, recommandation (goût et prix distincts), prix en trois colonnes, échelles
   (rond doré pour l'hôte, losange ivoire pour la bouteille ; inconnu n'est jamais zéro), bouteilles proches du même type, puis deux
   volets. Seule une photo de la collection de l'hôte est montrée, sinon un visuel neutre.
