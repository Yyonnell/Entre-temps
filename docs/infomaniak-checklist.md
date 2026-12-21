# Vérifications à faire sur l’offre Infomaniak réelle

À cocher par Lionel (ou avec lui) dans le Manager Infomaniak. Rien n’est à acheter pour ces vérifications.

| # | Point | Où regarder | Réponse |
|---|---|---|---|
| 1 | Type d’offre : **Hébergement Web** (pas Starter) | Manager → Hébergement | ☐ |
| 2 | PHP 8.5 (ou au moins 8.3) sélectionnable par site | Site → Paramètres avancés → PHP | ☐ version : |
| 3 | `max_execution_time` réglable jusqu’à 300 s | Site → Paramètres avancés → PHP | ☐ valeur max : |
| 4 | `memory_limit` | idem | ☐ |
| 5 | Extensions `pdo_mysql`, `gd`, `intl`, `mbstring`, `sodium`, `imagick` | idem → Extensions | ☐ manquantes : |
| 6 | MariaDB 10.11 : création d’une 2e base (TEST) | Bases de données | ☐ |
| 7 | Racine du site configurable vers un sous-dossier (`current/public`) | Site → Paramètres → Dossier | ☐ |
| 8 | Accès SSH (WebSSH ou clé) avec `php` en ligne de commande | Hébergement → SSH | ☐ |
| 9 | Liens symboliques autorisés (déploiement par `current`) | test en SSH : `ln -s` | ☐ |
| 10 | WebCron : URL protégée par mot de passe, fréquence minimale | Hébergement → Tâches planifiées | ☐ fréquence : |
| 11 | Sous-domaine TEST `test27.entretemps.ch` (site distinct de `entretemps.ch`) + certificat | Domaines | ✔ site créé |
| 12 | Adresse e-mail incluse utilisable en SMTP authentifié (lot 3) | Service Mail | ☐ |
