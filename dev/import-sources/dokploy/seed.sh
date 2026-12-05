#!/bin/bash
# Seeds launchroom-dev-src-dokploy through Dokploy's own API (make seed-import-sources).
# Topology and test data: dev/import-sources/README.md. Every password is a
# fixed, fake dev value, so the recorded fixtures stay stable and consistent.
#
# Runs once per install: a second run only prints the state. For a fresh seed:
# make down-import-sources SRC=dokploy && make up-import-sources SRC=dokploy.
set -euo pipefail
# shellcheck source=dev/import-sources/lib.sh
. /src/lib.sh
# shellcheck source=dev/import-sources/topology.sh
. /src/topology.sh

B=http://127.0.0.1:3000
ORIGIN="origin: http://127.0.0.1:3000"
STATE="$STATE_DIR/dokploy.env"

if [ -f "$STATE" ] && grep -q '^SEEDED=1$' "$STATE"; then
	log "already seeded ($STATE)"
	exit 0
fi

# --- Owner account and API key -------------------------------------------
# The first sign-up becomes the owner of "My Organization" (what the setup
# page does); the key is created with the session, like Settings > Profile >
# API keys, bound to that organization. Without rateLimitEnabled:false the
# key gets better-auth's default limit (10 requests a day); the UI sends false.
jar="$(mktemp)"
trap 'rm -f "$jar"' EXIT
curl -fsS -o /dev/null -H "$ORIGIN" -H 'content-type: application/json' \
	-d "$(jq -n --arg e "$DOKPLOY_OWNER_EMAIL" --arg p "$DOKPLOY_OWNER_PASSWORD" '{email:$e,password:$p,name:"Dev",lastName:"Owner"}')" \
	"$B/api/auth/sign-up/email" 2>/dev/null || true
curl -fsS -c "$jar" -o /dev/null -H "$ORIGIN" -H 'content-type: application/json' \
	-d "$(jq -n --arg e "$DOKPLOY_OWNER_EMAIL" --arg p "$DOKPLOY_OWNER_PASSWORD" '{email:$e,password:$p}')" \
	"$B/api/auth/sign-in/email" || die "sign-in failed"
org="$(curl -fsS -b "$jar" "$B/api/organization.all" | jq -r '.[0].id')"
key="$(curl -fsS -b "$jar" -H 'content-type: application/json' \
	-d "$(jq -n --arg o "$org" '{name:"launchroom-dev",metadata:{organizationId:$o},rateLimitEnabled:false}')" \
	"$B/api/user.createApiKey" | jq -r '.key // .apiKey.key // empty')"
[ -n "$key" ] || die "could not create an API key"
umask 077
printf "DOKPLOY_URL=http://launchroom-dev-src-dokploy:3000\nDOKPLOY_API_KEY='%s'\nDOKPLOY_ORGANIZATION_ID='%s'\n" "$key" "$org" > "$STATE"
log "API key written to dev/import-sources/.state/dokploy.env"

# --- API helpers ----------------------------------------------------------
# post PROCEDURE JSON: a tRPC mutation over Dokploy's REST mapping.
post() {
	local out
	out="$(curl -sS -w '\n%{http_code}' -H "x-api-key: $key" -H 'content-type: application/json' -d "$2" "$B/api/$1")"
	case "${out##*$'\n'}" in 2??) printf '%s' "${out%$'\n'*}" ;; *) die "$1 failed: ${out%$'\n'*}" ;; esac
}
get() { curl -fsS -H "x-api-key: $key" "$B/api/$1"; }

# project NAME DESCRIPTION ENV: creates a project; prints "projectId environmentId".
project() {
	local out
	out="$(post project.create "$(jq -n --arg n "$1" --arg d "$2" --arg e "$3" '{name:$n,description:$d,env:$e}')")"
	local pid
	pid="$(jq -r '.project.projectId // .projectId' <<<"$out")"
	printf '%s %s\n' "$pid" "$(get "project.one?projectId=$pid" | jq -r '.environments[] | select(.isDefault) | .environmentId')"
}

# task_container APPNAME: the running container of a Swarm service.
task_container() {
	local c=""
	for _ in $(seq 1 90); do
		c="$(docker ps -q -f "name=^$1\." -f status=running | head -n1)"
		[ -n "$c" ] && { echo "$c"; return; }
		sleep 2
	done
	die "no running container for $1"
}

# --- shop ---------------------------------------------------------------
log "project shop"
read -r shop_project shop_env < <(project shop "Storefront and its workers" "SUPPORT_EMAIL=help@shop.example
STORE_CURRENCY=EUR")

shop_db="$(post postgres.create "$(jq -n --arg env "$shop_env" --arg app "$DOKPLOY_SHOP_DB_APPNAME" --arg pw "$SHOP_DB_PASSWORD" --arg img "${LR_SRC_POSTGRES_IMAGE%@*}" \
	'{name:"shop-db",appName:$app,databaseName:"shop",databaseUser:"shop",databasePassword:$pw,dockerImage:$img,environmentId:$env,description:"Main Postgres (shop and blog)"}')" | jq -r .postgresId)"
[ "$shop_db" != null ] || shop_db="$(get "project.one?projectId=$shop_project" | jq -r '.environments[0].postgres[0].postgresId')"
post postgres.saveExternalPort "$(jq -n --arg id "$shop_db" --argjson port "$DOKPLOY_SHOP_DB_EXTERNAL_PORT" '{postgresId:$id,externalPort:$port}')" >/dev/null
post postgres.deploy "$(jq -n --arg id "$shop_db" '{postgresId:$id}')" >/dev/null
db_host="$(get "postgres.one?postgresId=$shop_db" | jq -r .appName)"

shop_redis="$(post redis.create "$(jq -n --arg env "$shop_env" --arg app "$DOKPLOY_SHOP_REDIS_APPNAME" --arg pw "$SHOP_REDIS_PASSWORD" --arg img "${LR_SRC_REDIS_IMAGE%@*}" \
	'{name:"shop-cache",appName:$app,databasePassword:$pw,dockerImage:$img,environmentId:$env}')" | jq -r .redisId)"
[ "$shop_redis" != null ] || shop_redis="$(get "project.one?projectId=$shop_project" | jq -r '.environments[0].redis[0].redisId')"
post redis.deploy "$(jq -n --arg id "$shop_redis" '{redisId:$id}')" >/dev/null
redis_host="$(get "redis.one?redisId=$shop_redis" | jq -r .appName)"

# app NAME APPNAME ENVIRONMENT DESCRIPTION: prints the applicationId.
app() {
	local out id
	out="$(post application.create "$(jq -n --arg n "$1" --arg a "$2" --arg env "$3" --arg d "$4" '{name:$n,appName:$a,environmentId:$env,description:$d}')")"
	id="$(jq -r '.applicationId // empty' <<<"$out")"
	[ -n "$id" ] || die "application.create returned no id: $out"
	echo "$id"
}
env_of() { post application.saveEnvironment "$(jq -n --arg id "$1" --arg env "$2" --arg ba "${3:-}" '{applicationId:$id,env:$env,buildArgs:$ba,buildSecrets:"",createEnvFile:true}')" >/dev/null; }
image_of() { post application.saveDockerProvider "$(jq -n --arg id "$1" --arg img "${LR_SRC_APP_IMAGE%@*}" '{applicationId:$id,dockerImage:$img,username:null,password:null,registryUrl:null}')" >/dev/null; }
domain() {
	post domain.create "$(jq -n --arg id "$1" --arg host "$2" --argjson port "$3" '{host:$host,applicationId:$id,port:$port,https:true,certificateType:"letsencrypt",path:"/",domainType:"application"}')" >/dev/null
}

shop_web="$(app shop-web "$DOKPLOY_SHOP_WEB_APPNAME" "$shop_env" "Storefront (Next.js)")"
post application.saveGitProvider "$(jq -n --arg id "$shop_web" '{applicationId:$id,customGitUrl:"http://git-fixtures:8080/node-hello.git",customGitBranch:"main",customGitBuildPath:"/",watchPaths:null,enableSubmodules:false}')" >/dev/null
post application.saveBuildType "$(jq -n --arg id "$shop_web" '{applicationId:$id,buildType:"nixpacks",dockerfile:null,dockerContextPath:null,dockerBuildStage:null,herokuVersion:null,railpackVersion:null,publishDirectory:null,isStaticSpa:null}')" >/dev/null
env_of "$shop_web" "DATABASE_URL=postgresql://shop:$SHOP_DB_PASSWORD@$db_host:5432/shop
REDIS_URL=redis://default:$SHOP_REDIS_PASSWORD@$redis_host:6379
SESSION_SECRET=$SHOP_SESSION_SECRET
SUPPORT_EMAIL=\${{project.SUPPORT_EMAIL}}
NODE_ENV=production
PORT=3000" "NEXT_PUBLIC_STORE_NAME=Dev Shop"
domain "$shop_web" shop.example.com 3000
domain "$shop_web" www.shop.example.com 3000
# Dokploy's "to-non-www" redirect preset.
post redirects.create "$(jq -n --arg id "$shop_web" '{applicationId:$id,regex:"^https?://www\\.(.+)",replacement:"https://${1}",permanent:true}')" >/dev/null

shop_worker="$(app shop-worker "$DOKPLOY_SHOP_WORKER_APPNAME" "$shop_env" "Order queue worker")"
image_of "$shop_worker"
env_of "$shop_worker" "DB_HOST=$db_host
DB_PORT=5432
DB_USER=shop
DB_PASSWORD=$SHOP_DB_PASSWORD
DB_NAME=shop
REDIS_URL=redis://default:$SHOP_REDIS_PASSWORD@$redis_host:6379
WORKER_CONCURRENCY=4"
post mounts.create "$(jq -n --arg id "$shop_worker" '{type:"volume",volumeName:"shop-uploads",mountPath:"/app/uploads",serviceType:"application",serviceId:$id}')" >/dev/null
post mounts.create "$(jq -n --arg id "$shop_worker" '{type:"file",filePath:"worker.json",content:"{\n  \"queues\": [\"orders\", \"emails\"]\n}\n",mountPath:"/etc/shop/worker.json",serviceType:"application",serviceId:$id}')" >/dev/null
post schedule.create "$(jq -n --arg id "$shop_worker" '{name:"nightly-cleanup",cronExpression:"0 3 * * *",command:"node scripts/cleanup.js --older-than 30d",shellType:"sh",scheduleType:"application",applicationId:$id,enabled:true,timezone:"Europe/Berlin"}')" >/dev/null
post application.deploy "$(jq -n --arg id "$shop_worker" '{applicationId:$id}')" >/dev/null

# --- blog: same Postgres server as shop, its own database and role ---------
log "project blog"
read -r _ blog_env < <(project blog "Company blog" "")
blog_web="$(app blog-web "$DOKPLOY_BLOG_WEB_APPNAME" "$blog_env" "Blog frontend")"
image_of "$blog_web"
env_of "$blog_web" "DATABASE_URL=postgresql://blog:$BLOG_DB_PASSWORD@$db_host:5432/blog?sslmode=disable
BLOG_TITLE=Dev Shop Blog"
domain "$blog_web" blog.example.com 80
post application.deploy "$(jq -n --arg id "$blog_web" '{applicationId:$id}')" >/dev/null

# --- tools: a compose stack with its own database -------------------------
log "project tools"
read -r _ tools_env < <(project tools "Internal tools" "")
compose_file="$(sed "s|@APP_IMAGE@|${LR_SRC_APP_IMAGE%@*}|; s|@POSTGRES_IMAGE@|${LR_SRC_POSTGRES_IMAGE%@*}|" /src/dokploy/tools-compose.yml)"
tools="$(post compose.create "$(jq -n --arg env "$tools_env" --arg app "$DOKPLOY_TOOLS_APPNAME" --arg f "$compose_file" \
	'{name:"tools-stack",appName:$app,environmentId:$env,composeType:"docker-compose",sourceType:"raw",composeFile:$f,description:"Status page and its database"}')" | jq -r .composeId)"
post compose.update "$(jq -n --arg id "$tools" --arg f "$compose_file" --arg env "TOOLS_DB_PASSWORD=$TOOLS_DB_PASSWORD
TOOLS_ADMIN_TOKEN=$TOOLS_ADMIN_TOKEN" '{composeId:$id,composeFile:$f,env:$env,sourceType:"raw"}')" >/dev/null
post domain.create "$(jq -n --arg id "$tools" '{host:"status.example.com",composeId:$id,serviceName:"app",port:80,https:true,certificateType:"letsencrypt",path:"/",domainType:"compose"}')" >/dev/null
post compose.deploy "$(jq -n --arg id "$tools" '{composeId:$id}')" >/dev/null
tools_host="$(get "compose.one?composeId=$tools" | jq -r .appName)"

# --- legacy: the other engines, created but never deployed ----------------
# (stopped databases are common; they give the readers every engine's shape
# without running them).
log "project legacy"
read -r _ legacy_env < <(project legacy "Old services, stopped" "")
post mysql.create "$(jq -n --arg env "$legacy_env" --arg pw "$LEGACY_MYSQL_PASSWORD" --arg root "$LEGACY_MYSQL_ROOT_PASSWORD" \
	'{name:"crm-mysql",appName:"crm-mysql",databaseName:"crm",databaseUser:"crm",databasePassword:$pw,databaseRootPassword:$root,dockerImage:"mysql:8.4",environmentId:$env}')" >/dev/null
post mariadb.create "$(jq -n --arg env "$legacy_env" --arg pw "$LEGACY_MARIADB_PASSWORD" --arg root "$LEGACY_MARIADB_ROOT_PASSWORD" \
	'{name:"wiki-mariadb",appName:"wiki-mariadb",databaseName:"wiki",databaseUser:"wiki",databasePassword:$pw,databaseRootPassword:$root,dockerImage:"mariadb:11.4",environmentId:$env}')" >/dev/null
post mongo.create "$(jq -n --arg env "$legacy_env" --arg pw "$LEGACY_MONGO_PASSWORD" \
	'{name:"events-mongo",appName:"events-mongo",databaseUser:"events",databasePassword:$pw,dockerImage:"mongo:7.0",environmentId:$env,replicaSets:false}')" >/dev/null

# --- Backups: an S3 destination (the dev stack's versitygw) ----------------
log "backup destination"
curl -fsS -o /dev/null -X PUT --aws-sigv4 "aws:amz:us-east-1:s3" --user "launchroom-dev:launchroom-dev-secret" \
	"http://versitygw:7070/$DOKPLOY_BACKUP_BUCKET" 2>/dev/null || log "bucket $DOKPLOY_BACKUP_BUCKET exists or versitygw is not running (make up-backups)"
dest="$(post destination.create "$(jq -n --arg b "$DOKPLOY_BACKUP_BUCKET" \
	'{name:"dev-s3",provider:"Minio",accessKey:"launchroom-dev",secretAccessKey:"launchroom-dev-secret",bucket:$b,region:"us-east-1",endpoint:"http://versitygw:7070",additionalFlags:[]}')" | jq -r '.destinationId // empty')"
[ -n "$dest" ] || dest="$(get destination.all | jq -r '.[0].destinationId')"
post backup.create "$(jq -n --arg id "$shop_db" --arg d "$dest" \
	'{schedule:"0 2 * * *",enabled:true,prefix:"daily",destinationId:$d,keepLatestCount:7,database:"shop",postgresId:$id,databaseType:"postgres",backupType:"database"}')" >/dev/null

# --- Test data ------------------------------------------------------------
log "test data"
pg="$(task_container "$db_host")"
wait_for 120 "shop-db" docker exec "$pg" pg_isready -U shop -d shop
docker exec -i -e PGPASSWORD="$SHOP_DB_PASSWORD" "$pg" psql -v ON_ERROR_STOP=1 -q -U shop -d shop < /src/data/shop.sql
docker exec -i "$pg" psql -v ON_ERROR_STOP=1 -q -U shop -d shop \
	-c "CREATE ROLE blog LOGIN PASSWORD '$BLOG_DB_PASSWORD'" -c "CREATE DATABASE blog OWNER blog"
docker exec -i -e PGPASSWORD="$BLOG_DB_PASSWORD" "$pg" psql -v ON_ERROR_STOP=1 -q -h 127.0.0.1 -U blog -d blog < /src/data/blog.sql

rd="$(task_container "$redis_host")"
wait_for 60 "shop-cache" docker exec "$rd" redis-cli -a "$SHOP_REDIS_PASSWORD" --no-auth-warning ping
for i in $(seq 1 10); do
	docker exec "$rd" redis-cli -a "$SHOP_REDIS_PASSWORD" --no-auth-warning SET "cart:$i" "{\"items\":$i}" >/dev/null
done

log "waiting for the tools stack"
wait_for 300 "tools db" sh -c "docker ps -q -f name=^${tools_host}-db- -f status=running | grep -q ."
tdb="$(docker ps -q -f "name=^${tools_host}-db-" | head -n1)"
wait_for 120 "tools db ready" docker exec "$tdb" pg_isready -U tools -d tools
docker exec -i "$tdb" psql -v ON_ERROR_STOP=1 -q -U tools -d tools < /src/data/tools.sql

# One manual backup, so data path 2 (dump files on S3) has a real file.
backup_id="$(get "postgres.one?postgresId=$shop_db" | jq -r '.backups[0].backupId')"
(post backup.manualBackupPostgres "$(jq -n --arg id "$backup_id" '{backupId:$id}')") >/dev/null ||
	log "manual backup failed (is versitygw running? make up-backups)"

cat >> "$STATE" <<EOF
# Seeded topology (hostnames on dokploy-network; the published port on the dev network)
DOKPLOY_SHOP_DB_HOST=$db_host
DOKPLOY_SHOP_DB_PUBLIC=launchroom-dev-src-dokploy:$DOKPLOY_SHOP_DB_EXTERNAL_PORT
DOKPLOY_SHOP_REDIS_HOST=$redis_host
DOKPLOY_TOOLS_HOST=$tools_host
DOKPLOY_SHOP_DB_ID=$shop_db
DOKPLOY_TOOLS_COMPOSE_ID=$tools
SEEDED=1
EOF
log "seeded"
