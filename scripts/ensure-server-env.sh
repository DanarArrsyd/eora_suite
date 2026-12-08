#!/bin/sh
# Server .env for the office PC (M6, doc 43): creates ./.env when it is missing and adds any missing key, with fresh
# random secrets generated ON THE SERVER (never copied from a development machine). Never changes or prints an existing
# value. Site settings (public host, mail account, Cloudflare tunnel token) are left as empty placeholders to fill in.
# Usage (repository root, inside WSL): sh scripts/ensure-server-env.sh        (EORA_ENV_FILE=… to write another file)
set -eu
cd "$(dirname "$0")/.."
env_file="${EORA_ENV_FILE:-.env}"
umask 077
[ -f "$env_file" ] || : > "$env_file"
added=""

has() { grep -Eq "^$1=" "$env_file"; }
put() { printf '%s=%s\n' "$1" "$2" >> "$env_file"; added="$added $1"; }

# compose reads both files and the tunnel profile from here
has COMPOSE_FILE || put COMPOSE_FILE compose.yaml:compose.server.yaml
has COMPOSE_PROJECT_NAME || put COMPOSE_PROJECT_NAME eora
has EORA_DB_DATABASE || put EORA_DB_DATABASE eora
has EORA_DB_USERNAME || put EORA_DB_USERNAME eora

# secrets: role passwords 24 random bytes as hex; HMAC keys 32 bytes (D-055, D-B1-22); S3 key 10 / secret 24 bytes
for key in EORA_DB_PASSWORD EORA_DB_OWNER_PASSWORD EORA_DB_APP_PASSWORD EORA_DB_AUTH_WEB_PASSWORD EORA_DB_AUTH_DELIVERY_PASSWORD \
           EORA_DB_PROVISIONER_PASSWORD EORA_DB_RELAY_PASSWORD EORA_CTX_KEY_KID1 EORA_PEPPER_KEY EORA_IMPORTS_KEY EORA_IMPORTS_SECRET; do
  bytes=24
  case "$key" in EORA_CTX_KEY_KID1|EORA_PEPPER_KEY) bytes=32 ;; EORA_IMPORTS_KEY) bytes=10 ;; esac
  has "$key" || put "$key" "$(openssl rand -hex "$bytes")"
done
has EORA_APP_KEY || put EORA_APP_KEY "base64:$(openssl rand -base64 32)"

# site settings: fill these in (runbook docs/runbook/M6-SERVER-WINDOWS.md)
has EORA_PUBLIC_HOST || put EORA_PUBLIC_HOST eora.kencomanufactur.co.id
has EORA_MAIL_HOST || put EORA_MAIL_HOST smtp.hostinger.com
has EORA_MAIL_PORT || put EORA_MAIL_PORT 465
has EORA_MAIL_SCHEME || put EORA_MAIL_SCHEME smtps
has EORA_MAIL_USERNAME || put EORA_MAIL_USERNAME ""
has EORA_MAIL_PASSWORD || put EORA_MAIL_PASSWORD ""
has EORA_CLOUDFLARE_TUNNEL_TOKEN || put EORA_CLOUDFLARE_TUNNEL_TOKEN ""
# empty until the tunnel exists; then COMPOSE_PROFILES=tunnel
has COMPOSE_PROFILES || put COMPOSE_PROFILES ""

echo "ensure-server-env: ${added:- nothing missing}"
for key in EORA_MAIL_USERNAME EORA_MAIL_PASSWORD; do
  grep -Eq "^${key}=.+" "$env_file" || echo "  fill in ${key} in ${env_file} before starting (the mailbox for EORA's emails)"
done
