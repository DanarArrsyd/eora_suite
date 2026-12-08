#!/usr/bin/env bash
# Restore an EORA server backup (M6, doc 43, M6-D6: RTO 4 h). Recreates the database and the uploaded files from the
# backup, then the stack's bootstrap and migrations bring it to this checkout's schema. Needs this checkout to be the
# backup's commit or newer. Run inside WSL from the repository root:
#   bash scripts/server-restore.sh /mnt/e/eora-backup/eora-20261208-0200.daily.tar.gpg
# On a NEW machine: clone the repo, put the backup's server.env in place as .env first (`--extract-env` writes it),
# `docker compose up -d --build --wait`, then run this script.
set -euo pipefail
cd "$(dirname "$0")/.."

archive="${1:?usage: server-restore.sh <backup.tar.gpg> [--extract-env]}"
env_value() { grep -E "^$1=" .env 2>/dev/null | tail -1 | cut -d= -f2-; }
pass_file="$(env_value EORA_BACKUP_PASSPHRASE_FILE || true)"; pass_file="${pass_file:-$HOME/.eora-backup-passphrase}"
[ -s "$pass_file" ] || { echo "no passphrase file $pass_file" >&2; exit 1; }

work="$(mktemp -d)"; trap 'rm -rf "$work"' EXIT
umask 077
gpg --batch --quiet --decrypt --passphrase-file "$pass_file" "$archive" | tar xf - -C "$work"
cat "$work/MANIFEST"

if [ "${2:-}" = "--extract-env" ]; then
  [ -e .env ] && { echo ".env exists: move it away first" >&2; exit 1; }
  cp "$work/server.env" .env && echo "server .env restored from the backup; now: docker compose up -d --build --wait, then run this script again without --extract-env"
  exit 0
fi

project="$(env_value COMPOSE_PROJECT_NAME || true)"; project="${project:-eora}"
db="$(env_value EORA_DB_DATABASE || true)"; db="${db:-eora}"
db_user="$(env_value EORA_DB_USERNAME || true)"; db_user="${db_user:-eora}"

# the schema of the backup belongs to its commit: restore on that code or newer (the newer migrations then apply on
# top). Code older than the backup would run against a schema it does not know.
backup_commit="$(sed -n 's/^commit //p' "$work/MANIFEST")"
if [ -n "$backup_commit" ] && [ "$backup_commit" != unknown ] && ! git merge-base --is-ancestor "$backup_commit" HEAD 2>/dev/null; then
  echo "The backup was made on code commit $backup_commit, which this checkout does not contain." >&2
  echo "Check out that commit or a newer one (git fetch && git checkout main && git pull), rebuild, then restore again." >&2
  exit 1
fi

read -r -p "This REPLACES all EORA data on this machine with the backup above. Type RESTORE to continue: " answer
[ "$answer" = RESTORE ] || { echo "cancelled"; exit 1; }

# nothing writes while the data is replaced
docker compose stop cloudflared web api-web api import-worker scheduler delivery-worker outbox-relay pgbouncer 2>/dev/null || true
# the whole database is recreated from the backup (schema, data, grants, database settings): no object of a newer
# schema is left behind next to the backup's (pg_restore --clean would keep objects the archive does not name)
docker compose exec -T postgres dropdb -U "$db_user" --if-exists --force "$db"
docker compose exec -T postgres pg_restore -U "$db_user" -d postgres --create --disable-triggers --exit-on-error < "$work/eora.dump"
docker compose stop seaweedfs
docker run --rm -v "${project}_seaweeddata:/data" -v "$work:/backup:ro" alpine:3.22 sh -c 'rm -rf /data/* && tar xzf /backup/files.tar.gz -C /data'
# starting the stack re-runs the role/schema bootstrap and the migrations: a backup older than this code is brought
# up to the current schema the same way an update is
docker compose up -d --wait
# queued work lives in Redis, which a backup does not hold: open exports and imports of the restored database are
# queued again; imports whose worker was lost are recorded as failed (upload the file again)
docker compose exec -T scheduler php artisan eora:exports:resume --older-than=0
docker compose exec -T scheduler php artisan eora:imports:resume --older-than=0
# the ledger and the balances agree after the restore (BR-INV-11)
docker compose exec -T scheduler php artisan eora:inventory:verify-balances
echo "server-restore: done"
