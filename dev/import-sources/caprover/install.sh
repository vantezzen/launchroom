#!/bin/bash
# Installs CapRover inside launchroom-dev-src-caprover (make up-import-sources SRC=caprover).
#
# CapRover's documented install is one command (https://caprover.com/docs/get-started.html):
#   docker run -p 80:80 -p 443:443 -p 3000:3000 -e ACCEPTED_TERMS=true \
#     -v /var/run/docker.sock:/var/run/docker.sock -v /captain:/captain caprover/caprover
# The bootstrap container inits Swarm, writes /captain and starts the
# captain-captain, captain-nginx and captain-certbot services. Here it runs
# against this container's nested Docker, with the images pinned in
# deploy/pins.env and the dev details CapRover documents as overrides:
# MAIN_NODE_IP_ADDRESS (no public IP lookup), BY_PASS_PROXY_CHECK, and
# skipVerifyingDomains in /captain/data/config-override.json (custom domains
# don't resolve to this dev VPS). Idempotent.
set -euo pipefail
# shellcheck source=dev/import-sources/lib.sh
. /src/lib.sh

for pin in LR_SRC_CAPROVER_IMAGE LR_SRC_CAPROVER_NGINX_IMAGE LR_SRC_CAPROVER_CERTBOT_IMAGE LR_SRC_CAPROVER_PLACEHOLDER_IMAGE \
	LR_SRC_POSTGRES_IMAGE LR_SRC_APP_IMAGE; do
	[ -n "${!pin:-}" ] || die "$pin is not set (run through make)"
done

log "preloading pinned images"
for ref in "$LR_SRC_CAPROVER_IMAGE" "$LR_SRC_CAPROVER_NGINX_IMAGE" "$LR_SRC_CAPROVER_CERTBOT_IMAGE" "$LR_SRC_CAPROVER_PLACEHOLDER_IMAGE" \
	"$LR_SRC_POSTGRES_IMAGE" "$LR_SRC_APP_IMAGE"; do
	preload "$ref"
done

mkdir -p /captain/data
[ -f /captain/data/config-override.json ] || echo '{"skipVerifyingDomains":"true"}' > /captain/data/config-override.json

if ! docker service inspect captain-captain >/dev/null 2>&1; then
	addr="$(ip -o -4 addr show eth0 | awk '{print $4}' | cut -d/ -f1)"
	log "running CapRover's installer (main node $addr)"
	docker rm -f launchroom-caprover-bootstrap >/dev/null 2>&1 || true
	docker run --name launchroom-caprover-bootstrap \
		-p 80:80 -p 443:443 -p 3000:3000 \
		-e ACCEPTED_TERMS=true -e MAIN_NODE_IP_ADDRESS="$addr" -e BY_PASS_PROXY_CHECK=TRUE \
		-v /var/run/docker.sock:/var/run/docker.sock -v /captain:/captain \
		"${LR_SRC_CAPROVER_IMAGE%@*}" || die "CapRover's installer failed"
	docker rm -f launchroom-caprover-bootstrap >/dev/null 2>&1 || true
fi

log "waiting for CapRover on :3000"
wait_for 300 "CapRover" sh -c "curl -fsS http://127.0.0.1:3000/api/v2/login -H 'x-namespace: captain' -H 'content-type: application/json' -d '{\"password\":\"\"}' | grep -q password"
log "CapRover is up (${LR_SRC_CAPROVER_IMAGE})"
