#!/bin/sh
# docker compose for the load-test stack (M7 A6): the office server files plus infra/load/compose.load.yaml, project
# eora_load. EORA_LOAD_ENV names its env file (made once with scripts/ensure-server-env.sh, see docs/48-M7-LOAD-TEST.md).
#   sh infra/load/compose.sh up -d --build --wait
# Safety: never the tunnel or the mailbox of the operational server, even with a copy of its .env (no profiles; a file
# with a tunnel token is refused).
set -eu
cd "$(dirname "$0")/../.."
: "${EORA_LOAD_ENV:?set EORA_LOAD_ENV to the load-test env file}"
if grep -Eq '^EORA_CLOUDFLARE_TUNNEL_TOKEN=.+' "$EORA_LOAD_ENV"; then
  echo "compose.sh: $EORA_LOAD_ENV holds a Cloudflare tunnel token; make a fresh env file for the load test" >&2
  exit 1
fi
COMPOSE_PROFILES= exec docker compose -p eora_load --env-file "${EORA_LOAD_ENV:?set EORA_LOAD_ENV to the load-test env file}" \
  -f compose.yaml -f compose.server.yaml -f infra/load/compose.load.yaml "$@"
