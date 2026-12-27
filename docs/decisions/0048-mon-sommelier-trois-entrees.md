# 0048 — Mon sommelier en trois entrées, retours sur le profil, suggestion locale

Date : 27.12.2026. Statut : proposé, en revue ChatGPT. Mandat ergonomie du 27.12 (issue 26, commentaire 8121999109), volet « Mon sommelier ».

## Décision

1. **Trois entrées visuelles** à `/gestion/sommelier` (et `/gestion/conseils`, ancien lien) : Mes goûts (`/gestion/sommelier/gouts`), Conseils d'achat (`…/conseils`), Ma liste d'envies (`…/envies`). Les adresses sont servies par la page de gestion (administrateur avec TOTP confirmé) ; une autre entrée répond 404.
2. **Mes goûts** : choix du profil global, d'une catégorie ou d'une sous-catégorie (inchangé), puis une synthèse lisible « Vous appréciez / Vous appréciez moins », bâtie seulement sur les tendances déjà établies par `TasteProfile` (axe plutôt marqué ou plutôt discret, famille appréciée ou moins appréciée, impression répétée). Le détail (références, axes, dimensions de catégorie, évolution) reste accessible, replié. Les chiffres quantitatifs restent dans Statistiques.
3. **Retour « juste / à corriger »** : table additive `taste_feedback` (hôte, profil, conclusion, énoncé affiché, verdict, commentaire facultatif). L'hôte est résolu côté serveur (`CurrentHost`) ; un hôte ne voit ni ne modifie les retours d'un autre. Un second clic retire le retour. Aucune évaluation n'est modifiée ni réinterprétée. La table est exportée et restaurée (vidée si l'archive est antérieure). Le futur moteur (9C) les lira avec prudence ; rien ne les utilise encore.
4. **Conseils d'achat, deux parcours** :
   - « Analyser une offre » : l'analyse locale existante (nom, catégorie, profil, prix vu), puis « Garder dans ma liste d'envies ». La lecture d'une photo ou d'une page web relève du moteur IA, non activé : c'est dit, sans bouton factice.
   - « Demander une suggestion » (`POST /gestion/api/conseils/suggestion`, 30/min) : texte libre, catégorie, budget. La réponse donne des pistes locales tirées du profil (à rechercher, plutôt à éviter), trois repères parmi les bouteilles appréciées et les envies notées qui correspondent (catégorie, budget). **Aucune bouteille extérieure, aucune offre ni aucun prix n'est inventé** ; des références précises demanderont le moteur IA (9E).
5. **Ma liste d'envies** : la liste existante (lot 4b), sur son propre écran, analyse datée consultable et refaisable.

## Tests

`SommelierEntriesTest` (retours par auteur, validation stricte, accès, suggestion filtrée et locale, export), e2e `conseils-achat.spec.ts` (trois entrées, deux parcours, Mes goûts et retours, suggestion sans appel externe).
