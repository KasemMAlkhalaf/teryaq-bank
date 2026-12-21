#!/bin/sh
# Runs before every container command. Only the web container (ROLE=web) migrates and
# loads the demo data; the worker waits for it.
set -e
cd /app
if [ "${ROLE:-web}" = "web" ]; then
  python manage.py boot
else
  sleep "${WAIT_SECONDS:-30}"
fi
exec "$@"
