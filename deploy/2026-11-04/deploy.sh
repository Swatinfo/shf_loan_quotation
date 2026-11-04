#!/usr/bin/env bash
#
# SHF release 2026-11-04 — DEPLOY. Run ON THE SERVER, AFTER backup-before-deploy.sh.
#
# Steps: check backup → maintenance mode → unzip shf-changes-*.zip over the project root
#        → bump SHF_VERSION (.env) + SHF_SW_VERSION (public/sw.js) → migrate --force
#        → optimize:clear → access snapshot → site back up.
#
# Usage (from anywhere):
#   bash deploy/2026-11-04/deploy.sh                      # project root = two levels up
#   bash deploy.sh /home/user/public_html                 # explicit project root
#   bash deploy.sh --skip-backup-check                    # only if you backed up some other way
#
# Env overrides: PHP (default: php8.4)
#
set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "$0")" && pwd)"
PHP="${PHP:-php8.4}"
CHECK_BACKUP=1
ROOT=""
for arg in "$@"; do
  case "$arg" in
    --skip-backup-check) CHECK_BACKUP=0 ;;
    *) ROOT="$arg" ;;
  esac
done
ROOT="${ROOT:-$(cd "$SCRIPT_DIR/../.." && pwd)}"
ROOT="$(cd "$ROOT" && pwd)"

[ -f "$ROOT/artisan" ] || { echo "ERROR: '$ROOT' is not the Laravel project root (no artisan)."; exit 1; }
command -v "$PHP" >/dev/null 2>&1 || { echo "ERROR: '$PHP' not found. Set PHP=/path/to/php8.4"; exit 1; }
command -v unzip  >/dev/null 2>&1 || { echo "ERROR: unzip is not installed."; exit 1; }

ZIP="$(ls -t "$SCRIPT_DIR"/shf-changes-*.zip 2>/dev/null | head -1 || true)"
[ -n "$ZIP" ] || { echo "ERROR: no shf-changes-*.zip beside this script."; exit 1; }
unzip -tq "$ZIP" >/dev/null || { echo "ERROR: $ZIP is corrupt (re-upload it in binary mode)."; exit 1; }

if [ "$CHECK_BACKUP" -eq 1 ]; then
  BK="$(cat "$SCRIPT_DIR/.last-backup" 2>/dev/null || true)"
  if [ -z "$BK" ] || [ ! -s "$BK/files.tar.gz" ]; then
    echo "ERROR: no backup found. Run backup-before-deploy.sh first (or pass --skip-backup-check)."
    exit 1
  fi
  echo "  ✓ Backup found: $BK"
fi

cd "$ROOT"
V="$(date +%Y%m%d%H%M%S)"
echo "═══════════════════════════════════════"
echo "  SHF deploy 2026-11-04 — $(basename "$ZIP")"
echo "  Root: $ROOT   Version: $V"
echo "═══════════════════════════════════════"

on_error() {
  echo ""
  echo "✗ Deploy FAILED at line $1. The site is still in MAINTENANCE MODE."
  echo "  Fix the error and re-run this script, or roll back (see deploy.md §Rollback)."
}
trap 'on_error $LINENO' ERR

"$PHP" artisan down --retry=60 && echo "  ✓ Maintenance mode ON"

unzip -oq "$ZIP" -d "$ROOT"
echo "  ✓ Unzipped $(unzip -Z1 "$ZIP" | grep -vc '/$') files"

if grep -q '^SHF_VERSION=' .env; then
  sed -i "s/^SHF_VERSION=.*/SHF_VERSION=$V/" .env
else
  printf '\nSHF_VERSION=%s\n' "$V" >> .env
fi
echo "  ✓ .env SHF_VERSION=$V"
if [ -f public/sw.js ]; then
  sed -i -E "s/SHF_SW_VERSION = [\"'][^\"']*[\"']/SHF_SW_VERSION = \"$V\"/" public/sw.js
  echo "  ✓ public/sw.js SHF_SW_VERSION=$V"
fi

"$PHP" artisan optimize:clear >/dev/null && echo "  ✓ Caches cleared"
"$PHP" artisan migrate --force
echo "  ✓ Migrations done"
"$PHP" artisan optimize:clear >/dev/null

mkdir -p storage/app/access-snapshots
"$PHP" artisan hierarchy:access-snapshot --out="storage/app/access-snapshots/after-deploy-$V.json" >/dev/null \
  && echo "  ✓ Access snapshot: storage/app/access-snapshots/after-deploy-$V.json"

"$PHP" artisan up && echo "  ✓ Maintenance mode OFF"
trap - ERR

echo ""
echo "✅ Deployed. Now run the checks in deploy.md §6 and watch storage/logs/laravel.log."
