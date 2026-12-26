# Composants tiers distribués avec l'application

Ce document recense les composants qui ne sont pas de simples dépendances de développement, et leurs droits. Les licences exactes des paquets npm et Composer figurent dans `package-lock.json`, `composer.lock` et chaque paquet.

| Composant | Rôle | Licence | Remarque |
|---|---|---|---|
| `onnxruntime-web` 1.31.1 (Microsoft) | Calcul du modèle de détourage dans le navigateur de l'administration | MIT | Le fichier `.wasm` est servi par l'application. |
| Poids `u2netp` de U²-Net (Qin et al., 2020), fichier `u2netp.onnx` (4,6 Mo) | Masque de détourage (décision 0029) | Apache-2.0 (dépôt des auteurs) | Voir ci-dessous. |
| rembg (Daniel Gatis) | Conversion au format ONNX et diffusion du fichier `u2netp.onnx` (release v0.0.0) | MIT (code de rembg) | Seul le fichier du modèle est repris, pas le code Python. |
| `anthropic-ai/sdk` (PHP) | Client de l'API Anthropic, moteur verrouillé (décision 0030) | Apache-2.0 | Aucun appel tant que le moteur est verrouillé. |

## Modèle de détourage `u2netp`

- **Origine des poids.** Les poids pré-entraînés `u2netp` sont publiés par les auteurs de U²-Net eux-mêmes, dans leur dépôt `xuebinqin/U-2-Net`. Ce dépôt est sous licence Apache-2.0, et son README donne le lien vers `u2netp.pth`. Le texte de la licence est copié dans `docs/licences/U-2-Net-LICENSE.txt`.
- **Fichier utilisé.** C'est la conversion ONNX diffusée par rembg, dont la documentation indique comme source le dépôt U²-Net. Les poids ne sont pas modifiés, et l'empreinte SHA-256 est figée dans `scripts/fetch-cutout-model.sh`.
- **Distinction des licences.** La licence MIT de rembg couvre le code de rembg, pas les poids. Les droits sur les poids sont ceux du dépôt des auteurs (Apache-2.0).
- **Notices.** Le script de téléchargement écrit `LISEZMOI.txt` (attribution) et `LICENCE-U-2-Net.txt` (texte Apache-2.0) à côté du fichier.
- **Diffusion.**
  - Le fichier n'est à aucune adresse publique : il est rangé dans `resources/modeles/detourage/` et servi seulement à l'administrateur connecté avec TOTP confirmé, par `/gestion/modeles/detourage/u2netp.onnx`.
  - L'artefact publié par la CI sur le dépôt public est construit **sans** le modèle (`ET_SANS_MODELE=1`). Seul l'artefact destiné à l'hébergement l'embarque, avec ses notices.
- **Ancien modèle `silueta`** (lots 2f à 5b). Ses poids réduits n'ont pas de licence propre établie. Il est retiré par le script de téléchargement et n'est plus servi. Les archives de la CI qui le contenaient, sur les PR 42 à 46, s'effacent d'elles-mêmes après 30 jours. Aucune version installée sur TEST ne l'a contenu.
- **Point résiduel, commun à ces modèles.** U²-Net a été entraîné sur le jeu de données public DUTS, comme la plupart des modèles de détourage libres. Le modèle sert ici à l'usage privé de Lionel, sans revente ni service à des tiers.

Attribution : *U²-Net: Going Deeper with Nested U-Structure for Salient Object Detection*, Xuebin Qin, Zichen Zhang, Chenyang Huang, Masood Dehghan, Osmar R. Zaiane, Martin Jagersand, Pattern Recognition 106, 2020. Licence Apache-2.0.
