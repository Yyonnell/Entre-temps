# 0072 — Statistiques : vue d'ensemble, graphiques lisibles, montants sur une ligne

Statut : proposée (mandat du 29.12, issue 26, commentaire 8169179546). Complète 0027 et 0067. Toujours privé et en lecture seule.

- **Quatre onglets**, « Ma collection » ouvert par défaut : quatre chiffres clés (références disponibles, ma moyenne, mes favoris, dégustations d'invités), puis composition, évolution et détails. Ces chiffres sont ceux de l'hôte connecté, même si la vue couple est ouverte ailleurs.
- **Anneau par catégorie** : cinq parts nommées au plus, puis « Autres », dont le contenu est écrit. La légende porte les noms, les valeurs et les gestes ; l'anneau est masqué aux lecteurs d'écran. Il ne sert que là où chaque référence compte une fois : origine, âge et familles restent en barres.
- **Radar de goûts** : même calcul que « Mes goûts » du sommelier (références appréciées). Un axe n'est dessiné qu'à partir de trois références qui le décrivent, et le radar à partir de trois axes ; sinon l'écran dit ce qui manque. Absent en vue couple : un profil reste individuel.
- **Évolution** : douze derniers mois ou années. Aucun achat vaut 0 ; un achat sans prix est « inconnu » (hachures). Chaque valeur existe aussi en texte.
- **Invités et hôte** : les deux échelles (/5 et /100) côte à côte, sans conversion ; seuils inchangés. Aucune identité d'invité.
- **Montants** : un seul format partagé (`shared/money.ts`), espaces insécables et classe `.amount` sans retour à la ligne ; les colonnes s'empilent plutôt que de tronquer. Contrôlé à 320 px, sur téléphone et ordinateur. Il s'agit toujours du coût d'achat saisi, jamais d'une valeur de marché.
- Palette contrôlée sur le fond sombre (contraste, daltonisme), toujours doublée d'un texte.
- Écarté : filtre global par type ou période. Il changerait le sens des seuils et des moyennes d'un onglet à l'autre ; chaque barre ouvre déjà ses références.
