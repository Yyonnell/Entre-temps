# Déploiement et retour arrière

## Principes

- **TEST uniquement** dans la mission 1a. PRODUCTION : documentée, jamais exécutée sans l’accord explicite de Lionel.
- L’artefact est construit en CI (`deploy/build-artifact.sh`) : code, `vendor` sans dépendances de développement, assets compilés. Ni `.env`, ni `storage`.
- Structure sur le serveur : `releases/<date>/`, `shared/.env`, `shared/storage/`, `backups/`, lien `current` (racine web = `current/public`).
- Migrations **additives** seulement (expand/contract), contrôlées en CI (`scripts/check-migrations-additive.sh`) : revenir au code précédent ne demande pas d’annuler le schéma. La compatibilité du code N-1 avec le schéma N est testée en CI (`scripts/check-n-minus-1.sh`).

## Première installation sur TEST (manuelle, une fois)

1. Site TEST : `test27.entretemps.ch` (Manager Infomaniak), PHP 8.5, racine `…/current/public`, certificat Let’s Encrypt, redirection HTTPS. PRODUCTION (`entretemps.ch`) est un site distinct, jamais visé par ces scripts.
2. Créer la base MariaDB TEST (son nom doit contenir `test`) et **son propre utilisateur**, sans droit sur la base de PRODUCTION.
3. En SSH, dans le dossier de déploiement :
   - créer le marqueur de cible : `echo test > .entre-temps-cible`. Les scripts refusent tout dossier sans ce marqueur, ce qui empêche un déploiement TEST de viser par erreur un autre dossier ;
   - créer `shared/.env` à partir de `.env.example` : `APP_ENV=test`, `APP_DEBUG=false`, `SESSION_SECURE_COOKIE=true`, `SESSION_DOMAIN=` (vide), `APP_URL=https://test27.entretemps.ch`, accès à la base ;
   - puis `chmod 600 shared/.env`.
4. **Clé APP_KEY** : elle est générée **une seule fois, avant le premier déploiement**, directement sur le serveur :
   `echo "APP_KEY=base64:$(openssl rand -base64 32)" >> shared/.env`
   - Elle ne quitte jamais le serveur et ne doit jamais être régénérée : elle chiffre les sessions et la copie des jetons de QR.
   - Les scripts refusent de déployer si elle est absente ou mal formée.
   - La mise en cache de la configuration (`config:cache`) n’a lieu qu’**après** la vérification `app:deploy-check`. La clé est donc lue depuis `shared/.env` au moment de la mise en cache.
   - Une copie hors ligne de la clé est conservée par Lionel avec les sauvegardes.
5. Déployer (§ suivant), puis `php artisan db:seed --class=DemoSeeder --force` (données fictives) et `php artisan admin:create <email>` depuis `current/`.
6. Prototype WebCron : générer un mot de passe de 32 caractères, le mettre dans `CRON_PROBE_USER` / `CRON_PROBE_PASSWORD`, créer une tâche WebCron toutes les 15 min vers `https://test27.entretemps.ch/internal/cron` avec ces identifiants ; après 24 h, `php artisan cron:report`.

## Déployer sur TEST

```
DEPLOY_HOST=… DEPLOY_PATH=… EXPECT_APP_URL=https://test27.entretemps.ch EXPECT_DB_DATABASE=<base_test> \
  deploy/deploy-test.sh build/entre-temps-<version>.tar.gz
```

Les étapes se succèdent dans cet ordre. Au moindre échec, le script s’arrête **avant** toute migration ou bascule, et la version partiellement installée est supprimée.

1. **Contrôles locaux :** cible `test`, URL exactement `https://test27.entretemps.ch` (constante de `deploy/lib-test.sh` ; `entretemps.ch`, `www.` et `http://` refusés), nom de base contenant `test`, chemin absolu.
2. **Intégrité de l’artefact :** son empreinte SHA-256 est vérifiée après le transfert.
3. **Marqueur de cible :** `.entre-temps-cible` doit contenir `test`. `shared/.env` doit exister avec les droits 600 et une `APP_KEY` valide.
4. **`php artisan app:deploy-check`**, depuis la nouvelle version et avec la configuration réelle :
   - `APP_ENV`, `APP_URL` et la base **effectivement connectée** (`SELECT DATABASE()`) correspondent aux valeurs attendues ;
   - le code se trouve sous `DEPLOY_PATH/releases/` ;
   - `APP_DEBUG` est désactivé, la clé est valide et Argon2id est disponible.
5. **Sauvegarde** de la base, vérifiée par `php artisan app:backup-db` :
   - les identifiants passent par un fichier d’options temporaire aux droits 0600, supprimé ensuite, et jamais par la ligne de commande ;
   - la sauvegarde est compressée, avec les droits 0600, dans `backups/` (droits 0700), accompagnée de son empreinte `.sha256` ;
   - son intégrité est contrôlée (gzip valide, fin du dump présente) ;
   - les 10 dernières sauvegardes sont conservées.
6. Migrations additives, puis mise en cache de la configuration, des routes et des vues.
7. **Bascule atomique** du lien `current`, puis contrôle de `/up` et `php artisan app:smoke` (lecture de chaque table et des routes principales). Si ce contrôle échoue, le script **revient automatiquement** à la dernière version validée.
   - **Premier déploiement en échec**, quand aucune version validée n'existe encore : le lien `current` est supprimé et le site est retiré, plutôt que laissé dans un état défaillant. La version est conservée pour le diagnostic, et l'opération est journalisée. Il suffit de corriger puis de redéployer.
8. La version n’est inscrite dans `releases/BONNES` qu’après ce contrôle. Toutes les opérations sont journalisées dans `deploiements.log`. Sont conservées : les 5 versions les plus récentes, la version active et les 2 dernières bonnes versions.

## Retour arrière

```
DEPLOY_HOST=… DEPLOY_PATH=… EXPECT_APP_URL=… EXPECT_DB_DATABASE=… deploy/rollback-test.sh [version]
```

- **Cible :** la dernière version de `releases/BONNES` différente de la version active, c’est-à-dire une version qui a déjà passé les contrôles après déploiement. Ce n’est jamais simplement « le dossier le plus récent ». Une version explicitement demandée doit figurer dans cette liste.
- **Garde-fous :** les mêmes que pour le déploiement (marqueur, `.env`, `app:deploy-check` exécuté depuis la version cible), suivis d’une **sauvegarde vérifiée** avant la bascule.
- **Contrôle après bascule :** `/up` et `app:smoke`. En cas d’échec, la version d’origine est remise en place.
- **Schéma :** il n’est pas modifié. La compatibilité du code N-1 avec le schéma N est vérifiée à chaque PR.

En cas d’incident de données, restaurer la sauvegarde prise juste avant la publication (`backups/<version>-avant-migration.sql.gz`, après contrôle de son `.sha256`) ou la sauvegarde quotidienne Infomaniak (7 jours), avec l’archive de `shared/storage`. Les écritures faites depuis cette sauvegarde sont perdues : la fenêtre est notée dans la PR de publication.

## Essais réalisés (simulation locale, 20.12.2026)

Les scripts ont été exécutés contre un faux serveur local : `ssh` et `scp` remplacés par des commandes locales, avec une vraie base MariaDB et un vrai artefact. Résultats :

| Scénario | Résultat |
|---|---|
| Premier déploiement | Sauvegarde, migrations, bascule, contrôle : OK. Version inscrite comme bonne. |
| Base attendue différente de la base réellement connectée | Arrêt avant migration, version abandonnée, version active inchangée. |
| URL ne visant pas TEST | Refus avant toute connexion. |
| Marqueur de cible absent | Refus. |
| `shared/.env` lisible par tous (644) | Refus. |
| Déploiement dont le contrôle après bascule échoue | Retour automatique à la version précédente, version non inscrite comme bonne. |
| Retour arrière sans argument | Retour à la dernière bonne version, sauvegarde préalable, contrôle OK. |
| Retour vers une version jamais validée | Refus. |
| Premier déploiement en échec (aucune version validée) | Lien `current` supprimé (site retiré), version conservée pour diagnostic, journalisé. Le déploiement suivant réussit normalement. |
| Échec après un premier déploiement réussi | Retour automatique à la dernière version validée. |

Les essais réels sur le serveur TEST Infomaniak restent à faire dès que l’hébergement est disponible.

## Restauration d'une sauvegarde

`php artisan app:restore-db` vérifie l'empreinte `.sha256` avant toute écriture.

- **Essai de restauration (obligatoire avant le premier déploiement réel sur TEST, puis régulièrement)** : restaurer dans une base d'essai distincte, puis comparer table par table avec la base courante.
  ```
  php artisan app:backup-db backups/essai.sql.gz
  php artisan app:restore-db backups/essai.sql.gz --into=<base_essai> --compare
  ```
  La base d'essai est créée dans le Manager Infomaniak, puis supprimée après l'essai.
- **Incident réel** : `php artisan app:restore-db <fichier> --live`. Une confirmation explicite est demandée, et une sauvegarde de l'état actuel est prise avant la restauration. Ensuite : `php artisan app:smoke`.
- **Fichiers** (`shared/storage`, photos privées) : ils sont couverts par la sauvegarde quotidienne Infomaniak, avec une archive manuelle avant chaque publication (`tar -czf backups/<date>-storage.tar.gz -C shared storage`). Le premier essai de restauration sur TEST inclut leur extraction dans un dossier temporaire et la vérification de quelques fichiers.

- **Export complet chiffré (base + photos + manifeste, 1b-D)** : Plus › Sauvegarde, ou `php artisan app:export` (mot de passe demandé deux fois). Télécharger l'archive et la garder hors de l'hébergement, mot de passe noté à part.
- **Essai de restauration d'un export (obligatoire sur TEST avant toute saisie réelle)** : base d'essai migrée à neuf, dossier de fichiers vide, puis
  ```
  APP_CONFIG_CACHE=/tmp/essai-config.php DB_DATABASE=<base_essai> php artisan migrate --force
  php artisan app:restore-export <export.zip> --into=<base_essai> --files-dir=<dossier_vide>
  ```
  `APP_CONFIG_CACHE` vers un fichier inexistant : sans lui, la configuration mise en cache au déploiement ignore `DB_DATABASE` et la commande viserait la base TEST elle-même. L'utilisateur MariaDB de TEST doit avoir les droits sur la base d'essai.
  `<dossier_vide>` : hors du stockage de l'application, sans lien symbolique. Toutes les tables doivent être « identique ». Nouvelle installation : `php artisan migrate --force`, `php artisan app:restore-export <export.zip>` (refusé si la base contient déjà des bouteilles), puis `admin:create <email>`, passkeys et liens invités.

- **Restauration depuis l'administration (décision 0016)** : Plus › Sauvegarde › Restaurer une sauvegarde. Contrôle d'intégrité et aperçu, confirmation renforcée (mot de passe + code), « RESTAURER », sauvegarde SQL et sauvegarde préalable complète automatiques, retour arrière proposé à l'écran. Aucune commande serveur n'est nécessaire.

Essai local du 20.12.2026 : sauvegarde de la base de démonstration (23 tables), restauration dans `entretemps_restauration`, comparaison des 23 tables identique. Une empreinte falsifiée est refusée, de même qu'une base d'essai égale à la base courante.

## Isolation TEST / PRODUCTION

Les deux sites partagent l'hébergement et le domaine parent `entretemps.ch`. `app:deploy-check` refuse, en TEST comme en PRODUCTION : `APP_DEBUG=true`, une `APP_URL` hors HTTPS, un `SESSION_DOMAIN` renseigné (le cookie serait partagé avec les sous-domaines), `SESSION_SECURE_COOKIE` différent de `true`, un identifiant de passkey différent de l'hôte exact.

Séparés par construction : dossier de déploiement (marqueur `.entre-temps-cible`), `shared/.env` et `APP_KEY`, base et utilisateur MariaDB, `shared/storage` (photos, exports), clés SSH de déploiement, tâche WebCron et ses identifiants.

Non-indexation : en-tête `X-Robots-Tag: noindex, nofollow` sur toutes les réponses, balise `robots` dans les pages et `robots.txt` `Disallow: /` (testés).

## Clés d'accès (passkeys) par environnement

- Une clé est liée au domaine de `APP_URL` : une clé inscrite sur `test27.entretemps.ch` ne fonctionne pas en PRODUCTION, et inversement. HTTPS est obligatoire.
- Sur TEST : se connecter par mot de passe + code, confirmer (mot de passe + code), puis Gestion › Sécurité › « Inscrire une clé sur cet appareil ». Essais à faire sur iPhone (Face ID), Mac (Touch ID) et Android (empreinte).
- En PRODUCTION : inscrire les clés définitives seulement une fois le domaine fixé ; ne jamais changer `APP_KEY` (elle dérive l'identifiant anonyme de l'administrateur dans les clés).

## Avant toute publication

1. CI verte sur la PR, revue de ChatGPT, accord de Lionel.
2. Export de la base et des fichiers.
3. Déploiement, puis vérification : `/up`, connexion admin, ouverture de la carte par un lien, `php artisan app:assert-no-demo` (PRODUCTION uniquement).
