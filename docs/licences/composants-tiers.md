# Composants tiers distribués avec l'application

Ce document recense les composants qui ne sont pas de simples dépendances de développement, ainsi que leurs droits. Les licences exactes des paquets npm et Composer figurent dans `package-lock.json`, `composer.lock` et chaque paquet.

| Composant | Rôle | Licence | Remarque |
|---|---|---|---|
| `onnxruntime-web` 1.31.1 (Microsoft) | Calcul du modèle de détourage dans le navigateur de l'administration | MIT | Le fichier `.wasm` est servi par l'application. |
| Modèle `silueta.onnx` (44 Mo) | Masque de détourage (décision 0029) | Voir ci-dessous | Téléchargé à la construction par `scripts/fetch-cutout-model.sh`, empreinte figée, non versionné |
| rembg (Daniel Gatis) | Publication du fichier `silueta.onnx` (release v0.0.0) | MIT | Seul le fichier du modèle est repris, pas le code Python. |
| U²-Net (Qin et al., 2020) | Architecture et entraînement d'origine du modèle | Apache-2.0 | La notice et l'attribution sont à conserver. |
| `anthropic-ai/sdk` (PHP) | Client de l'API Anthropic, moteur verrouillé (décision 0030) | Apache-2.0 | Aucun appel tant que le moteur est verrouillé. |

## Modèle de détourage `silueta`

- Selon la documentation de rembg, `silueta` est une version réduite de U²-Net. Sa source est un échange public du dépôt U²-Net (`xuebinqin/U-2-Net`, issue 295). Le fichier est distribué par rembg sous licence MIT.
- Le modèle dérive de U²-Net, publié sous licence Apache-2.0. Nous gardons donc l'attribution ci-dessous et la notice `resources/modeles/detourage/LISEZMOI.txt`, écrite par le script de téléchargement à côté du fichier.
- **Point résiduel** : aucune licence propre au fichier de poids réduit n'a été trouvée, hormis sa diffusion par rembg. L'usage est réservé à l'administration (détourage des photos de Lionel). Aucune modification des poids n'est faite, et le fichier n'est ni vendu ni proposé comme service.
- Le fichier n'est **pas** à une adresse publique. Il est rangé dans `resources/modeles/detourage/`, hors de `public/`, et servi seulement à l'administrateur connecté avec TOTP confirmé, par `/gestion/modeles/detourage/silueta.onnx` (lot 5c). Il n'est donc redistribué à personne d'autre.

Attribution : *U²-Net: Going Deeper with Nested U-Structure for Salient Object Detection*, Xuebin Qin, Zichen Zhang, Chenyang Huang, Masood Dehghan, Osmar R. Zaiane, Martin Jagersand, Pattern Recognition 106, 2020. Code et poids d'origine sous licence Apache-2.0.
