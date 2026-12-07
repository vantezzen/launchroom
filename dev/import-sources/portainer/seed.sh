#!/bin/bash
# Seeds launchroom-dev-src-portainer through Portainer's own API (make seed-import-sources SRC=portainer):
# the admin user, the local Docker environment, an access token (My account →
# Access tokens), the stack "inventory" and two standalone containers created
# through Portainer's Docker proxy, as its container form does.
# Topology and test data: dev/import-sources/README.md.
#
# Runs once per install: a second run only prints the state. For a fresh seed:
# make down-import-sources SRC=portainer && make up-import-sources SRC=portainer.
set -euo pipefail
# shellcheck source=dev/import-sources/lib.sh
. /src/lib.sh
# shellcheck source=dev/import-sources/topology.sh
. /src/topology.sh

B=http://127.0.0.1:9000/api
STATE="$STATE_DIR/portainer.env"

if [ -f "$STATE" ] && grep -q '^SEEDED=1$' "$STATE"; then
	log "already seeded ($STATE)"
	exit 0
fi

# Portainer refuses the admin setup 5 minutes after its first start; restart it then.
# The setup needs the one-time token Portainer prints at startup (X-Setup-Token),
# like its setup screen asks for.
setup="$(docker logs portainer 2>&1 | sed -n 's/.*setup_token=\([0-9a-f]*\).*/\1/p' | tail -n1)"
curl -sS -o /dev/null -H 'content-type: application/json' -H "X-Setup-Token: $setup" \
	-d "$(jq -n --arg u "$PORTAINER_ADMIN_USER" --arg p "$PORTAINER_ADMIN_PASSWORD" '{Username:$u,Password:$p}')" \
	"$B/users/admin/init" || true
jwt="$(curl -fsS -H 'content-type: application/json' \
	-d "$(jq -n --arg u "$PORTAINER_ADMIN_USER" --arg p "$PORTAINER_ADMIN_PASSWORD" '{Username:$u,Password:$p}')" \
	"$B/auth" | jq -r '.jwt // empty')" || true
[ -n "$jwt" ] || die "admin login failed (if Portainer's setup timed out: docker exec launchroom-dev-src-portainer docker restart portainer)"

# call METHOD PATH [JSON]
call() {
	local out
	out="$(curl -sS -w '\n%{http_code}' -X "$1" -H "authorization: Bearer $jwt" -H 'content-type: application/json' ${3:+-d "$3"} "$B$2")"
	case "${out##*$'\n'}" in 2??) printf '%s' "${out%$'\n'*}" ;; *) die "$1 $2 failed: ${out%$'\n'*}" ;; esac
}

log "local environment"
endpoint="$(call GET /endpoints | jq -r '.[] | select(.Name == "local") | .Id')"
if [ -z "$endpoint" ]; then
	endpoint="$(curl -fsS -H "authorization: Bearer $jwt" -F Name=local -F EndpointCreationType=1 "$B/endpoints" | jq -r .Id)"
fi

log "access token"
uid="$(call GET /users | jq -r --arg u "$PORTAINER_ADMIN_USER" '.[] | select(.Username == $u) | .Id')"
key="$(call POST "/users/$uid/tokens" "$(jq -n --arg p "$PORTAINER_ADMIN_PASSWORD" '{password:$p,description:"launchroom-dev"}')" | jq -r '.rawAPIKey // empty')"
[ -n "$key" ] || die "could not create an access token"
umask 077
printf "PORTAINER_URL=http://launchroom-dev-src-portainer:9000\nPORTAINER_API_KEY='%s'\nPORTAINER_ENDPOINT_ID=%s\n" "$key" "$endpoint" > "$STATE"

log "stack inventory"
call GET /stacks | jq -e '.[] | select(.Name == "inventory")' >/dev/null ||
	call POST "/stacks/create/standalone/string?endpointId=$endpoint" "$(jq -n --rawfile f /src/portainer/inventory-compose.yml \
		--arg db "$INVENTORY_DB_PASSWORD" --arg key "$INVENTORY_API_KEY" \
		'{name:"inventory",stackFileContent:$f,env:[{name:"DB_PASSWORD",value:$db},{name:"API_KEY",value:$key}]}')" >/dev/null

D="/endpoints/$endpoint/docker"
# container NAME JSON: create and start a standalone container through the Docker proxy.
container() {
	call GET "$D/containers/json?all=1" | jq -e --arg n "/$1" '.[] | select(.Names | index($n))' >/dev/null && return
	call POST "$D/containers/create?name=$1" "$2" >/dev/null
	call POST "$D/containers/$1/start" >/dev/null
}

log "network ledger and the standalone containers"
call GET "$D/networks" | jq -e '.[] | select(.Name == "ledger")' >/dev/null ||
	call POST "$D/networks/create" '{"Name":"ledger","Driver":"bridge"}' >/dev/null
container ledger-db "$(jq -n --arg i "${LR_SRC_POSTGRES_IMAGE%@*}" --arg pw "$LEDGER_DB_PASSWORD" --arg port "$PORTAINER_DB_HOST_PORT" '{
	Image:$i, Env:["POSTGRES_USER=ledger",("POSTGRES_PASSWORD=" + $pw),"POSTGRES_DB=ledger"],
	ExposedPorts:{"5432/tcp":{}},
	HostConfig:{PortBindings:{"5432/tcp":[{HostPort:$port}]},Mounts:[{Type:"volume",Source:"ledger-data",Target:"/var/lib/postgresql/data"}],RestartPolicy:{Name:"unless-stopped"},NetworkMode:"ledger"}}')"
container ledger-api "$(jq -n --arg i "${LR_SRC_APP_IMAGE%@*}" --arg pw "$LEDGER_DB_PASSWORD" '{
	Image:$i, Env:[("DATABASE_URL=postgres://ledger:" + $pw + "@ledger-db:5432/ledger"),"PORT=80","TZ=Europe/Berlin"],
	Labels:{"traefik.enable":"true","traefik.http.routers.ledger.rule":"Host(`ledger.example.com`) || Host(`www.ledger.example.com`)","traefik.http.services.ledger.loadbalancer.server.port":"80"},
	HostConfig:{Binds:["/srv/ledger/config:/config:ro"],RestartPolicy:{Name:"unless-stopped"},NetworkMode:"ledger"}}')"

log "test data"
wait_for 120 "Postgres in ledger-db" docker exec ledger-db pg_isready -U ledger -d ledger
docker exec -i ledger-db psql -v ON_ERROR_STOP=1 -q -U ledger -d ledger < /src/data/ledger.sql
db="$(docker ps -q --filter label=com.docker.compose.project=inventory --filter label=com.docker.compose.service=db | head -n1)"
[ -n "$db" ] || die "the inventory stack's db isn't running"
wait_for 120 "Postgres in inventory-db" docker exec "$db" pg_isready -U inventory -d inventory
docker exec -i "$db" psql -v ON_ERROR_STOP=1 -q -U inventory -d inventory < /src/data/inventory.sql

echo SEEDED=1 >> "$STATE"
log "seeded"
