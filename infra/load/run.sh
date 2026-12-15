#!/bin/sh
# EORA pilot load test (M7 A6): seeds the demo tenant once, then runs infra/load/pilot.js with k6 inside the load stack's
# network while sampling the memory and CPU of every container. Never point this at the operational server.
#   EORA_LOAD_ENV=<env file> sh infra/load/run.sh [minutes]          (results in infra/load/results/, not committed)
# The demo password is made once and kept in $EORA_LOAD_PASSWORD_FILE (default next to the env file); it is never printed.
set -eu
cd "$(dirname "$0")/../.."
: "${EORA_LOAD_ENV:?set EORA_LOAD_ENV to the load-test env file}"
minutes="${1:-10}"
tenant="${EORA_LOAD_TENANT:-load-test}"
k6_image="${EORA_K6_IMAGE:-grafana/k6:2.4.0}"
pass_file="${EORA_LOAD_PASSWORD_FILE:-$(dirname "$EORA_LOAD_ENV")/load-password}"
compose() { sh infra/load/compose.sh "$@"; }
local_artisan() { compose run --rm -T -e APP_ENV=local --entrypoint php db-migrate artisan "$@"; }

umask 077
[ -s "$pass_file" ] || printf 'Load-%s\n' "$(openssl rand -hex 12)" > "$pass_file"
password="$(cat "$pass_file")"

out="infra/load/results/$(date +%Y%m%d-%H%M)"
mkdir -p "$out"

# 1. demo data, once: the demo commands refuse a production environment, so they run as a one-off local container. The
# seed takes the password as an option, so it shows in the process list while it runs (a throwaway password, local only).
if ! local_artisan eora:demo:seed --code="$tenant" --password="$password" > "$out/seed.log" 2>&1; then
  echo "run: no new demo tenant (it exists already, or seeding failed: see $out/seed.log); continuing with what is there"
else
  local_artisan eora:demo:master --code="$tenant" --wait=300
  local_artisan eora:demo:stock --code="$tenant"
  local_artisan eora:demo:m4 --code="$tenant"
  local_artisan eora:demo:m5 --code="$tenant"
fi

# 2. the run, with a sample of every container's memory and CPU each 15 s
network="$(docker inspect "$(compose ps -q web)" -f '{{range $k, $v := .NetworkSettings.Networks}}{{$k}}{{end}}')"
( while :; do docker stats --no-stream --format '{{.Name}},{{.MemUsage}},{{.CPUPerc}}' | sed "s/^/$(date +%H:%M:%S),/"; sleep 15; done ) > "$out/stats.csv" &
sampler=$!
trap 'kill $sampler 2>/dev/null || true' EXIT
status=0
# the password reaches k6 from this shell's environment (-e NAME without a value), never as a visible argument
EORA_PASSWORD="$password" docker run --rm --network "$network" --cpus 0.5 -v "$PWD/infra/load:/scripts:ro" -v "$PWD/$out:/out" \
  -e EORA_BASE=http://web:3000 -e EORA_TENANT="$tenant" -e EORA_PASSWORD -e EORA_MINUTES="$minutes" -e EORA_SCALE="${EORA_SCALE:-1}" \
  "$k6_image" run --quiet --summary-export /out/summary.json /scripts/pilot.js > "$out/k6.txt" 2>&1 || status=$?
echo "run: results in $out (k6 exit $status)"
exit "$status"
