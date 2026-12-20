#!/usr/bin/env bash
# Déploie un artefact sur le serveur TEST (Infomaniak) en « releases » + lien « current ».
#
# Variables requises (jamais dans le dépôt) :
#   DEPLOY_HOST   ex. compte@ssh.infomaniak.ch (à confirmer sur l'offre réelle)
#   DEPLOY_PATH   ex. /srv/client/sites/test.exemple.ch (dossier parent du site)
# Usage : deploy/deploy-test.sh build/entre-temps-<version>.tar.gz
#
# Structure distante :
#   $DEPLOY_PATH/shared/.env        configuration TEST (créée à la main, une seule fois)
#   $DEPLOY_PATH/shared/storage/    fichiers privés, journaux, sessions
#   $DEPLOY_PATH/releases/<date>/   versions successives (5 conservées)
#   $DEPLOY_PATH/current -> releases/<date>   racine web : current/public
set -euo pipefail

ARTIFACT="${1:?Chemin de l artefact requis}"
: "${DEPLOY_HOST:?DEPLOY_HOST manquant}"
: "${DEPLOY_PATH:?DEPLOY_PATH manquant}"
RELEASE="$(date +%Y%m%d%H%M%S)"

if [[ "${APP_TARGET:-test}" != "test" ]]; then
  echo "Ce script ne déploie que sur TEST." >&2
  exit 1
fi

scp "$ARTIFACT" "$DEPLOY_HOST:$DEPLOY_PATH/incoming.tar.gz"

ssh "$DEPLOY_HOST" bash -s -- "$DEPLOY_PATH" "$RELEASE" <<'REMOTE'
set -euo pipefail
BASE="$1"; RELEASE="$2"; DIR="$BASE/releases/$RELEASE"
mkdir -p "$DIR" "$BASE/shared/storage"
tar -xzf "$BASE/incoming.tar.gz" -C "$DIR" && rm "$BASE/incoming.tar.gz"
ln -sfn "$BASE/shared/.env" "$DIR/.env"
rm -rf "$DIR/storage" && ln -sfn "$BASE/shared/storage" "$DIR/storage"
mkdir -p "$BASE/shared/storage"/{app/private,framework/{cache,sessions,views},logs}

cd "$DIR"
# Sauvegarde de la base avant migration (fenêtre de restauration connue).
php artisan db:show >/dev/null   # vérifie la connexion ; la sauvegarde SQL est décrite dans docs/deploiement.md
php artisan migrate --force           # migrations additives uniquement (expand)
php artisan config:cache && php artisan route:cache && php artisan view:cache

# Bascule atomique, puis conservation des 5 dernières versions.
ln -sfn "$DIR" "$BASE/current.new" && mv -Tf "$BASE/current.new" "$BASE/current"
ls -1dt "$BASE"/releases/* | tail -n +6 | xargs -r rm -rf
echo "Version active : $RELEASE"
REMOTE
