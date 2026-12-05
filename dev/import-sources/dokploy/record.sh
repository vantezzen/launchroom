#!/bin/bash
# Records the Dokploy API responses the importer reads into
# dashboard/tests/Fixtures/imports/dokploy (make seed-import-sources runs it
# after the seed). Walks the instance the way a reader does: project.all, then
# one .one call per service, plus domains, mounts, schedules, backups and
# servers. File names use the seeded names, not ids.
set -euo pipefail
# shellcheck source=dev/import-sources/lib.sh
. /src/lib.sh

STATE="$STATE_DIR/dokploy.env"
[ -f "$STATE" ] || die "not seeded yet (make seed-import-sources SRC=dokploy)"
# shellcheck disable=SC1090
. "$STATE"
B=http://127.0.0.1:3000/api
get() { curl -fsS -H "x-api-key: $DOKPLOY_API_KEY" "$B/$1"; }

rec_init dokploy "x-api-key: $DOKPLOY_API_KEY" "$B"

rec settings.getDokployVersion /settings.getDokployVersion
rec organization.all /organization.all
rec server.all /server.all
rec project.all /project.all
rec destination.all /destination.all

get project.all > /tmp/projects.json
for pid in $(jq -r '.[].projectId' /tmp/projects.json); do
	pname="$(jq -r --arg id "$pid" '.[] | select(.projectId == $id) | .name' /tmp/projects.json)"
	rec "project.one.$pname" "/project.one?projectId=$pid"
	rec "environment.byProjectId.$pname" "/environment.byProjectId?projectId=$pid"
	get "project.one?projectId=$pid" > /tmp/project.json
	for eid in $(jq -r '.environments[].environmentId' /tmp/project.json); do
		ename="$(jq -r --arg id "$eid" '.environments[] | select(.environmentId == $id) | .name' /tmp/project.json)"
		rec "environment.one.$pname.$ename" "/environment.one?environmentId=$eid"
	done

	for row in $(jq -r '.environments[].applications[] | "\(.applicationId)=\(.name)"' /tmp/project.json); do
		id="${row%%=*}" name="${row#*=}"
		rec "application.one.$name" "/application.one?applicationId=$id"
		rec "domain.byApplicationId.$name" "/domain.byApplicationId?applicationId=$id"
		rec "mounts.listByServiceId.$name" "/mounts.listByServiceId?serviceType=application&serviceId=$id"
		rec "schedule.list.$name" "/schedule.list?id=$id&scheduleType=application"
	done
	for row in $(jq -r '.environments[].compose[] | "\(.composeId)=\(.name)"' /tmp/project.json); do
		id="${row%%=*}" name="${row#*=}"
		rec "compose.one.$name" "/compose.one?composeId=$id"
		rec "compose.loadServices.$name" "/compose.loadServices?composeId=$id&type=cache"
		rec "domain.byComposeId.$name" "/domain.byComposeId?composeId=$id"
		rec "schedule.list.$name" "/schedule.list?id=$id&scheduleType=compose"
		for svc in $(get "compose.loadServices?composeId=$id&type=cache" | jq -r '.[]'); do
			rec "compose.loadMountsByService.$name.$svc" "/compose.loadMountsByService?composeId=$id&serviceName=$svc"
		done
	done
	for engine in postgres mysql mariadb mongo redis; do
		for row in $(jq -r --arg e "$engine" '.environments[][$e][]? | "\(.[$e + "Id"])=\(.name)"' /tmp/project.json); do
			id="${row%%=*}" name="${row#*=}"
			rec "$engine.one.$name" "/$engine.one?${engine}Id=$id"
			rec "mounts.listByServiceId.$name" "/mounts.listByServiceId?serviceType=$engine&serviceId=$id"
			get "$engine.one?${engine}Id=$id" > /tmp/db.json
			for bid in $(jq -r '.backups[]?.backupId' /tmp/db.json); do
				rec "backup.one.$name" "/backup.one?backupId=$bid"
				# The dump files of this backup (<prefix>/<appName>/), as the restore dialog lists them.
				search="$(jq -r --arg b "$bid" '(.backups[] | select(.backupId == $b) | .prefix) + "/" + .appName + "/"' /tmp/db.json)"
				dest="$(jq -r --arg b "$bid" '.backups[] | select(.backupId == $b) | .destinationId' /tmp/db.json)"
				rec "backup.listBackupFiles.$name" "/backup.listBackupFiles?destinationId=$dest&search=$search"
			done
		done
	done
done

for did in $(get destination.all | jq -r '.[].destinationId'); do
	dname="$(get "destination.one?destinationId=$did" | jq -r .name)"
	rec "destination.one.$dname" "/destination.one?destinationId=$did"
	rec "backup.listBackupFiles.$dname" "/backup.listBackupFiles?destinationId=$did&search=daily/"
done
rm -f /tmp/projects.json /tmp/project.json /tmp/db.json

rec_finish "$DOKPLOY_API_KEY"
