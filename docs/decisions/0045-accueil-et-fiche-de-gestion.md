# 0045 — Accueil en quatre tuiles et fiche de gestion recentrée (ergonomie, 27.12)

Date : 27.12.2026. Statut : proposé (revue ChatGPT). Référence : CDC v0.20 §8, mandat ergonomie (issue 26, commentaire 8121999109).

- Accueil : quatre grandes tuiles (Collection, Ajouter une bouteille, Mes dégustations, Mon sommelier), puis six liens compacts dans l'ordre validé. Les fonctions techniques restent dans Paramètres. La recherche rapide est conservée.
- Les blocs « dernières fiches consultées » et « dernières dégustations » sont retirés de l'accueil. La liste d'identifiants que le lot 8a gardait dans le navigateur (`et.gestion.recent`) n'est plus écrite, et elle est effacée au chargement de la gestion. Le point du navigateur partagé entre deux hôtes est ainsi réglé.
- Fiche de gestion :
  - sous l'identification et le descriptif : Évaluer, Modifier, puis une seule action de statut (Marquer terminée / Remettre disponible), avec les mêmes appels serveur qu'avant (annulation de l'archivage conservée) ;
  - favori : bouton cœur près du nom (`aria-pressed`) ; plus de case « Favori » ni de liste « Racheter ? » dans la partie privée. L'intention de rachat se saisit dans Évaluer (une seule valeur par hôte, inchangée côté serveur), et la synthèse « En bref » la reprend ;
  - les notes générales et le prix marché sont dans un bloc replié, distinct des impressions datées ; le contrôle qualité passe en bas, avant la suppression définitive.
- Saisie : quitter le formulaire avec des modifications non enregistrées (champs ou photo choisie) affiche une confirmation dans le formulaire, sans boîte de dialogue du navigateur. Le navigateur prévient aussi en cas de fermeture de l'onglet. Après « Modifier » depuis une fiche, la fiche est rouverte.
- Collection : onglet, recherche et position de défilement sont gardés dans `sessionStorage` (onglet du navigateur courant, effacés à sa fermeture). Ils ne contiennent ni nom ni donnée privée.
- Aucun changement serveur, d'autorisation ou de schéma.
