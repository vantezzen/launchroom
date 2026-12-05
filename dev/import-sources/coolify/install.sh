#!/bin/bash
# Installs Coolify inside launchroom-dev-src-coolify (make up-import-sources).
#
# Mirrors Coolify's official installer (https://cdn.coollabs.io/coolify/install.sh
# and upgrade.sh as of 4.7.10): the /data/coolify layout, the compose files
# and .env.production from its CDN (vendored here, unchanged), generated
# secrets, the localhost SSH key, the coolify network and `docker compose up`,
# with the images pinned in deploy/pins.env and tagged as Coolify references
# them. Skipped: installing Docker and packages (the image has them), the
# daemon.json address pools and the CDN downloads. AUTOUPDATE=false, so the
# instance never upgrades itself. Idempotent.
set -euo pipefail
# shellcheck source=dev/import-sources/lib.sh
. /src/lib.sh
# shellcheck source=dev/import-sources/topology.sh
. /src/topology.sh

for pin in LR_SRC_COOLIFY_IMAGE LR_SRC_COOLIFY_HELPER_IMAGE LR_SRC_COOLIFY_POSTGRES_IMAGE LR_SRC_COOLIFY_SENTINEL_IMAGE LR_SRC_REDIS_IMAGE \
	LR_SRC_TRAEFIK_IMAGE LR_SRC_NGINX_IMAGE LR_SRC_POSTGRES_IMAGE LR_SRC_APP_IMAGE; do
	[ -n "${!pin:-}" ] || die "$pin is not set (run through make)"
done

log "preloading pinned images"
for ref in "$LR_SRC_COOLIFY_IMAGE" "$LR_SRC_COOLIFY_HELPER_IMAGE" "$LR_SRC_COOLIFY_POSTGRES_IMAGE" "$LR_SRC_COOLIFY_SENTINEL_IMAGE" "$LR_SRC_REDIS_IMAGE" \
	"$LR_SRC_TRAEFIK_IMAGE" "$LR_SRC_NGINX_IMAGE" "$LR_SRC_POSTGRES_IMAGE" "$LR_SRC_APP_IMAGE"; do
	preload "$ref"
done
# Coolify starts its proxy as traefik:v<major.minor> (the pin is that release).
traefik_minor="${LR_SRC_TRAEFIK_IMAGE%@*}"
docker tag "$LR_SRC_TRAEFIK_IMAGE" "${traefik_minor%.*}"
version="${LR_SRC_COOLIFY_IMAGE%@*}"
version="${version##*:}"

mkdir -p /data/coolify/{source,ssh/keys,ssh/mux,applications,databases,backups,services,proxy/dynamic,webhooks-during-maintenance,sentinel}
mkdir -p /data/coolify/images/{avatars,project-icons}
cp /src/coolify/docker-compose.yml /src/coolify/docker-compose.prod.yml /data/coolify/source/

env_file=/data/coolify/source/.env
if [ ! -f "$env_file" ]; then
	log "generating /data/coolify/source/.env"
	{
		grep -v '^#' /src/coolify/env.production | sed \
			-e "s|^APP_ID=$|APP_ID=$(openssl rand -hex 16)|" \
			-e "s|^APP_KEY=$|APP_KEY=base64:$(openssl rand -base64 32)|" \
			-e "s|^DB_PASSWORD=$|DB_PASSWORD=$(openssl rand -hex 24)|" \
			-e "s|^REDIS_PASSWORD=$|REDIS_PASSWORD=$(openssl rand -hex 24)|" \
			-e "s|^PUSHER_APP_ID=$|PUSHER_APP_ID=$(openssl rand -hex 32)|" \
			-e "s|^PUSHER_APP_KEY=$|PUSHER_APP_KEY=$(openssl rand -hex 32)|" \
			-e "s|^PUSHER_APP_SECRET=$|PUSHER_APP_SECRET=$(openssl rand -hex 32)|" \
			-e "s|^ROOT_USERNAME=$|ROOT_USERNAME=Dev Owner|" \
			-e "s|^ROOT_USER_EMAIL=$|ROOT_USER_EMAIL=$COOLIFY_ROOT_EMAIL|" \
			-e "s|^ROOT_USER_PASSWORD=$|ROOT_USER_PASSWORD='$COOLIFY_ROOT_PASSWORD'|"
		echo PUSHER_BACKEND_PORT=6001
		echo AUTOUPDATE=false
	} > "$env_file"
	chmod 600 "$env_file"
fi

# The localhost server: Coolify reaches its own host over SSH as root.
key=/data/coolify/ssh/keys/id.root@host.docker.internal
[ -f "$key" ] || ssh-keygen -t ed25519 -a 100 -f "$key" -q -N "" -C coolify
mkdir -p /root/.ssh
grep -qF "$(cut -d' ' -f2 "$key.pub")" /root/.ssh/authorized_keys 2>/dev/null || cat "$key.pub" >> /root/.ssh/authorized_keys
chmod 600 /root/.ssh/authorized_keys
chown -R 9999 /data/coolify/ssh /data/coolify/images
chmod -R 700 /data/coolify/ssh /data/coolify/images

docker network inspect coolify >/dev/null 2>&1 || docker network create --attachable coolify >/dev/null

log "starting Coolify $version"
LATEST_IMAGE="$version" docker compose --env-file "$env_file" \
	-f /data/coolify/source/docker-compose.yml -f /data/coolify/source/docker-compose.prod.yml \
	up -d --remove-orphans --wait --wait-timeout 300 >/dev/null

wait_for 300 "Coolify" curl -fsS -o /dev/null http://127.0.0.1:8000/api/health
log "Coolify is up ($(docker inspect coolify --format '{{.Config.Image}}'))"
