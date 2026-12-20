#!/usr/bin/env sh
# Construit le validateur ETIF autonome (un seul fichier, schémas et dépendances inclus),
# exécutable avec Node.js 18 ou plus, sans `npm install`. Destiné à ChatGPT ou à Lionel.
# Usage : sh scripts/build-validator.sh [sortie]   (défaut : storage/validateur-etif.mjs)
set -eu
out="${1:-storage/validateur-etif.mjs}"
npx --yes esbuild@0.25.12 scripts/validate-import.mjs --bundle --platform=node --format=esm \
  --target=node18 --legal-comments=inline --outfile="$out"
echo "Validateur autonome : $out (usage : node $out <dossier.etimport>)"
