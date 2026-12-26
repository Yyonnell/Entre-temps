#!/usr/bin/env bash
# Télécharge le modèle libre de détourage local (décision 0029) dans resources/modeles/detourage/.
# Le fichier n'est pas versionné dans le dépôt (4,6 Mo) : il est ajouté à l'artefact de déploiement
# et servi par l'application elle-même, à l'administrateur seulement (route /gestion/modeles/…),
# jamais par un service tiers ni à une adresse publique. Empreinte vérifiée.
set -euo pipefail
cd "$(dirname "$0")/.."

NAME=u2netp
URL="https://github.com/danielgatis/rembg/releases/download/v0.0.0/${NAME}.onnx"
SHA256=309c8469258dda742793dce0ebea8e6dd393174f89934733ecc8b14c76f4ddd8
DEST="resources/modeles/detourage/${NAME}.onnx"

# Notice des droits à côté du modèle (docs/licences/composants-tiers.md).
notice() {
  cat > "$(dirname "$DEST")/LISEZMOI.txt" <<'TXT'
u2netp.onnx : poids pré-entraînés « u2netp » de U²-Net (Xuebin Qin et al., 2020), publiés par leurs
auteurs sous licence Apache-2.0 (texte complet : LICENCE-U-2-Net.txt), convertis au format ONNX et
diffusés par rembg (Daniel Gatis). Utilisés sans modification, dans le navigateur de l'administration
de L'Entre-Temps seulement. Détails : docs/licences/composants-tiers.md.
TXT
  cp docs/licences/U-2-Net-LICENSE.txt "$(dirname "$DEST")/LICENCE-U-2-Net.txt"
}

mkdir -p "$(dirname "$DEST")"
# Ancien modèle (silueta, droits des poids non établis) : retiré s'il est encore là.
rm -f "$(dirname "$DEST")/silueta.onnx"
if [ -f "$DEST" ] && echo "${SHA256}  ${DEST}" | sha256sum -c --status; then
  echo "Modèle de détourage déjà présent : $DEST"
  notice
  exit 0
fi
curl -fsSL --retry 4 --retry-delay 5 -o "${DEST}.part" "$URL"
echo "${SHA256}  ${DEST}.part" | sha256sum -c --status || { rm -f "${DEST}.part"; echo "Empreinte du modèle incorrecte" >&2; exit 1; }
mv "${DEST}.part" "$DEST"
echo "Modèle de détourage : $DEST"
notice
