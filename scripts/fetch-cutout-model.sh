#!/usr/bin/env bash
# Télécharge le modèle libre de détourage local (décision 0029) dans public/modeles/detourage/.
# Le fichier n'est pas versionné dans le dépôt (44 Mo) : il est ajouté à l'artefact de déploiement
# et servi par l'application elle-même, jamais par un service tiers. Empreinte vérifiée.
set -euo pipefail
cd "$(dirname "$0")/.."

NAME=silueta
URL="https://github.com/danielgatis/rembg/releases/download/v0.0.0/${NAME}.onnx"
SHA256=75da6c8d2f8096ec743d071951be73b4a8bc7b3e51d9a6625d63644f90ffeedb
DEST="public/modeles/detourage/${NAME}.onnx"

mkdir -p "$(dirname "$DEST")"
if [ -f "$DEST" ] && echo "${SHA256}  ${DEST}" | sha256sum -c --status; then
  echo "Modèle de détourage déjà présent : $DEST"
  exit 0
fi
curl -fsSL --retry 4 --retry-delay 5 -o "${DEST}.part" "$URL"
echo "${SHA256}  ${DEST}.part" | sha256sum -c --status || { rm -f "${DEST}.part"; echo "Empreinte du modèle incorrecte" >&2; exit 1; }
mv "${DEST}.part" "$DEST"
echo "Modèle de détourage : $DEST"
