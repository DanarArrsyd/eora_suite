#!/bin/sh
# docker compose for the load-test stack (M7 A6): the office server files plus infra/load/compose.load.yaml, project
# eora_load. EORA_LOAD_ENV names its env file (made once with scripts/ensure-server-env.sh, see docs/48-M7-LOAD-TEST.md).
#   sh infra/load/compose.sh up -d --build --wait
set -eu
cd "$(dirname "$0")/../.."
exec docker compose -p eora_load --env-file "${EORA_LOAD_ENV:?set EORA_LOAD_ENV to the load-test env file}" \
  -f compose.yaml -f compose.server.yaml -f infra/load/compose.load.yaml "$@"
