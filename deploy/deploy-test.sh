#!/usr/bin/env bash
# Déploie un artefact sur le serveur TEST (Infomaniak) : « releases » + lien « current ».
#
# Variables requises (jamais dans le dépôt) :
#   DEPLOY_HOST         ex. compte@ssh.infomaniak.ch
#   DEPLOY_PATH         dossier parent du site sur le serveur (contient releases/, shared/, current)
#   EXPECT_APP_URL      URL de TEST, exactement https://test27.entretemps.ch
#   EXPECT_DB_DATABASE  nom attendu de la base TEST (doit contenir « test »)
# Usage : deploy/deploy-test.sh build/entre-temps-<version>.tar.gz
#
# Garde-fous, dans l'ordre ; le moindre échec arrête tout AVANT migration ou bascule :
#   1. cible locale = test, URL exacte https://test27.entretemps.ch (PROD refusée), base « …test… » ;
#   2. empreinte SHA-256 de l'artefact vérifiée après transfert ;
#   3. marqueur $DEPLOY_PATH/.entre-temps-cible contenant exactement « test » ;
#   4. shared/.env présent (droits 600) avec une APP_KEY valide ;
#   5. php artisan app:deploy-check : APP_ENV, APP_URL, base réellement connectée, chemin ;
#   6. sauvegarde vérifiée de la base (app:backup-db) ;
#   7. migrations additives, mise en cache, bascule atomique ;
#   8. contrôle /up et app:smoke ; en cas d'échec, retour automatique à la dernière version
#      validée ou, s'il n'y en a aucune (premier déploiement), retrait du site.
# Une version n'est inscrite dans releases/BONNES qu'après ces contrôles réussis :
# le retour arrière ne cible que ces versions.
set -euo pipefail
source "$(dirname "$0")/lib-test.sh"

ARTIFACT="${1:?Chemin de l artefact requis}"
[[ -f "$ARTIFACT" ]] || die "Artefact introuvable : $ARTIFACT"
check_local_target
SHA="$(sha256sum "$ARTIFACT" | cut -d' ' -f1)"
RELEASE="$(date +%Y%m%d%H%M%S)"

scp -q "$ARTIFACT" "$DEPLOY_HOST:$DEPLOY_PATH/incoming.tar.gz"

remote "$RELEASE" "$SHA" <<'REMOTE'
RELEASE="$5"; SHA="$6"; DIR="$BASE/releases/$RELEASE"
check_remote_target

echo "$SHA  $BASE/incoming.tar.gz" | sha256sum -c --quiet || die "Empreinte de l'artefact incorrecte."
mkdir -p "$DIR" "$BASE/shared/storage"/{app/private,framework/{cache,sessions,views},logs}
tar -xzf "$BASE/incoming.tar.gz" -C "$DIR" && rm -f "$BASE/incoming.tar.gz"
# Code lisible par le serveur web (umask 077 sinon : 403). Aucun secret dans la version :
# shared/.env (600) et shared/storage (700) restent privés, liés après ce chmod.
chmod -R u=rwX,go=rX "$DIR"
ln -sfn "$BASE/shared/.env" "$DIR/.env"
rm -rf "$DIR/storage" && ln -sfn "$BASE/shared/storage" "$DIR/storage"
trap 'echo "Échec : version $RELEASE abandonnée, version active inchangée."; rm -rf "$DIR"' ERR

cd "$DIR"
deploy_check
php artisan app:backup-db "$BASE/backups/$RELEASE-avant-migration.sql.gz"
php artisan migrate --force
php artisan config:cache && php artisan route:cache && php artisan view:cache
trap - ERR

# Version de repli : la dernière version validée encore présente (jamais une version non validée).
PREVIOUS=""
if [[ -f "$BASE/releases/BONNES" ]]; then
  PREVIOUS="$(tac "$BASE/releases/BONNES" | while read -r r; do [[ -d "$BASE/releases/$r" ]] && { echo "$r"; break; }; done || true)"
fi

switch_to "$DIR"
if ! health_check; then
  echo "Contrôle après bascule en échec." >&2
  if [[ -n "$PREVIOUS" ]]; then
    switch_to "$BASE/releases/$PREVIOUS"
    echo "Retour automatique à $PREVIOUS (dernière version validée)." >&2
    journal "déploiement $RELEASE échoué au contrôle, retour à $PREVIOUS"
  else
    # Premier déploiement : aucune version validée vers laquelle revenir.
    # Le site est retiré (lien current supprimé) plutôt que laissé dans un état défaillant.
    rm -f "$BASE/current"
    echo "Aucune version validée antérieure : site retiré (lien current supprimé)." >&2
    echo "Diagnostic : $DIR/storage/logs (version conservée) ; corriger puis redéployer." >&2
    journal "premier déploiement $RELEASE échoué au contrôle, aucun repli possible, site retiré"
  fi
  exit 1
fi

echo "$RELEASE" >> "$BASE/releases/BONNES"
journal "déploiement $RELEASE réussi (artefact $SHA)"
prune_releases
prune_backups
echo "Version active : $RELEASE"
REMOTE
