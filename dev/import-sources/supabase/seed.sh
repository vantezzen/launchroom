#!/bin/sh
# Seeds the dev Supabase "cloud" database (launchroom-dev-src-supabase-db):
# the auth and storage schemas the template's GoTrue and storage-api create
# (data/supabase-platform.sql), a user's project (data/supabase.sql) and the
# temporary login role tests/Fixtures/imports/supabase/login-role.json hands
# out, as Supabase's pooler sees it (`<role>.<project ref>`). Run by
# `make up-import-supabase` inside the container. Idempotent: a seeded
# database is left as it is.
set -eu

export PGPASSWORD="$POSTGRES_PASSWORD"
PSQL="psql -X -v ON_ERROR_STOP=1 -h localhost -U supabase_admin -d postgres"
LOGIN='cli_login_postgres.qwkzrtbnvxlmhpjdfgsa'

if $PSQL -tAc "SELECT 1 FROM pg_roles WHERE rolname = '$LOGIN'" | grep -q 1; then
	echo "already seeded"
	exit 0
fi

$PSQL -q -f /src/data/supabase-platform.sql
$PSQL -q -f /src/data/supabase.sql
$PSQL -c "CREATE ROLE \"$LOGIN\" LOGIN PASSWORD 'Dev-supa-login-7c2e9f41' IN ROLE supabase_read_only_user"
echo "seeded the Supabase project and its login role"
