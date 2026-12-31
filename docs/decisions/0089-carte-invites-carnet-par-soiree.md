# 0089 — Carte des invités : conseils compacts, carnet par soirée, évaluations d'une bouteille

Date : 31.12.2026. Statut : accepté (issue 26 : 8235469133, 8236019741, 8237426395, 8238167169, 8238246685, 8238326755, 8238636718). Complète 0066, 0067, 0069, 0075 et 0076.

- **Me conseiller** : trois résultats d'abord, les autres sur demande. Usage du profil en cartes, arômes repliés. Après une réponse de l'IA, la demande se replie et se rouvre telle quelle. « Comparer » sur chaque carte.
- **Dégustation en cours** : ses bouteilles sont toujours écartées des conseils. Le réglage par soirée disparaît de l'écran et n'a plus d'effet ; sa colonne reste en base.
- **Mes dégustations** : Toutes, Individuelles, Organisées, avec « À évaluer » et « Coups de cœur » en plus. Une soirée forme une seule carte, d'après son repère (`event_uuid`), jamais son titre ou sa date. Une soirée ancienne sans repère reste en entrées séparées.
- **Mes évaluations (n)** : entrées d'une même bouteille, d'après un repère opaque, jamais son nom. Dégustations, avis et notes sont comptés à part ; la moyenne ne porte que sur les notes. La courbe n'apparaît qu'à partir de deux notes et ne montre que les points donnés.
- **Bilan** : avis donnés sur les verres réellement servis. Le groupe ne classe que les bouteilles notées ; les avis sans note sont dits à part. Un verre prévu mais non servi n'est ni « à évaluer » ni « pas goûté ».
- **Réglages** : groupes compacts. « Se déconnecter de cet appareil » remplace « Quitter mon carnet sur cet appareil ». L'effacement reste isolé et confirmé.
- **Lien par e-mail** : valable 24 heures, usage unique. Une nouvelle demande remplace la précédente ; les liens envoyés par l'hôte ne sont pas touchés. Expiré, il propose d'en recevoir un autre.

Une participation suivie sans compte n'est toujours pas reliée au carnet : sa copie n'ouvre pas la soirée.
