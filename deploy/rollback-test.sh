#!/usr/bin/env bash
# Revient à la version précédente sur TEST. Ne touche pas au schéma : les migrations
# étant additives (expand/contract), le code N-1 fonctionne avec le schéma N.
set -euo pipefail
: "${DEPLOY_HOST:?DEPLOY_HOST manquant}"
: "${DEPLOY_PATH:?DEPLOY_PATH manquant}"

ssh "$DEPLOY_HOST" bash -s -- "$DEPLOY_PATH" <<'REMOTE'
set -euo pipefail
BASE="$1"
CURRENT="$(readlink -f "$BASE/current")"
PREVIOUS="$(ls -1dt "$BASE"/releases/* | grep -v "^$CURRENT$" | head -n 1)"
[[ -n "$PREVIOUS" ]] || { echo "Aucune version précédente." >&2; exit 1; }
ln -sfn "$PREVIOUS" "$BASE/current.new" && mv -Tf "$BASE/current.new" "$BASE/current"
cd "$BASE/current" && php artisan config:cache && php artisan route:cache && php artisan view:cache
echo "Retour à : $(basename "$PREVIOUS")"
REMOTE
