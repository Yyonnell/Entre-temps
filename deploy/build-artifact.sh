#!/usr/bin/env bash
# Construit l'artefact de déploiement : code + vendor (sans dépendances de dev) + assets compilés.
# Aucun secret : le fichier .env reste sur le serveur, hors des releases.
set -euo pipefail
cd "$(dirname "$0")/.."

VERSION="$(git rev-parse --short HEAD 2>/dev/null || date +%Y%m%d%H%M%S)"
OUT="build/entre-temps-${VERSION}.tar.gz"

npm ci
# Modèle libre du détourage local (décision 0029) : servi par l'application, empreinte vérifiée.
# ET_SANS_MODELE=1 (artefact publié par la CI sur le dépôt public) : le modèle n'est pas embarqué ;
# l'artefact destiné à l'hébergement est construit avec lui.
MODEL_EXCLUDE=()
if [ "${ET_SANS_MODELE:-0}" = 1 ]; then
  MODEL_EXCLUDE=(--exclude='./resources/modeles' --exclude='./public/modeles')
  echo "Artefact sans modèle de détourage (ET_SANS_MODELE=1)."
else
  scripts/fetch-cutout-model.sh
fi
npm run build
composer install --no-dev --prefer-dist --no-interaction --optimize-autoloader

mkdir -p build
tar --exclude-vcs \
    --exclude='./node_modules' --exclude='./tests' --exclude='./build' \
    --exclude='./storage' --exclude='./.env' --exclude='./.env.*' \
    --exclude='./playwright.config.ts' --exclude='./vitest.config.ts' \
    "${MODEL_EXCLUDE[@]}" \
    -czf "$OUT" .

echo "$VERSION" > build/VERSION
echo "Artefact : $OUT"
