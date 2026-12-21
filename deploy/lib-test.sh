#!/usr/bin/env bash
# Fonctions communes à deploy-test.sh et rollback-test.sh. TEST uniquement.

die() { echo "✖ $*" >&2; exit 1; }

# Seule URL de TEST admise (versionnée : la changer passe par une PR).
# PRODUCTION (entretemps.ch, www.entretemps.ch) est explicitement refusée.
readonly TEST_APP_URL="https://test27.entretemps.ch"

# Contrôles côté poste de travail, avant toute connexion au serveur.
check_local_target() {
  [[ "${APP_TARGET:-test}" == "test" ]] || die "Ces scripts ne visent que TEST."
  : "${DEPLOY_HOST:?DEPLOY_HOST manquant}"
  : "${DEPLOY_PATH:?DEPLOY_PATH manquant}"
  : "${EXPECT_APP_URL:?EXPECT_APP_URL manquant}"
  : "${EXPECT_DB_DATABASE:?EXPECT_DB_DATABASE manquant}"
  case "${EXPECT_APP_URL%/}" in
    https://entretemps.ch|https://www.entretemps.ch|http://*) die "URL de PRODUCTION ou non chiffrée refusée : $EXPECT_APP_URL" ;;
  esac
  [[ "$EXPECT_APP_URL" == "$TEST_APP_URL" ]] || die "EXPECT_APP_URL doit valoir exactement $TEST_APP_URL"
  [[ "$DEPLOY_PATH" != *..* ]] || die "DEPLOY_PATH ne doit pas contenir « .. »."
  [[ "$EXPECT_DB_DATABASE" == *test* ]] || die "EXPECT_DB_DATABASE doit désigner une base de TEST."
  [[ "$DEPLOY_PATH" == /* ]] || die "DEPLOY_PATH doit être absolu."
}

# Exécute un script distant ; les fonctions ci-dessous y sont transmises.
# Arguments distants : $1 BASE, $2 URL, $3 BASE DE DONNÉES, $4 libre, $5… paramètres du script.
remote() {
  { declare -f die check_remote_target deploy_check switch_to health_check journal prune_releases prune_backups
    echo 'set -Eeuo pipefail; BASE="$1"; EXPECT_APP_URL="$2"; EXPECT_DB_DATABASE="$3"; umask 077'
    cat; } | ssh "$DEPLOY_HOST" bash -s -- "$DEPLOY_PATH" "$EXPECT_APP_URL" "$EXPECT_DB_DATABASE" "-" "$@"
}

# --- Fonctions exécutées sur le serveur ---

check_remote_target() {
  [[ -d "$BASE" ]] || die "Dossier $BASE absent."
  [[ "$(cat "$BASE/.entre-temps-cible" 2>/dev/null)" == "test" ]] || die "Marqueur $BASE/.entre-temps-cible ≠ « test » : ce dossier n'est pas TEST."
  [[ -f "$BASE/shared/.env" ]] || die "shared/.env absent."
  [[ "$(stat -c %a "$BASE/shared/.env")" == "600" ]] || die "shared/.env doit avoir les droits 600."
  grep -Eq '^APP_KEY=base64:[A-Za-z0-9+/]{43}=$' "$BASE/shared/.env" || die "APP_KEY absente ou invalide dans shared/.env (voir docs/deploiement.md)."
}

deploy_check() {
  php artisan app:deploy-check --env=test --url="$EXPECT_APP_URL" --database="$EXPECT_DB_DATABASE" --path="$BASE"
}

switch_to() {
  ln -sfn "$1" "$BASE/current.new" && mv -Tf "$BASE/current.new" "$BASE/current"
}

health_check() {
  sleep 2
  curl -fsS --max-time 20 "$EXPECT_APP_URL/up" >/dev/null && (cd "$BASE/current" && php artisan app:smoke)
}

journal() {
  echo "$(date -Iseconds) $*" >> "$BASE/deploiements.log"
}

# Conserve les 5 versions les plus récentes, ainsi que l'active et les 2 dernières bonnes.
prune_releases() {
  local keep; keep="$( (ls -1t "$BASE/releases" | grep -E '^[0-9]{14}$' | head -n 5; basename "$(readlink -f "$BASE/current")"; tail -n 2 "$BASE/releases/BONNES") | sort -u)"
  for r in $(ls -1 "$BASE/releases" | grep -E '^[0-9]{14}$'); do
    grep -qx "$r" <<<"$keep" || rm -rf "${BASE:?}/releases/$r"
  done
}

# Conserve les 10 dernières sauvegardes (la sauvegarde quotidienne Infomaniak reste la référence longue).
prune_backups() {
  ls -1t "$BASE/backups"/*.sql.gz 2>/dev/null | tail -n +11 | while read -r f; do rm -f "$f" "$f.sha256"; done
}
