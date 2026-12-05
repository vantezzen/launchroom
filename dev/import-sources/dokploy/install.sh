#!/bin/bash
# Installs Dokploy inside launchroom-dev-src-dokploy (make up-import-sources).
#
# Mirrors the steps of Dokploy's official installer (https://dokploy.com/install.sh
# as of v0.31.8: swarm init, the dokploy-network overlay, Docker secrets,
# dokploy-postgres, the dokploy service, dokploy-traefik) with the images pinned
# in deploy/pins.env instead of resolving "latest" and downloading from the
# internet. Skipped parts: installing Docker (dind has it), the public IP
# lookup (dev has none) and the container check (this is the container).
# Idempotent: a second run only (re)starts what is missing.
set -euo pipefail
# shellcheck source=dev/import-sources/lib.sh
. /src/lib.sh

for pin in LR_SRC_DOKPLOY_IMAGE LR_SRC_DOKPLOY_POSTGRES_IMAGE LR_SRC_TRAEFIK_IMAGE \
	LR_SRC_POSTGRES_IMAGE LR_SRC_REDIS_IMAGE LR_SRC_APP_IMAGE; do
	[ -n "${!pin:-}" ] || die "$pin is not set (run through make)"
done

log "preloading pinned images"
for ref in "$LR_SRC_DOKPLOY_IMAGE" "$LR_SRC_DOKPLOY_POSTGRES_IMAGE" "$LR_SRC_TRAEFIK_IMAGE" \
	"$LR_SRC_POSTGRES_IMAGE" "$LR_SRC_REDIS_IMAGE" "$LR_SRC_APP_IMAGE"; do
	preload "$ref"
done

if [ "$(docker info --format '{{.Swarm.LocalNodeState}}')" != active ]; then
	addr="$(ip -o -4 addr show eth0 | awk '{print $4}' | cut -d/ -f1)"
	log "swarm init (advertise $addr)"
	docker swarm init --advertise-addr "$addr" >/dev/null
fi

docker network inspect dokploy-network >/dev/null 2>&1 ||
	docker network create --driver overlay --attachable dokploy-network >/dev/null

mkdir -p /etc/dokploy
chmod 755 /etc/dokploy

secret() {
	docker secret inspect "$1" >/dev/null 2>&1 && return
	openssl rand -hex 32 | tr -d '\n' | docker secret create "$1" - >/dev/null
}
secret dokploy_postgres_password
secret dokploy_auth_secret

if ! docker service inspect dokploy-postgres >/dev/null 2>&1; then
	log "starting dokploy-postgres"
	docker service create --detach --name dokploy-postgres \
		--constraint 'node.role==manager' \
		--network dokploy-network \
		--env POSTGRES_USER=dokploy \
		--env POSTGRES_DB=dokploy \
		--secret source=dokploy_postgres_password,target=/run/secrets/postgres_password \
		--env POSTGRES_PASSWORD_FILE=/run/secrets/postgres_password \
		--mount type=volume,source=dokploy-postgres,target=/var/lib/postgresql/data \
		--no-resolve-image "${LR_SRC_DOKPLOY_POSTGRES_IMAGE%@*}" >/dev/null
fi

# Nested containers cannot use the dev network's DNS (127.0.0.11 lives in
# this container's namespace), so Dokploy gets the dev services it talks to
# as host entries: versitygw (backup destination), git-fixtures (git sources).
dev_hosts=()
for h in versitygw git-fixtures; do
	ip="$(getent hosts "$h" | awk '{print $1; exit}')" || true
	[ -n "$ip" ] && dev_hosts+=(--host "$h:$ip")
done

if ! docker service inspect dokploy >/dev/null 2>&1; then
	log "starting dokploy"
	# RELEASE_TAG=latest is what the installer sets for a vX.Y.Z version.
	docker service create --detach --name dokploy \
		--replicas 1 \
		--network dokploy-network \
		--mount type=bind,source=/var/run/docker.sock,target=/var/run/docker.sock \
		--mount type=bind,source=/etc/dokploy,target=/etc/dokploy \
		--mount type=volume,source=dokploy,target=/root/.docker \
		--secret source=dokploy_postgres_password,target=/run/secrets/postgres_password \
		--secret source=dokploy_auth_secret,target=/run/secrets/dokploy_auth_secret \
		--publish published=3000,target=3000,mode=host \
		--update-parallelism 1 \
		--update-order stop-first \
		--constraint 'node.role == manager' \
		"${dev_hosts[@]}" \
		-e RELEASE_TAG=latest \
		-e POSTGRES_PASSWORD_FILE=/run/secrets/postgres_password \
		-e BETTER_AUTH_SECRET_FILE=/run/secrets/dokploy_auth_secret \
		--no-resolve-image "${LR_SRC_DOKPLOY_IMAGE%@*}" >/dev/null
fi

log "waiting for Dokploy on :3000 (first start runs its migrations)"
wait_for 300 "Dokploy" curl -fsS -o /dev/null http://127.0.0.1:3000/api/health
# Dokploy writes /etc/dokploy/traefik/traefik.yml on startup; Traefik needs it.
wait_for 60 "traefik.yml" test -f /etc/dokploy/traefik/traefik.yml

if ! docker container inspect dokploy-traefik >/dev/null 2>&1; then
	log "starting dokploy-traefik"
	docker run -d --name dokploy-traefik --restart always \
		--network dokploy-network \
		-v /etc/dokploy/traefik/traefik.yml:/etc/traefik/traefik.yml \
		-v /etc/dokploy/traefik/dynamic:/etc/dokploy/traefik/dynamic \
		-v /var/run/docker.sock:/var/run/docker.sock:ro \
		-p 80:80/tcp -p 443:443/tcp \
		"${LR_SRC_TRAEFIK_IMAGE%@*}" >/dev/null
fi

log "Dokploy is up (${LR_SRC_DOKPLOY_IMAGE})"
