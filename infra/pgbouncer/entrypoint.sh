#!/bin/sh
# Writes the auth file from the environment at start (never baked into the image); only the pooled runtime roles.
set -eu
umask 077
: "${EORA_DB_APP_PASSWORD:?}"
printf '"%s" "%s"\n' eora_app "$EORA_DB_APP_PASSWORD" > /tmp/userlist.txt
# a container killed hard (power loss, Docker stopped) keeps its old pid file; this is PID 1 and the only instance, so it
# never belongs to a running pgbouncer and is removed before the start
rm -f /tmp/pgbouncer.pid
exec pgbouncer /etc/pgbouncer/pgbouncer.ini
