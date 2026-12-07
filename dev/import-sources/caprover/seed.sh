#!/bin/bash
# Seeds launchroom-dev-src-caprover through CapRover's own API (make seed-import-sources SRC=caprover),
# the calls its dashboard and one-click apps make: register, update, deploy
# with a captain-definition. Topology and test data: dev/import-sources/README.md.
#
# Runs once per install: a second run only prints the state. For a fresh seed:
# make down-import-sources SRC=caprover && make up-import-sources SRC=caprover.
set -euo pipefail
# shellcheck source=dev/import-sources/lib.sh
. /src/lib.sh
# shellcheck source=dev/import-sources/topology.sh
. /src/topology.sh

B=http://127.0.0.1:3000/api/v2
STATE="$STATE_DIR/caprover.env"

if [ -f "$STATE" ] && grep -q '^SEEDED=1$' "$STATE"; then
	log "already seeded ($STATE)"
	exit 0
fi

# login PASSWORD: prints a session token (POST /api/v2/login).
login() {
	curl -fsS -H 'x-namespace: captain' -H 'content-type: application/json' \
		-d "$(jq -n --arg p "$1" '{password:$p}')" "$B/login" | jq -r '.data.token // empty'
}

token="$(login "$CAPROVER_PASSWORD")"
fresh=""
if [ -z "$token" ]; then
	token="$(login captain42)"
	[ -n "$token" ] || die "neither the dev password nor CapRover's default logs in"
	fresh=1
fi

# call METHOD PATH [JSON]: CapRover answers 200 with {status, description, data}; 100/101 are success.
call() {
	local out
	out="$(curl -sS -X "$1" -H 'x-namespace: captain' -H "x-captain-auth: $token" -H 'content-type: application/json' \
		${3:+-d "$3"} "$B$2")"
	case "$(jq -r .status <<<"$out")" in 100 | 101) jq -c '.data // {}' <<<"$out" ;; *) die "$1 $2 failed: $(jq -r .description <<<"$out")" ;; esac
}

if [ -n "$fresh" ]; then
	call POST /user/changepassword "$(jq -n --arg n "$CAPROVER_PASSWORD" '{oldPassword:"captain42",newPassword:$n}')" >/dev/null
	token="$(login "$CAPROVER_PASSWORD")"
	[ -n "$token" ] || die "login with the dev password failed"
fi

log "root domain $CAPROVER_ROOT_DOMAIN"
call POST /user/system/changerootdomain "$(jq -n --arg d "$CAPROVER_ROOT_DOMAIN" '{rootDomain:$d,force:true}')" >/dev/null

log "project notes"
call GET /user/projects | jq -e '.projects[] | select(.name == "notes")' >/dev/null ||
	call POST /user/projects/register '{"name":"notes","description":"Notes app with its database"}' >/dev/null
project="$(call GET /user/projects | jq -r '.projects[] | select(.name == "notes") | .id')"
[ -n "$project" ] || die "project notes missing"

# app NAME PERSISTENT: register an app in the notes project.
app() {
	call GET /user/apps/appDefinitions | jq -e --arg a "$1" '.appDefinitions[] | select(.appName == $a)' >/dev/null && return
	call POST /user/apps/appDefinitions/register "$(jq -n --arg a "$1" --arg p "$project" --argjson d "$2" '{appName:$a,projectId:$p,hasPersistentData:$d}')" >/dev/null
}
# update JSON: the full app settings (POST /update replaces them).
update() { call POST /user/apps/appDefinitions/update "$1" >/dev/null; }
# deploy NAME IMAGE: deploy an image with a captain-definition, as a one-click app does.
deploy() {
	call POST "/user/apps/appData/$1" "$(jq -n --arg i "$2" '{captainDefinitionContent:({schemaVersion:2,imageName:$i}|tojson)}')" >/dev/null
}

pg_image="${LR_SRC_POSTGRES_IMAGE%@*}"
redis_image="${LR_SRC_REDIS_IMAGE%@*}"
app_image="${LR_SRC_APP_IMAGE%@*}"

# --- notes-db: the one-click Postgres (an ordinary app), port 5432 mapped to the server's 5435.
log "notes-db (one-click Postgres)"
app notes-db true
update "$(jq -n --arg p "$project" --arg pw "$NOTES_DB_PASSWORD" --argjson port "$CAPROVER_DB_HOST_PORT" '{
	appName:"notes-db", projectId:$p, instanceCount:1, notExposeAsWebApp:true, forceSsl:false, websocketSupport:false,
	captainDefinitionRelativeFilePath:"./captain-definition",
	envVars:[{key:"POSTGRES_USER",value:"notes"},{key:"POSTGRES_PASSWORD",value:$pw},{key:"POSTGRES_DB",value:"notes"}],
	volumes:[{containerPath:"/var/lib/postgresql/data",volumeName:"notes-db-data"}],
	ports:[{containerPort:5432,hostPort:$port}], description:"Postgres (one-click app)"}')"
deploy notes-db "$pg_image"

# --- notes-cache: the one-click Redis, no port mapping.
log "notes-cache (one-click Redis)"
app notes-cache true
update "$(jq -n --arg p "$project" --arg pw "$NOTES_REDIS_PASSWORD" '{
	appName:"notes-cache", projectId:$p, instanceCount:1, notExposeAsWebApp:true, forceSsl:false, websocketSupport:false,
	captainDefinitionRelativeFilePath:"./captain-definition",
	envVars:[{key:"REDIS_PASSWORD",value:$pw}],
	volumes:[{containerPath:"/data",volumeName:"notes-cache-data"}], ports:[]}')"
deploy notes-cache "$redis_image"

# --- notes-web: an image app with a custom domain, a named volume and a host path.
# DATABASE_URL uses the pre-1.15 service name (srv-captain--notes-db), which still resolves.
log "notes-web"
app notes-web true
update "$(jq -n --arg p "$project" --arg pw "$NOTES_DB_PASSWORD" --arg rpw "$NOTES_REDIS_PASSWORD" --arg s "$NOTES_SESSION_SECRET" '{
	appName:"notes-web", projectId:$p, instanceCount:1, notExposeAsWebApp:false, forceSsl:false, websocketSupport:true,
	containerHttpPort:80, captainDefinitionRelativeFilePath:"./captain-definition",
	envVars:[
		{key:"DATABASE_URL",value:("postgres://notes:" + $pw + "@srv-captain--notes-db:5432/notes")},
		{key:"REDIS_URL",value:("redis://:" + $rpw + "@notes-cache:6379")},
		{key:"SESSION_SECRET",value:$s},
		{key:"APP_ENV",value:"production"}],
	volumes:[{containerPath:"/app/uploads",volumeName:"notes-uploads"},{containerPath:"/app/media",hostPath:"/srv/notes-media"}],
	ports:[]}')"
deploy notes-web "$app_image"
for d in notes.example.com www.notes.example.com; do
	call GET /user/apps/appDefinitions | jq -e --arg d "$d" '.appDefinitions[] | select(.appName == "notes-web") | .customDomain[] | select(.publicDomain == $d)' >/dev/null ||
		call POST /user/apps/appDefinitions/customdomain "$(jq -n --arg d "$d" '{appName:"notes-web",customDomain:$d}')" >/dev/null
done

# --- notes-worker: deployed from git (the push webhook's repository), never built here.
log "notes-worker (git, not deployed)"
app notes-worker false
update "$(jq -n --arg p "$project" '{
	appName:"notes-worker", projectId:$p, instanceCount:2, notExposeAsWebApp:true, forceSsl:false, websocketSupport:false,
	captainDefinitionRelativeFilePath:"./captain-definition",
	appPushWebhook:{repoInfo:{repo:"http://git-fixtures:8080/node-hello.git",branch:"main",user:"launchroom-dev",password:"launchroom-dev-secret"}},
	envVars:[{key:"QUEUE",value:"default"}], volumes:[], ports:[]}')"

log "waiting for notes-db"
wait_for 180 "notes-db" sh -c 'docker ps -q --filter name=notes-db --filter status=running | grep -q .'
pg="$(docker ps -q --filter name=notes-db --filter status=running | head -n1)"
wait_for 120 "Postgres in notes-db" docker exec "$pg" pg_isready -U notes -d notes
docker exec -i "$pg" psql -v ON_ERROR_STOP=1 -q -U notes -d notes < /src/data/notes.sql

umask 077
printf "CAPROVER_URL=http://launchroom-dev-src-caprover:3000\nCAPROVER_PASSWORD='%s'\nCAPROVER_PROJECT_ID='%s'\nSEEDED=1\n" "$CAPROVER_PASSWORD" "$project" > "$STATE"
log "seeded"
