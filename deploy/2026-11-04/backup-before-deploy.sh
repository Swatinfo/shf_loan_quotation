#!/usr/bin/env bash
#
# SHF release 2026-11-04 — BACKUP before deploy. Run ON THE SERVER, BEFORE deploy.sh.
#
# Backs up:
#   1. Every LIVE file this release will overwrite (list = MANIFEST.txt beside this script)
#   2. The MySQL database (credentials read from the project's .env)   — skip with --no-db
#   3. The live .env (it is never overwritten, but a copy is cheap insurance)
# and records which files are NEW in this release (needed for rollback).
#
# Usage (from anywhere):
#   bash deploy/2026-11-04/backup-before-deploy.sh                  # project root = two levels up
#   bash backup-before-deploy.sh /home/user/public_html             # explicit project root
#   bash backup-before-deploy.sh --no-db                            # files only
#
# Env overrides: BACKUP_DIR (default: $HOME/shf-backups)
#
# Output: $BACKUP_DIR/shf-pre-deploy-<stamp>/
#           files.tar.gz      overwritten files (restore: tar -xzf files.tar.gz -C <root>)
#           new-files.txt     files that did not exist on live (delete these to roll back)
#           database.sql.gz   mysqldump of the app DB
#           env.backup        copy of .env
#
set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "$0")" && pwd)"
MANIFEST="$SCRIPT_DIR/MANIFEST.txt"
DO_DB=1
ROOT=""
for arg in "$@"; do
  case "$arg" in
    --no-db) DO_DB=0 ;;
    *) ROOT="$arg" ;;
  esac
done
ROOT="${ROOT:-$(cd "$SCRIPT_DIR/../.." && pwd)}"
ROOT="$(cd "$ROOT" && pwd)"

[ -f "$ROOT/artisan" ] || { echo "ERROR: '$ROOT' is not the Laravel project root (no artisan)."; exit 1; }
[ -f "$MANIFEST" ]     || { echo "ERROR: MANIFEST.txt not found beside this script."; exit 1; }

STAMP="$(date +%Y%m%d-%H%M%S)"
BACKUP_DIR="${BACKUP_DIR:-$HOME/shf-backups}"
OUT="$BACKUP_DIR/shf-pre-deploy-$STAMP"
mkdir -p "$OUT"

EXISTING="$OUT/existing-files.txt"
NEWFILES="$OUT/new-files.txt"
: > "$EXISTING"; : > "$NEWFILES"

cd "$ROOT"
while IFS= read -r f || [ -n "$f" ]; do
  f="${f%$'\r'}"
  [ -z "$f" ] && continue
  case "$f" in \#*) continue ;; esac
  if [ -f "$f" ]; then printf '%s\n' "$f" >> "$EXISTING"; else printf '%s\n' "$f" >> "$NEWFILES"; fi
done < "$MANIFEST"

# 1. Files
if [ -s "$EXISTING" ]; then
  tar -czf "$OUT/files.tar.gz" -T "$EXISTING"
  echo "  ✓ Files backed up : $(wc -l < "$EXISTING")  -> $OUT/files.tar.gz"
else
  echo "  ! No existing files to back up (unexpected — check the project root)."
fi
echo "  ✓ New in release  : $(wc -l < "$NEWFILES")  (listed in new-files.txt)"

# 2. .env + public/sw.js (deploy.sh bumps the version string in both)
cp -p .env "$OUT/env.backup" && echo "  ✓ .env copied"
[ -f public/sw.js ] && cp -p public/sw.js "$OUT/sw.js.backup" && echo "  ✓ public/sw.js copied"

# 3. Database
if [ "$DO_DB" -eq 1 ]; then
  envval() { grep -E "^$1=" .env | tail -1 | cut -d= -f2- | sed -e 's/^"//' -e 's/"$//' -e "s/^'//" -e "s/'$//"; }
  DB_HOST="$(envval DB_HOST)"; DB_PORT="$(envval DB_PORT)"
  DB_DATABASE="$(envval DB_DATABASE)"; DB_USERNAME="$(envval DB_USERNAME)"; DB_PASSWORD="$(envval DB_PASSWORD)"
  if ! command -v mysqldump >/dev/null 2>&1; then
    echo "  ! mysqldump not found — take the DB backup manually (cPanel / phpMyAdmin) BEFORE deploying."
    exit 2
  fi
  MYSQL_PWD="$DB_PASSWORD" mysqldump --single-transaction --routines --triggers \
      -h "${DB_HOST:-127.0.0.1}" -P "${DB_PORT:-3306}" -u "$DB_USERNAME" "$DB_DATABASE" \
      | gzip > "$OUT/database.sql.gz"
  # A failed dump leaves a tiny gzip — refuse to call that a backup.
  if [ "$(gzip -cd "$OUT/database.sql.gz" | head -c 4096 | wc -c)" -lt 1000 ]; then
    echo "  ✗ Database dump looks empty — check credentials. DO NOT deploy."
    exit 3
  fi
  echo "  ✓ Database dumped -> $OUT/database.sql.gz ($(du -h "$OUT/database.sql.gz" | cut -f1))"
else
  echo "  - Database backup skipped (--no-db). Make sure you have one!"
fi

# Marker that deploy.sh checks for.
echo "$OUT" > "$SCRIPT_DIR/.last-backup"

echo "-------------------------------------------------------------"
echo "Backup complete : $OUT"
echo "Next            : bash $SCRIPT_DIR/deploy.sh"
