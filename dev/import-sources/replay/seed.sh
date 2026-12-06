#!/bin/sh
# Seeds the dev replay database (launchroom-dev-src-replay-db) with the
# databases the hosted fixtures name, owned by their roles, and writes the
# Heroku Private Space database's dump for `pg:backups:url` (/files). Run by
# `make up-import-replay` inside the container. Idempotent: an existing
# database is left as it is.
set -eu

DATA=/src/data

# role database data-file
while read -r role db file; do
	[ -n "$role" ] || continue
	psql -v ON_ERROR_STOP=1 -U postgres -tAc "SELECT 1 FROM pg_roles WHERE rolname = '$role'" | grep -q 1 ||
		psql -v ON_ERROR_STOP=1 -U postgres -c "CREATE ROLE \"$role\" LOGIN"
	if ! psql -U postgres -tAc "SELECT 1 FROM pg_database WHERE datname = '$db'" | grep -q 1; then
		psql -v ON_ERROR_STOP=1 -U postgres -c "CREATE DATABASE \"$db\" OWNER \"$role\""
		psql -v ON_ERROR_STOP=1 -U "$role" -d "$db" -q -f "$DATA/$file"
		echo "seeded $db ($file) as $role"
	fi
done <<'LIST'
neondb_owner neondb shop.sql
netlifydb_owner netlify tools.sql
shop shop shop.sql
u7hk2b9d1x d4f8a1b2c3e5 acme.sql
u1st4g2b3c d9e8f7a6b5c4 acme.sql
upriv8a7b6 dpriv1a2b3c blog.sql
LIST

pg_dump -U postgres -Fc --no-owner -d dpriv1a2b3c -f /files/heroku-private.dump
echo "wrote /files/heroku-private.dump"
