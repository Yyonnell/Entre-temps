#!/usr/bin/env bash
# Compatibilité « code N-1 / schéma N » (retour arrière sans annuler les migrations).
#
# Prérequis : la base (variables DB_* / .env courants) est migrée avec le code
# actuel (schéma N), données de démonstration comprises.
# Le script extrait la version N-1 dans un dossier temporaire et y exécute
# `php artisan app:smoke` (lecture seule) contre ce schéma, sans migrer.
#
# Usage : scripts/check-n-minus-1.sh <référence git N-1>
set -euo pipefail

REF="${1:?Référence de la version N-1 requise}"
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
WT="$(mktemp -d)"
cleanup() { git -C "$ROOT" worktree remove --force "$WT" >/dev/null 2>&1 || rm -rf "$WT"; }
trap cleanup EXIT

git -C "$ROOT" worktree add --detach "$WT" "$REF" >/dev/null

if [[ ! -f "$WT/artisan" ]]; then
  echo "La version N-1 ($REF) ne contient pas encore l'application : contrôle sans objet."
  exit 0
fi

# Le contrôle lui-même est un outil de test : fourni à N-1 s'il n'y existe pas encore.
[[ -f "$WT/app/Console/Commands/Smoke.php" ]] || cp "$ROOT/app/Console/Commands/Smoke.php" "$WT/app/Console/Commands/Smoke.php"

if cmp -s "$ROOT/composer.lock" "$WT/composer.lock"; then
  # Copie (et non lien) : l'autoloader doit pointer vers le code N-1, pas vers le code actuel.
  cp -R "$ROOT/vendor" "$WT/vendor"
  (cd "$WT" && composer dump-autoload --no-interaction -q)
else
  (cd "$WT" && composer install --no-interaction --no-progress --prefer-dist -q)
fi

if cmp -s "$ROOT/package-lock.json" "$WT/package-lock.json" && [[ -d "$ROOT/public/build" ]]; then
  cp -R "$ROOT/public/build" "$WT/public/build"
else
  (cd "$WT" && npm ci --silent && npm run build --silent)
fi

[[ -f "$ROOT/.env" ]] && cp "$ROOT/.env" "$WT/.env"
mkdir -p "$WT/storage/framework/"{cache,sessions,views} "$WT/storage/logs"

echo "Code N-1 : $(git -C "$WT" log -1 --format='%h %s')"
echo "Schéma N : $(git -C "$ROOT" log -1 --format='%h %s')"
(cd "$WT" && php artisan app:smoke)
