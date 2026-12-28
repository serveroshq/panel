#!/bin/sh
# Turns the settings ServerOS generates into the ones OpenReply reads.
set -e
# The password is encoded, so one typed by hand can hold any character.
if [ -z "${DATABASE_URL:-}" ] && [ -n "${DB_PASSWORD:-}" ]; then
  DATABASE_URL="postgresql://openreply:$(node -p 'encodeURIComponent(process.env.DB_PASSWORD)')@db:5432/openreply"
  export DATABASE_URL
fi
# OpenReply wants 64 hex characters. The web app and worker derive the same key from one secret.
if [ -z "${ENCRYPTION_KEY:-}" ] && [ -n "${ENCRYPTION_SECRET:-}" ]; then
  ENCRYPTION_KEY=$(printf '%s' "$ENCRYPTION_SECRET" | sha256sum | cut -c1-64)
  export ENCRYPTION_KEY
fi
exec "$@"
