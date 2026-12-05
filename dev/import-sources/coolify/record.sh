#!/bin/bash
# Records the Coolify API responses the importer reads into
# dashboard/tests/Fixtures/imports/coolify (make seed-import-sources runs it
# after the seed), with the token the importer asks users for (read,
# read:sensitive). File names use the seeded names, not uuids.
set -euo pipefail
# shellcheck source=dev/import-sources/lib.sh
. /src/lib.sh

STATE="$STATE_DIR/coolify.env"
[ -f "$STATE" ] || die "not seeded yet (make seed-import-sources SRC=coolify)"
# shellcheck disable=SC1090
. "$STATE"
B=http://127.0.0.1:8000/api/v1
get() { curl -fsS -H "Authorization: Bearer $COOLIFY_API_TOKEN" -H 'accept: application/json' "$B$1"; }

rec_init coolify "Authorization: Bearer $COOLIFY_API_TOKEN" "$B"

rec version /version
rec team /team
rec teams /teams
rec servers /servers
rec resources /resources
rec projects /projects
rec applications /applications
rec databases /databases
rec services /services
rec s3-storages /s3-storages

for server in $(get /servers | jq -r '.[].uuid'); do
	name="$(get "/servers/$server" | jq -r .name)"
	rec "servers.$name" "/servers/$server"
	rec "servers.$name.resources" "/servers/$server/resources"
	rec "servers.$name.domains" "/servers/$server/domains"
done

for project in $(get /projects | jq -r '.[].uuid'); do
	pname="$(get "/projects/$project" | jq -r .name)"
	rec "projects.$pname" "/projects/$project"
	rec "projects.$pname.environments" "/projects/$project/environments"
	rec "projects.$pname.envs" "/projects/$project/envs"
	for env in $(get "/projects/$project/environments" | jq -r '.[].name'); do
		rec "projects.$pname.$env" "/projects/$project/$env"
		rec "projects.$pname.$env.envs" "/projects/$project/environments/$env/envs"
	done
done

for row in $(get /applications | jq -r '.[] | "\(.uuid)=\(.name)"'); do
	id="${row%%=*}" name="${row#*=}"
	rec "applications.$name" "/applications/$id"
	rec "applications.$name.envs" "/applications/$id/envs"
	rec "applications.$name.storages" "/applications/$id/storages"
	rec "applications.$name.scheduled-tasks" "/applications/$id/scheduled-tasks"
done

for row in $(get /databases | jq -r '.[] | "\(.uuid)=\(.name)"'); do
	id="${row%%=*}" name="${row#*=}"
	rec "databases.$name" "/databases/$id"
	rec "databases.$name.envs" "/databases/$id/envs"
	rec "databases.$name.storages" "/databases/$id/storages"
	rec "databases.$name.backups" "/databases/$id/backups"
	for backup in $(get "/databases/$id/backups" | jq -r '.[].uuid'); do
		rec "databases.$name.backups.executions" "/databases/$id/backups/$backup/executions"
	done
done

for row in $(get /services | jq -r '.[] | "\(.uuid)=\(.name)"'); do
	id="${row%%=*}" name="${row#*=}"
	rec "services.$name" "/services/$id"
	rec "services.$name.envs" "/services/$id/envs"
	rec "services.$name.storages" "/services/$id/storages"
	rec "services.$name.scheduled-tasks" "/services/$id/scheduled-tasks"
done

for row in $(get /s3-storages | jq -r '.[] | "\(.uuid)=\(.name)"'); do
	id="${row%%=*}" name="${row#*=}"
	rec "s3-storages.$name" "/s3-storages/$id"
done

rec_finish "$COOLIFY_API_TOKEN"
