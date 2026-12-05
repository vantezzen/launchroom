#!/bin/bash
# Seeds launchroom-dev-src-coolify through Coolify's own API (make seed-import-sources).
# Topology and test data: dev/import-sources/README.md. Every password is a
# fixed, fake dev value, so the recorded fixtures stay stable and consistent.
#
# Runs once per install: a second run only prints the state. For a fresh seed:
# make down-import-sources SRC=coolify && make up-import-sources SRC=coolify.
set -euo pipefail
# shellcheck source=dev/import-sources/lib.sh
. /src/lib.sh
# shellcheck source=dev/import-sources/topology.sh
. /src/topology.sh

B=http://127.0.0.1:8000/api/v1
STATE="$STATE_DIR/coolify.env"

if [ -f "$STATE" ] && grep -q '^SEEDED=1$' "$STATE"; then
	log "already seeded ($STATE)"
	exit 0
fi

# --- API on, tokens ------------------------------------------------------
# Coolify has no API to turn the API on or to create the first token; both
# are clicks in its UI (Settings > Advanced, Keys & Tokens). The seed does the
# same through Coolify's own models, then uses only the API. Two tokens: one
# to seed with, and the one the importer asks users for (read, read:sensitive).
# The dev S3 target (versitygw) has a private address: allowed like Settings >
# Advanced > "allowed internal targets". Nested containers cannot resolve
# dev-network names, so it is used by address.
s3_ip="$(getent hosts versitygw | awk '{print $1; exit}')" || true
tokens="$(docker exec -e ROOT_EMAIL="$COOLIFY_ROOT_EMAIL" -e S3_IP="$s3_ip" coolify php artisan tinker --execute='
	$settings = instanceSettings();
	$settings->is_api_enabled = true;
	$settings->webhook_allowed_internal_hosts = array_values(array_filter([getenv("S3_IP")]));
	$settings->save();
	$user = App\Models\User::where("email", getenv("ROOT_EMAIL"))->firstOrFail();
	session(["currentTeam" => $user->teams()->first()]);
	echo "SEED=".$user->createToken("launchroom-dev-seed", ["read", "read:sensitive", "write", "write:sensitive", "deploy"])->plainTextToken.PHP_EOL;
	echo "IMPORT=".$user->createToken("launchroom-dev-import", ["read", "read:sensitive"])->plainTextToken.PHP_EOL;
')"
seed_token="$(sed -n 's/^SEED=//p' <<<"$tokens")"
import_token="$(sed -n 's/^IMPORT=//p' <<<"$tokens")"
[ -n "$seed_token" ] && [ -n "$import_token" ] || die "could not create API tokens: $tokens"
umask 077
printf "COOLIFY_URL=http://launchroom-dev-src-coolify:8000\nCOOLIFY_API_TOKEN='%s'\nCOOLIFY_SEED_TOKEN='%s'\n" "$import_token" "$seed_token" > "$STATE"
log "API tokens written to dev/import-sources/.state/coolify.env"

# --- API helpers ----------------------------------------------------------
# call METHOD PATH [JSON]: prints the body, dies on a non-2xx answer.
call() {
	local out
	out="$(curl -sS -w '\n%{http_code}' -X "$1" -H "Authorization: Bearer $seed_token" -H 'accept: application/json' \
		-H 'content-type: application/json' ${3:+-d "$3"} "$B$2")"
	case "${out##*$'\n'}" in 2??) printf '%s' "${out%$'\n'*}" ;; *) die "$1 $2 failed: ${out%$'\n'*}" ;; esac
}
post() { call POST "$@"; }
get() { call GET "$1"; }
# env_of KIND UUID KEY VALUE [LOCKED]: one variable (KIND applications|services|databases).
env_of() {
	post "/$1/$2/envs" "$(jq -n --arg k "$3" --arg v "$4" --argjson locked "${5:-false}" \
		'{key:$k,value:$v,is_preview:false,is_literal:false,is_multiline:false,is_shown_once:$locked}')" >/dev/null
}
# container_of NAME: the running nested container with exactly this name.
container_of() {
	local c=""
	for _ in $(seq 1 120); do
		c="$(docker ps -q -f "name=^$1\$" -f status=running | head -n1)"
		[ -n "$c" ] && { echo "$c"; return; }
		sleep 2
	done
	die "no running container named $1"
}

server="$(get /servers | jq -r '.[] | select(.name == "localhost") | .uuid')"
app_image="${LR_SRC_APP_IMAGE%%:*}"
# Coolify refuses a digest in the tag field; the pinned image is preloaded under its tag.
app_tag="${LR_SRC_APP_IMAGE#*:}"
app_tag="${app_tag%@*}"

# --- Project acme: production and staging ----------------------------------
log "project acme"
project="$(post /projects '{"name":"acme","description":"Acme storefront"}' | jq -r .uuid)"
post "/projects/$project/environments" '{"name":"staging"}' >/dev/null
prod_env="$(get "/projects/$project/environments" | jq -r '.[] | select(.name == "production") | .uuid')"
staging_env="$(get "/projects/$project/environments" | jq -r '.[] | select(.name == "staging") | .uuid')"
# Shared variables (project scope) that apps reference as {{project.KEY}}.
(post "/projects/$project/envs" '{"key":"SUPPORT_EMAIL","value":"help@acme.example"}') >/dev/null ||
	log "project shared variables are not in this Coolify version's API"

# where ENV_NAME ENV_UUID: the common placement fields.
where() { jq -n --arg s "$server" --arg p "$project" --arg en "$1" --arg eu "$2" '{server_uuid:$s,project_uuid:$p,environment_name:$en,environment_uuid:$eu}'; }

# Standalone Postgres with a public port (the URL import's source).
db="$(post /databases/postgresql "$(where production "$prod_env" | jq --arg pw "$ACME_DB_PASSWORD" --arg img "${LR_SRC_POSTGRES_IMAGE%@*}" --argjson port "$COOLIFY_DB_PUBLIC_PORT" \
	'. + {name:"acme-db",description:"Production database",postgres_user:"acme",postgres_password:$pw,postgres_db:"acme",image:$img,is_public:true,public_port:$port,instant_deploy:true}')" | jq -r .uuid)"

# Application from an image, two domains, a locked variable, a scheduled task.
web="$(post /applications/dockerimage "$(where production "$prod_env" | jq --arg img "$app_image" --arg tag "$app_tag" \
	'. + {name:"acme-web",description:"Storefront",docker_registry_image_name:$img,docker_registry_image_tag:$tag,ports_exposes:"80",domains:"https://acme.example.com,https://www.acme.example.com",instant_deploy:false}')" | jq -r .uuid)"
env_of applications "$web" DATABASE_URL "postgres://acme:$ACME_DB_PASSWORD@$db:5432/acme"
env_of applications "$web" SECRET_KEY "$ACME_SECRET_KEY"
env_of applications "$web" SUPPORT_EMAIL "{{project.SUPPORT_EMAIL}}"
env_of applications "$web" APP_ENV production
env_of applications "$web" STRIPE_SECRET_KEY "$ACME_LOCKED_STRIPE_KEY" true
post "/applications/$web/scheduled-tasks" '{"name":"weekly-digest","command":"php artisan digest:send","frequency":"0 8 * * 1","timeout":300,"enabled":true}' >/dev/null
post "/applications/$web/start" >/dev/null

# Compose service with its own database. SERVICE_PASSWORD_POSTGRES is Coolify's
# generated-password variable; the seed fixes its value so it is known.
compose="$(sed "s|@APP_IMAGE@|${LR_SRC_APP_IMAGE%@*}|; s|@POSTGRES_IMAGE@|${LR_SRC_POSTGRES_IMAGE%@*}|" /src/coolify/analytics-compose.yml | base64 -w0)"
svc="$(post /services "$(where production "$prod_env" | jq --arg c "$compose" \
	'. + {name:"analytics",description:"Self-hosted analytics",docker_compose_raw:$c,instant_deploy:false}')" | jq -r .uuid)"
call PATCH "/services/$svc/envs" "$(jq -n --arg v "$ANALYTICS_DB_PASSWORD" '{key:"SERVICE_PASSWORD_POSTGRES",value:$v}')" >/dev/null
post "/services/$svc/start" >/dev/null

# Staging: the same app against its own, private database.
staging_db="$(post /databases/postgresql "$(where staging "$staging_env" | jq --arg pw "$ACME_STAGING_DB_PASSWORD" --arg img "${LR_SRC_POSTGRES_IMAGE%@*}" \
	'. + {name:"acme-db-staging",postgres_user:"acme",postgres_password:$pw,postgres_db:"acme_staging",image:$img,is_public:false,instant_deploy:true}')" | jq -r .uuid)"
staging_web="$(post /applications/dockerimage "$(where staging "$staging_env" | jq --arg img "$app_image" --arg tag "$app_tag" \
	'. + {name:"acme-web-staging",docker_registry_image_name:$img,docker_registry_image_tag:$tag,ports_exposes:"80",domains:"https://staging.acme.example.com",instant_deploy:false}')" | jq -r .uuid)"
env_of applications "$staging_web" DATABASE_URL "postgres://acme:$ACME_STAGING_DB_PASSWORD@$staging_db:5432/acme_staging"
env_of applications "$staging_web" APP_ENV staging

# --- Backups: S3 storage (the dev stack's versitygw) and a daily schedule ---
if [ -n "$s3_ip" ]; then
	log "backup storage"
	curl -fsS -o /dev/null -X PUT --aws-sigv4 "aws:amz:us-east-1:s3" --user "launchroom-dev:launchroom-dev-secret" \
		"http://versitygw:7070/coolify-backups" 2>/dev/null || true
	s3="$(post /s3-storages "$(jq -n --arg e "http://$s3_ip:7070" \
		'{name:"dev-s3",description:"Backups",endpoint:$e,bucket:"coolify-backups",region:"us-east-1",key:"launchroom-dev",secret:"launchroom-dev-secret"}')" | jq -r .uuid)"
	backup_body="$(jq -n --arg s3 "$s3" '{frequency:"0 2 * * *",enabled:true,save_s3:true,s3_storage_uuid:$s3,databases_to_backup:"acme",database_backup_retention_amount_locally:7}')"
else
	log "versitygw is not running (make up-backups): local backups only"
	backup_body='{"frequency":"0 2 * * *","enabled":true,"save_s3":false,"databases_to_backup":"acme","database_backup_retention_amount_locally":7}'
fi

# --- Test data ------------------------------------------------------------
log "test data"
pg="$(container_of "$db")"
wait_for 120 "acme-db" docker exec "$pg" pg_isready -U acme -d acme
docker exec -i "$pg" psql -v ON_ERROR_STOP=1 -q -U acme -d acme < /src/data/acme.sql
spg="$(container_of "$staging_db")"
wait_for 120 "acme-db-staging" docker exec "$spg" pg_isready -U acme -d acme_staging
docker exec -i "$spg" psql -v ON_ERROR_STOP=1 -q -U acme -d acme_staging < /src/data/acme.sql
apg="$(container_of "postgres-$svc")"
wait_for 120 "analytics db" docker exec "$apg" pg_isready -U analytics -d analytics
docker exec -i "$apg" psql -v ON_ERROR_STOP=1 -q -U analytics -d analytics < /src/data/analytics.sql

# The backup runs right away (backup_now), so the executions list has a dump.
post "/databases/$db/backups" "$(jq '. + {backup_now:true}' <<<"$backup_body")" >/dev/null

cat >> "$STATE" <<EOF
# Seeded topology (hostnames on the coolify network; the public port on the dev network)
COOLIFY_ACME_DB_HOST=$db
COOLIFY_ACME_DB_PUBLIC=launchroom-dev-src-coolify:$COOLIFY_DB_PUBLIC_PORT
COOLIFY_ACME_STAGING_DB_HOST=$staging_db
COOLIFY_ANALYTICS_SERVICE=$svc
COOLIFY_PROJECT_UUID=$project
SEEDED=1
EOF
log "seeded"
