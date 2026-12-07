#!/bin/bash
# Installs Portainer CE inside launchroom-dev-src-portainer (make up-import-sources SRC=portainer).
#
# Portainer's documented Docker standalone install
# (https://docs.portainer.io/start/install-ce/server/docker/linux): a
# portainer_data volume and the portainer container with the Docker socket,
# here this container's nested Docker, with the image pinned in
# deploy/pins.env. Port 9000 is Portainer's plain-http port (dev only; users
# reach it over https on 9443). Idempotent.
set -euo pipefail
# shellcheck source=dev/import-sources/lib.sh
. /src/lib.sh

for pin in LR_SRC_PORTAINER_IMAGE LR_SRC_POSTGRES_IMAGE LR_SRC_APP_IMAGE; do
	[ -n "${!pin:-}" ] || die "$pin is not set (run through make)"
done

log "preloading pinned images"
for ref in "$LR_SRC_PORTAINER_IMAGE" "$LR_SRC_POSTGRES_IMAGE" "$LR_SRC_APP_IMAGE"; do
	preload "$ref"
done

docker volume inspect portainer_data >/dev/null 2>&1 || docker volume create portainer_data >/dev/null

if ! docker container inspect portainer >/dev/null 2>&1; then
	log "starting portainer"
	docker run -d -p 9000:9000 -p 9443:9443 --name portainer --restart=always \
		-v /var/run/docker.sock:/var/run/docker.sock -v portainer_data:/data \
		"${LR_SRC_PORTAINER_IMAGE%@*}" >/dev/null
fi

log "waiting for Portainer on :9000"
wait_for 120 "Portainer" curl -fsS -o /dev/null http://127.0.0.1:9000/api/system/status
log "Portainer is up (${LR_SRC_PORTAINER_IMAGE})"
