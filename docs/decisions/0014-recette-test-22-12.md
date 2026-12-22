# 0014 — Corrections de la recette TEST du 22.12.2026

**Statut :** validé par Lionel (22.12.2026) sur proposition de ChatGPT ; détail d'implémentation en revue.

1. **Référentiel** : cahier des charges v0.16 (`docs/cadrage/Cahier_des_charges_v0.16.md`), complété par les décisions 0001 à 0014.
2. **Photo après création** : une fiche créée dont la photo échoue n'est ni dupliquée ni publiée. La publication demandée attend la photo ; un nouvel essai complète la même fiche.
3. **Filtres** : seuls les critères affichés pour la catégorie courante s'appliquent ; un changement de catégorie retire les autres. Les critères actifs restent visibles et se retirent un par un. Âge : « avec mention », « sans mention d'âge » (NAS déclaré) et « âge non renseigné » sont distincts. Pas de bouton de validation : chaque choix s'applique tout de suite.
4. **Réglages pendant une session ouverte** : chaque requête de la carte et des médias revérifie l'accès côté serveur. La carte se recharge au retour au premier plan et toutes les 10 minutes : une révocation, un retrait ou un réglage de visibilité (notes et commentaires, indépendants) s'applique dans ce délai.
5. **Statuts** : deux seulement, Disponible et Terminée (le brouillon technique n'est pas un statut).
6. **Doublons fictifs de TEST** : non nettoyés à ce stade ; `DemoSeeder` ne charge plus deux fois (idempotent).
7. **WebCron** : fréquence minimale Infomaniak = 1 h ; le rapport `cron:report` est contrôlé sur 24 h avant la production.
8. **Export** : ouvrir l'archive chiffrée avec 7-Zip (Windows) ou Keka (Mac) ; les outils intégrés du système ne lisent pas l'AES.
