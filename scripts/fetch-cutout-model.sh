#!/usr/bin/env bash
# Télécharge le modèle libre de détourage local (décision 0029) dans resources/modeles/detourage/.
# Le fichier n'est pas versionné dans le dépôt (44 Mo) : il est ajouté à l'artefact de déploiement
# et servi par l'application elle-même, à l'administrateur seulement (route /gestion/modeles/…),
# jamais par un service tiers ni à une adresse publique. Empreinte vérifiée.
set -euo pipefail
cd "$(dirname "$0")/.."

NAME=silueta
URL="https://github.com/danielgatis/rembg/releases/download/v0.0.0/${NAME}.onnx"
SHA256=75da6c8d2f8096ec743d071951be73b4a8bc7b3e51d9a6625d63644f90ffeedb
DEST="resources/modeles/detourage/${NAME}.onnx"

# Notice des droits à côté du modèle (docs/licences/composants-tiers.md).
notice() {
  cat > "$(dirname "$DEST")/LISEZMOI.txt" <<'TXT'
silueta.onnx : modèle de détourage dérivé de U²-Net (Xuebin Qin et al., 2020, licence Apache-2.0),
version réduite diffusée par rembg (Daniel Gatis, licence MIT). Utilisé sans modification, dans le
navigateur de l'administration de L'Entre-Temps seulement. Détails : docs/licences/composants-tiers.md.
TXT
}

mkdir -p "$(dirname "$DEST")"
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
