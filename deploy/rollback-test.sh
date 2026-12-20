#!/usr/bin/env bash
# Retour arrière sur TEST vers la dernière version précédemment validée.
#
# Mêmes variables et mêmes garde-fous que deploy-test.sh (environnement, URL,
# base, chemin, marqueur), plus une sauvegarde vérifiée avant la bascule.
# La cible est choisie dans releases/BONNES (versions ayant passé les contrôles
# après déploiement), jamais simplement « le dossier le plus récent ».
# Le schéma n'est pas modifié : les migrations sont additives et la compatibilité
# du code N-1 avec le schéma N est testée en CI (scripts/check-n-minus-1.sh).
#
# Usage : deploy/rollback-test.sh [version]   (sans argument : dernière bonne version ≠ active)
set -euo pipefail
source "$(dirname "$0")/lib-test.sh"

check_local_target
TARGET="${1:-}"

remote "${TARGET:-auto}" <<'REMOTE'
WANTED="$5"
check_remote_target

CURRENT="$(basename "$(readlink -f "$BASE/current")")"
[[ -f "$BASE/releases/BONNES" ]] || die "Aucune version validée enregistrée."
if [[ "$WANTED" == "auto" ]]; then
  TARGET="$(tac "$BASE/releases/BONNES" | grep -vx "$CURRENT" | while read -r r; do [[ -d "$BASE/releases/$r" ]] && { echo "$r"; break; }; done || true)"
else
  grep -qx "$WANTED" "$BASE/releases/BONNES" || die "La version $WANTED n'a jamais été validée."
  TARGET="$WANTED"
fi
[[ -n "$TARGET" && -d "$BASE/releases/$TARGET" ]] || die "Aucune version validée disponible pour le retour arrière."
[[ "$TARGET" != "$CURRENT" ]] || die "La version $TARGET est déjà active."

DIR="$BASE/releases/$TARGET"
cd "$DIR"
php artisan config:clear >/dev/null
deploy_check
php artisan app:backup-db "$BASE/backups/$(date +%Y%m%d%H%M%S)-avant-retour-$TARGET.sql.gz"
php artisan config:cache && php artisan route:cache && php artisan view:cache

switch_to "$DIR"
if ! health_check; then
  switch_to "$BASE/releases/$CURRENT"
  journal "retour arrière vers $TARGET échoué au contrôle, $CURRENT conservée"
  die "Contrôle en échec : $CURRENT reste active."
fi
journal "retour arrière de $CURRENT vers $TARGET"
echo "Version active : $TARGET (précédente : $CURRENT)"
REMOTE
