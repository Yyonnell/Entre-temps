#!/usr/bin/env bash
# Migrations « expand / contract » : une PR ne modifie jamais une migration déjà
# publiée et ses nouvelles migrations n'effacent ni ne renomment rien dans up().
# Une phase « contract » volontaire doit porter le marqueur : // contract: approuvé par Lionel
#
# Usage : scripts/check-migrations-additive.sh <référence de base>
set -euo pipefail

BASE="${1:?Référence de base requise}"
cd "$(dirname "$0")/.."
status=0

while IFS=$'\t' read -r change file; do
  [[ "$file" == database/migrations/*.php ]] || continue
  if [[ "$change" != A* ]]; then
    echo "✖ $file : migration déjà publiée modifiée ($change). Créer une nouvelle migration."
    status=1
    continue
  fi
  grep -q '// contract: approuvé par Lionel' "$file" && { echo "• $file : phase contract approuvée."; continue; }
  up="$(awk '/function up\(/{f=1} /function down\(/{f=0} f' "$file")"
  if grep -nE 'dropColumn|dropIfExists|Schema::drop|renameColumn|Schema::rename|->change\(\)|dropForeign|dropPrimary|DROP |RENAME ' <<<"$up"; then
    echo "✖ $file : opération destructive dans up() (expand/contract)."
    status=1
  fi
done < <(git diff --name-status --no-renames "$BASE"...HEAD -- database/migrations)

[[ $status -eq 0 ]] && echo "✔ Migrations additives."
exit $status
