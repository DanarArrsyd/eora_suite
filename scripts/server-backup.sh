#!/usr/bin/env bash
# Daily backup of the EORA server (M6, doc 43, D-149 M6-D3/D5): the database (pg_dump, custom format), the uploaded
# files (SeaweedFS volume) and the server .env (its keys are needed to restore), packed into one archive, encrypted with
# a passphrase (gpg, AES-256), copied to the external disk and to the Google Drive folder, old copies pruned.
# Run inside WSL from the repository root (Task Scheduler at 02:00, docs/runbook/M6-SERVER-WINDOWS.md):
#   bash scripts/server-backup.sh
# Settings in .env: EORA_BACKUP_LOCAL_DIR, EORA_BACKUP_CLOUD_DIR (either may be empty, not both),
# EORA_BACKUP_PASSPHRASE_FILE (default ~/.eora-backup-passphrase), EORA_BACKUP_HEARTBEAT_URL (optional, M6-D7).
set -euo pipefail
cd "$(dirname "$0")/.."

env_value() { grep -E "^$1=" .env | tail -1 | cut -d= -f2-; }
local_dir="$(env_value EORA_BACKUP_LOCAL_DIR || true)"
cloud_dir="$(env_value EORA_BACKUP_CLOUD_DIR || true)"
pass_file="$(env_value EORA_BACKUP_PASSPHRASE_FILE || true)"; pass_file="${pass_file:-$HOME/.eora-backup-passphrase}"
heartbeat="$(env_value EORA_BACKUP_HEARTBEAT_URL || true)"
project="$(env_value COMPOSE_PROJECT_NAME || true)"; project="${project:-eora}"
db="$(env_value EORA_DB_DATABASE || true)"; db="${db:-eora}"
db_user="$(env_value EORA_DB_USERNAME || true)"; db_user="${db_user:-eora}"
keep_local_daily=14; keep_cloud_daily=7; keep_weekly=8

fail() { echo "server-backup: $*" >&2; [ -n "$heartbeat" ] && curl -fsS -m 10 "$heartbeat/fail" >/dev/null 2>&1 || true; exit 1; }
[ -n "$local_dir$cloud_dir" ] || fail "set EORA_BACKUP_LOCAL_DIR and/or EORA_BACKUP_CLOUD_DIR in .env"
[ -s "$pass_file" ] || fail "no passphrase file $pass_file (create it once, keep a copy outside this PC)"
# every target is checked before anything is dumped. The target is never created: an unplugged drive leaves
# /mnt/<letter> as a plain folder inside WSL and a copy there would "succeed" without reaching the disk.
for target in "$local_dir" "$cloud_dir"; do
  [ -n "$target" ] || continue
  case "$target" in
    /mnt/[a-z]/*) mountpoint -q "${target:0:6}" || fail "drive ${target:5:1}: is not connected (nothing mounted at ${target:0:6})" ;;
  esac
  [ -d "$target" ] && [ -w "$target" ] || fail "backup folder $target does not exist or is not writable (create it once on that drive)"
done

stamp="$(date +%Y%m%d-%H%M)"
work="$(mktemp -d)"; trap 'rm -rf "$work"' EXIT
umask 077

# 1. database: one consistent snapshot, custom format (pg_restore can restore all or part of it)
docker compose exec -T postgres pg_dump -U "$db_user" -d "$db" -Fc > "$work/eora.dump" || fail "pg_dump failed"
[ -s "$work/eora.dump" ] || fail "empty database dump"
# 2. uploaded files (import/export staging in SeaweedFS), read-only mount of the volume
docker run --rm -v "${project}_seaweeddata:/data:ro" alpine:3.22 tar czf - -C /data . > "$work/files.tar.gz" || fail "file volume copy failed"
# 3. the server .env: role passwords, signed-context and pepper keys — without them the dump cannot run
cp .env "$work/server.env"
# the code version the schema belongs to: a restore runs on this commit or a newer one, whose migrations then apply
commit="$(git rev-parse HEAD 2>/dev/null || echo unknown)"
printf 'eora backup %s\nproject %s database %s\ncommit %s\n' "$stamp" "$project" "$db" "$commit" > "$work/MANIFEST"

kind=daily; [ "$(date +%u)" = 7 ] && kind=weekly
name="eora-${stamp}.${kind}.tar.gpg"
tar cf - -C "$work" MANIFEST eora.dump files.tar.gz server.env \
  | gpg --batch --yes --quiet --symmetric --cipher-algo AES256 --passphrase-file "$pass_file" -o "$work/$name" \
  || fail "encryption failed"

prune() { # dir pattern keep
  { ls -1t "$1"/$2 2>/dev/null || true; } | tail -n +"$(( $3 + 1 ))" | while read -r old; do rm -f -- "$old"; done
}
copied=0
for target in "$local_dir" "$cloud_dir"; do
  [ -n "$target" ] || continue
  cp "$work/$name" "$target/$name.part" && mv "$target/$name.part" "$target/$name" || fail "copy to $target failed"
  copied=$((copied + 1))
done
[ -n "$local_dir" ] && { prune "$local_dir" 'eora-*.daily.tar.gpg' "$keep_local_daily"; prune "$local_dir" 'eora-*.weekly.tar.gpg' "$keep_weekly"; }
[ -n "$cloud_dir" ] && { prune "$cloud_dir" 'eora-*.daily.tar.gpg' "$keep_cloud_daily"; prune "$cloud_dir" 'eora-*.weekly.tar.gpg' "$keep_weekly"; }

size="$(du -h "$work/$name" | cut -f1)"
echo "server-backup: $name ($size) written to $copied place(s)"
[ -n "$heartbeat" ] && curl -fsS -m 10 "$heartbeat" >/dev/null 2>&1 || true
