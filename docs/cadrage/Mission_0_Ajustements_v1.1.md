# L’Entre-Temps — Proposition v1.1 : ajustements intégrés après la revue de ChatGPT

**Auteur :** Claude, 20 décembre 2026
**Complète et remplace, sur les points listés,** `LEntre-Temps_Mission_0_Proposition_Claude.md` (v1.0).
**Statut :** orientation validée par Lionel (architecture A), sous réserve des ajustements ci-dessous.

Chaque point reprend un ajustement de la revue, indique la décision retenue et le lot où il est mis en œuvre. Les tests associés rejoignent le plan de recette (§6 de la v1.0).

---

## 1. Corrections factuelles

| Point v1.0 | Correction |
|---|---|
| §2.4 « Laravel 12 » | **Laravel 13** (sorti le 17.03.2026, PHP 8.3 à 8.6, correctifs de sécurité jusqu’au 17.03.2028). Laravel 12 n’a plus que des correctifs de sécurité jusqu’au 24.02.2027. Source : [notes de version Laravel 13](https://laravel.com/docs/13.x/releases). Montée vers Laravel 14 prévue dans l’année suivant sa sortie. |
| §2.4 Frontend | La maquette est en **HTML/CSS/JavaScript natif** et non en React. **React + TypeScript est maintenu**, avec reprise des jetons CSS, pictogrammes, dispositions et interactions de la maquette, réécrits en composants. La logique de la maquette (`norm`, `searchText`, `nearWord`, `interpretTaste`, `recommend`, `aromaFamilies`, `tasteAliases`) sert de spécification, pas de code à copier. |
| §2.4 PWA | **Pas de cache hors ligne du catalogue au lancement** (voir §2.2). La PWA reste installable ; seul le « shell » statique est mis en cache. |
| §3.1 UUID | Un UUID n’est **jamais** une autorisation. Chaque ressource, y compris chaque image, passe par une politique d’accès. |
| §1.2 A1 | Signature = **pictogrammes et mots-clés précis des familles présentes** (comme la maquette), sans répéter de jauges. Profil = les 8 jauges, **seules celles connues**, intensité perçue et non qualité. À revoir avec Lionel sur écran réel. |

---

## 2. Accès à la carte, révocation et cache

### 2.1 Jeton d’entrée et sessions de carte

- `card_access_links` : **point d’accès stable** (jeton 256 bits, haché en base), imprimable en QR, valable **tant que Lionel ne le renouvelle pas**.
- `card_sessions` : créée à la première ouverture, **rattachée au lien source** (`card_access_link_id`). Cookie `HttpOnly`, `Secure`, `SameSite=Lax`.
- **À chaque requête** (API et médias), un middleware vérifie : session valide → lien source actif. Révoquer le lien invalide immédiatement toutes ses sessions, y compris les onglets déjà ouverts.
- **Renouveler** = révoquer l’ancien lien et en créer un nouveau : l’ancien QR cesse de fonctionner, il faut réimprimer ou repartager. L’écran « Accès et QR » de Plus le dit explicitement avant confirmation et propose le PDF imprimable du nouveau QR.
- Plusieurs liens nommés possibles (ex. « QR du bar », « Lien envoyé par message »), révocables séparément.

### 2.2 Jeton hors des journaux et des en-têtes

- Le QR encode `https://<domaine>/#acces=<jeton>`. Le **fragment `#` n’est jamais envoyé au serveur** : il n’apparaît ni dans les journaux Apache d’Infomaniak ni dans l’en-tête `Referer`.
- Le JavaScript lit le fragment, l’envoie en `POST /api/card/session`, puis l’efface de la barre d’adresse (`history.replaceState`).
- `Referrer-Policy: no-referrer` ; journaux applicatifs sans jeton ni cookie.
- Repli sans JavaScript : non prévu, l’application en dépend.

### 2.3 Cache

- Réponses de l’API carte : `Cache-Control: private, no-store`. Médias : `private, no-cache` avec contrôle de session (pas de cache partagé).
- Service worker : **shell statique uniquement** (HTML, JS, CSS, polices, logos). Aucune réponse d’API, aucune photo de bouteille.
- **Notes et commentaires de Lionel jamais mis en cache**, même publiables ; réseau obligatoire.
- Cache hors ligne du catalogue : **évolution facultative** (opt-in de Lionel), avec la limite écrite : *une copie déjà téléchargée ne peut pas être reprise, même après révocation*.
- Changement d’un réglage global ou archivage : effet à la requête suivante, puisque rien n’est en cache. Tests dédiés : masquage des avis et archivage **après** ouverture d’une session.

### 2.4 Projection publique

Inchangé et renforcé : ressources à liste blanche, deux bundles séparés, test canari sur **toutes les réponses réseau et tous les fichiers statiques** servis au visiteur, CSP stricte, aucun bouton ni route admin côté invité, `?admin=1` sans effet.

---

## 3. Mode aveugle (lot 5)

- Le serveur retire, avant dévoilement : nom, marque, distillerie, UUID de bouteille, photo, anecdote, sources et URL, notes, tags trop identifiants (âge, édition), métadonnées de média.
- Les étapes sont servies par des **identifiants opaques propres à l’événement** (`event_steps.public_id`), pas par l’UUID de la bouteille.
- Restent visibles : libellé (« Échantillon 3 »), catégorie si Lionel l’autorise, points à observer, questions.
- **Limite affichée à Lionel :** un participant qui consulte la carte en parallèle peut parfois déduire une référence. Le mode aveugle empêche la divulgation par l’application, il ne garantit pas l’impossibilité de deviner.

---

## 4. Traitements en série et budget IA (lot 2, prototype au lot 1a)

| Exigence | Conception |
|---|---|
| Persistance | Photos téléversées d’abord et stockées ; chaque étape (`identify`, `research`, `segment`, `compose`, `review`) enregistrée dans `ai_jobs`. |
| Statut technique distinct | `ai_jobs.state` : `queued`, `running`, `succeeded`, `failed`, `cancelled`, `needs_review`. Sans lien avec les statuts bouteille Disponible/Terminée. Le brouillon reste un `bottle_draft` tant qu’il n’est pas validé. |
| Verrou atomique | `UPDATE ai_jobs SET state='running', lock_token=?, locked_until=NOW()+INTERVAL ? WHERE id=? AND (state='queued' OR locked_until<NOW())` ; seul le gagnant exécute. |
| Idempotence | Clé `idempotency_key` = (brouillon, étape, empreinte de l’entrée). Un résultat déjà obtenu n’est jamais redemandé. |
| Délais et reprises | Délai par étape, **3 tentatives maximum** avec attente croissante, puis `failed` visible avec bouton « Relancer ». |
| Budget réservé | Avant chaque appel : réservation atomique du coût maximal estimé dans `ai_budget_ledger` (ligne du mois verrouillée `SELECT … FOR UPDATE`). Refus si le plafond serait dépassé. Après l’appel : coût réel enregistré, réservation libérée. |
| Reprise | Fermeture du navigateur : les étapes restent en base ; reprise à la réouverture ou par WebCron. |
| WebCron | **Prototype au lot 1a** : endpoint protégé (jeton secret en en-tête ou paramètre, comparaison en temps constant, IP non requise), mesure réelle de la fréquence, de la durée maximale et des erreurs sur TEST. Si insuffisant : alternative mesurée (étapes plus courtes pilotées par le navigateur) avant tout achat d’un Serveur Cloud. |
| HEIC | Test sur iPhone réel au lot 2 : envoi depuis Safari et depuis la PWA. Repli : conversion navigateur, sinon demande d’exporter en JPEG. |

---

## 5. IA : règles complémentaires

- Plafond **CHF 20/mois = proposition**, pas un engagement. Aucune clé réelle, aucune dépense, aucun compte sans accord de Lionel.
- Modèles et tarifs **revérifiés à l’intégration** (lot 2) auprès des fournisseurs.
- Un abonnement conversationnel (Claude.ai, ChatGPT) **ne couvre pas** l’usage des API : compte API distinct, à décider.
- Vérifier, avant activation, la **conservation des données** et les conditions de chaque fournisseur.
- **Essai à l’aveugle sur 10 bouteilles** : identification exacte, précision sourcée, anecdotes, respect de la photo, temps, coût. Tests isolés, appels automatiques limités, budget réservé.
- Une URL de source **ne rend pas un champ vérifié**. Statut par champ : `unknown`, `estimated`, `sourced`, `verified_by_owner`. Seul Lionel passe un champ à `verified_by_owner`.
- Corrections d’audit : toujours **proposées**, validées une par une ou en série, jamais appliquées silencieusement.

---

## 6. Me conseiller (lot 3)

- Aucun niveau de connaissance. Tous les curseurs à « Sans préférence » au départ. Catégorie et 3 axes visibles, 5 autres repliés.
- Classement **local, immédiat, sans IA** ; actualisation sans bouton. IA facultative, temporisée, **sans recherche web** (choix dans la collection uniquement).
- Règles de correspondance, issues de la revue de la maquette :
  - **Arôme ≠ axe** : miel, vanille, caramel, « gourmand » sont des arômes ; ils ne prouvent pas une douceur perçue. Quatre notions séparées : tags, familles aromatiques, axes, exclusions.
  - **Inconnu ≠ faible** : un axe inconnu n’est ni pénalisé comme fort ni récompensé comme faible ; il réduit la confiance et est signalé.
  - **Curseur 0 = sans préférence**, jamais une valeur aromatique.
  - **Exclusions strictes** : une référence exclue n’est jamais proposée, même en « meilleur compromis ».
  - Négations coordonnées : « sans tourbe ni sucre » exclut les deux ; « fruité mais pas boisé » = positif fruité, négatif boisé ; « sec mais gourmand » = douceur faible + famille gourmande.
- Tests obligatoires (unitaires) : « miel », « vanille », « sec mais gourmand », « sans tourbe ni sucre », « fruité mais pas boisé », fautes, accents, mots partiels, intensité inconnue ≠ faible, exclusion non contournable.
- Défaut constaté dans la maquette (selon la revue) : la recherche catalogue ne gère pas toutes les négations et `interpretTaste` comprend mal les négations coordonnées (le découpage sur « et » / « mais » perd la portée de « ni »). La réimplémentation doit passer les tests ci-dessus.

---

## 7. Acquisitions (lot 4)

- Deux objectifs explicitement séparés : **proximité** (rassurant) et **diversification**.
- Analyse critique d’offres multiples (nom, URL, texte, photo/capture), comparaison du lot et de chaque référence ; déduplication références et formats.
- Profil corrigeable, avec historique et références probantes ; les bouteilles non notées sont ignorées, jamais lues comme négatives.
- Pour chaque offre : marchand réel, livraison en Suisse et restrictions (alcool), taxes et dédouanement, monnaie et **taux de change daté**, disponibilité, frais pour le panier pertinent.
- Libellé « Total livré vérifié » **uniquement si toutes les composantes sont trouvées et sourcées** ; sinon « Prix livré non vérifié — manque : … ». Aucun achat.

---

## 8. Dégustations (lot 5)

Conservés en base : préférences sur échelles, exclusions propres à l’événement, ordre éditable, brouillons, remplacement automatique **sans réintroduire une exclusion**, signalement si le nombre demandé est impossible. Pas de promesse d’anonymat absolu (voir §3).

---

## 9. Évaluations externes (lot 2)

Source, date, échelle d’origine, auteur, nature subjective, toujours distinctes des faits. **Affichées par défaut une fois validées par Lionel.** Absence de note = absence de donnée, rien n’est affiché.

---

## 10. Invités (lot 3)

- Un visiteur peut **rédiger son avis avant de s’identifier**. Le brouillon est conservé côté serveur, rattaché à sa session de carte, puis associé à son compte invité après le lien magique.
- Point d’attention iOS : le lien magique peut s’ouvrir dans Safari alors que l’invité utilisait la PWA (stockages séparés). Le brouillon serveur et un code de confirmation à 6 chiffres affiché en alternative au clic couvrent ce cas. À tester sur iPhone réel.
- Test du retour sur un deuxième téléphone. Aucune authentification imposée pour parcourir la carte.

---

## 11. Sauvegardes, migrations et retour arrière

- Export = **base + fichiers + manifeste d’empreintes**, restaurés ensemble ; téléchargement protégé (admin + TOTP récent) ; copie hors hébergement par Lionel (emplacement à choisir).
- **Scénario de restauration complet sur TEST avant toute saisie réelle.**
- Migrations en deux temps (« expand / contract ») : une version ajoute sans rien supprimer et reste compatible avec le code précédent ; la suppression de colonnes vient dans une version ultérieure, après sauvegarde. Ainsi, revenir au code précédent ne demande pas d’annuler le schéma.
- Une annulation de migration destructive peut perdre les écritures faites depuis le déploiement : elle n’est pas utilisée comme mécanisme de retour arrière. En cas d’incident grave : restauration de la sauvegarde prise juste avant la publication, en connaissant la fenêtre de données perdue.
- Publication en PROD : fenêtre annoncée, export juste avant, vérification après.

---

## 12. Import des vraies bouteilles (lots 2 et 6)

1. Validation préalable : tests photo, confidentialité, sauvegarde/restauration.
2. **Lot pilote de 5 à 10 bouteilles** en TEST, revue par Lionel et ChatGPT.
3. Intégration des 80 en série, sur une base sans aucune donnée de démonstration. Les données `DEMO` sont créées par un seeder exclu de PROD et marquées en base (`is_demo`), avec un test qui échoue si l’une d’elles existe en PROD.

---

## 13. Décisions confirmées

| Décision | Statut |
|---|---|
| Architecture A (Laravel 13 + MariaDB 10.11 + React/TS, PWA mono-domaine, Infomaniak Hébergement Web, TEST et PROD séparés) | Validée |
| Comparateur 2–4 et restauration au lot 1b | Validés |
| Ordre des lots | Conservé |
| Dépôt GitHub privé distinct | Recommandé, création en attente de Lionel |
| Choix IA | Provisoires jusqu’à l’essai sur 10 bouteilles |
| Production et services payants | Interdits sans accord explicite de Lionel |
