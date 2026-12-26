# 0029 — Détourage automatique local, indépendant de Claude (lot 2f)

Date : 26.12.2026. Statut : proposé, en revue ChatGPT.

Cadre : demande de Lionel du 26.12. L'Entre-Temps doit rester utilisable sans son abonnement Claude, sans surcoût, sans contourner les conditions d'Anthropic et sans activer d'IA réelle.

## Étude : où faire tourner rembg sans coût

| Lieu | Possible ? | Verdict |
|---|---|---|
| Hébergement mutualisé Infomaniak | PHP seulement : ni Python ni ONNX Runtime, mémoire et durée limitées par requête | écarté |
| Ordinateur de Lionel (`rembg` en ligne de commande) | oui, mais manuel (une commande par photo) | gardé comme secours, pas automatique |
| **Navigateur de l'administrateur** (ordinateur ou smartphone) | oui : ONNX Runtime Web (MIT) exécute les modèles de rembg en WebAssembly | **retenu** |

Essai du 26.12 dans Chromium sans tête, sur un seul fil d'exécution, avec 4 photos fictives de 1200 × 1900 px : bouteilles de démonstration posées sur un fond de mur et de table avec bruit et ombre.

| Modèle (rembg) | Taille | Calcul | IoU moyenne | Erreur moyenne |
|---|---|---|---|---|
| **u2netp** (retenu au lot 5c) | 4,6 Mo | 1,3 s | 0,992 | 0,005 |
| silueta (U²-Net réduit, retenu d'abord) | 44 Mo | 2,5 s | 0,993 | 0,004 |
| isnet-general-use | 179 Mo | 9,7 s | 0,996 | 0,003 |

L'IoU mesure la part commune entre le masque calculé et le masque exact : 1 = identiques. L'erreur moyenne est l'écart moyen d'opacité par pixel, sur une échelle de 0 à 1.

`silueta` offre le meilleur compromis sur un téléphone : il est téléchargé une seule fois, puis gardé en cache. `isnet-general-use` pourra être ajouté plus tard comme option « qualité maximale » sur ordinateur.

Les photos réelles restent à éprouver en recette sur TEST, sur un smartphone et sur un ordinateur.

Licences :
- rembg et ONNX Runtime Web : MIT ;
- U²-Net, dont dérive `silueta` : dépôt sous licence Apache 2.0, poids sans licence distincte ;
- BRIA RMBG, payant pour un usage commercial : non utilisé.

## Décision

1. **Calcul sur l'appareil.**
   - Dans la fiche privée, le bouton « Détourer automatiquement » charge à la demande ONNX Runtime Web et `silueta`. Les deux sont servis par l'application elle-même : aucun service tiers, aucune IA externe. Depuis le lot 5c, le modèle passe par une route réservée à l'administrateur (`/gestion/modeles/detourage/silueta.onnx`), et non plus par une adresse publique.
   - Le calcul s'exécute sur un seul fil, donc sans isolation inter-origines. L'original est lu à une résolution de travail bornée à 1024 px, à partir de ses dimensions connues, pour ne pas décoder plusieurs dizaines de mégapixels sur un téléphone.
2. **Le navigateur envoie seulement un masque.**
   - Envoi : `POST /gestion/api/collection/bottles/{id}/detourage`, avec un PNG strict, l'uuid de l'original actuel, l'empreinte SHA-256 de ses octets et le modèle (liste blanche).
   - Le masque doit garder les proportions de la photo (à 1 % près), avec 320 px au moins sur le grand côté.
   - Le serveur compose le visuel avec `MaskComposite` : pixels de la photo originale, opacité du masque. Le visuel est ensuite contrôlé par `VisualCheck` puis cadré 4:5 en trois tailles.
   - Le visuel reste **privé et en attente** (`processing.engine = detourage_local`). Un nouveau détourage remplace le précédent.
3. **Validation explicite.**
   - « Utiliser ce détourage » (`…/detourage/validation`, empreinte exacte) en fait la photo principale ; les autres visuels ne sont plus principaux.
   - « Refuser » (`…/detourage/refus`) supprime seulement la proposition.
   - Ces visuels ne passent ni par la validation des visuels importés ni par la carte tant qu'ils sont en attente.
4. **Sécurité.**
   - Les routes sont réservées à l'administrateur avec TOTP et passent par `serialize.writes`, avec une limite de 20 envois par minute. Un UUID ne suffit pas : l'original doit être celui de la fiche et son empreinte doit correspondre.
   - La CSP de **l'administration seulement** ajoute `'wasm-unsafe-eval'`. La carte des invités n'est pas modifiée.
   - Journal : `bottle.cutout_proposed`, `bottle.cutout_approved` et `bottle.cutout_refused`.
5. **Livraison du modèle.**
   - `scripts/fetch-cutout-model.sh` télécharge le modèle depuis les versions publiées de rembg sur GitHub et vérifie son empreinte SHA-256, figée dans le script.
   - Le modèle n'est pas versionné dans le dépôt (`/resources/modeles` est ignoré depuis le lot 5c, `/public/modeles` auparavant). Il est ajouté à l'artefact par `deploy/build-artifact.sh` et téléchargé en CI avant le build.
   - `.htaccess` déclare le type `.wasm`. Le modèle est servi par `CutoutModelController` (lot 5c), avec un cache privé de 30 jours dans le navigateur.
6. **Le reste ne change pas.** Le moteur Claude reste verrouillé, et son masque passe par l'API de la tâche (décision 0028). Le détourage local fonctionne sans aucun réglage d'IA : saisie assistée coupée, plafond à 0 CHF.

## Tests

- **PHP `LocalCutoutTest`** :
  - accès réservé à l'administrateur avec TOTP ;
  - masque réduit accepté, visuel privé, fidélité des couleurs, aucun appel HTTP sortant ;
  - validation par empreinte, puis photo principale ;
  - refus des masques douteux : proportions, taille, format autre que PNG, rien détouré, autre photo, original d'une autre fiche, modèle hors liste ;
  - remplacement d'un détourage par le suivant, et refus qui ne supprime que la proposition ;
  - aucune trace sur la carte ;
  - CSP différente pour l'administration et pour la carte.
- **Playwright `detourage-local.spec.ts`** (ordinateur) :
  - photo fictive, calcul réel du modèle dans le navigateur, puis validation ;
  - fond du visuel transparent et bouteille opaque ;
  - **aucune requête hors de l'application**.

## Révision (lot 5c, 26.12.2026)

- **Le modèle est remplacé par `u2netp`.** La revue ChatGPT de la PR 46 a relevé que les poids réduits de `silueta` n'ont pas de licence propre établie. Les poids `u2netp` sont publiés par les auteurs de U²-Net sous Apache-2.0 (voir `docs/licences/composants-tiers.md`). Ils sont dix fois plus légers et deux fois plus rapides, et leur qualité est équivalente à l'essai ci-dessus (IoU 0,992 contre 0,993). La qualité sur des photos réelles est à vérifier en recette.
- **Le modèle est servi par `/gestion/modeles/detourage/{modèle}.onnx`**, à l'administrateur avec TOTP confirmé. Il n'est plus dans `public/`.
- **L'artefact publié par la CI est construit sans le modèle.** Seul celui destiné à l'hébergement l'embarque, avec ses notices.

