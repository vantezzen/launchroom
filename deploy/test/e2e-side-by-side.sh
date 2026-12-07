#!/bin/sh
# End-to-end test of a side-by-side install (`make test-install-side-by-side`,
# D141, docs/11 §2.1d, docs/05 §4.2).
#
# A privileged docker:dind container plays a VPS that already runs another
# platform: it is a swarm manager (like Dokploy, CapRover and Easypanel make
# it) and a stand-in for Dokploy's proxy, a container named dokploy-traefik
# with restart=always, holds ports 80 and 443. Then:
#   1. install.sh --side-by-side: launchroom installs beside it, enrolled in
#      standby; the last screen prints the SSH tunnel.
#   2. The edge Caddy listens on 127.0.0.1:18080/18443 only; the old proxy
#      keeps 80/443; launchroomd reports who holds them and the swarm.
#   3. Proof V3: the owner signs in over http://localhost:8000 (what the
#      tunnel gives a browser) in Chromium, Firefox and WebKit.
#   4. Switch now is refused while the old proxy holds the ports.
#   5. The user's step for Dokploy (docker update --restart=no, docker stop),
#      launchroomd reports the ports free, Switch now: Caddy moves to 80/443
#      with one load, the signed check passes, the server is public.
#   6. Switch back: Caddy returns to loopback, the user starts the old proxy
#      again and it serves 80/443 as before.
#   7. launchroom uninstall leaves the old proxy and the swarm as they were.
#
# Same images and rules as e2e-install.sh: everything on the host is named
# launchroom-dev-e2e-sbs* and labelled launchroom.dev=true, no host ports, the
# VPS is removed at the end (KEEP=1 keeps it; SKIP_BUILD=1 reuses the
# dashboard and caddy images). Run from the repo root.
set -eu

# shellcheck source=deploy/test/lib.sh
. deploy/test/lib.sh

VPS=launchroom-dev-e2e-sbs-vps
BROWSERS=launchroom-dev-e2e-sbs-browsers
DASHBOARD_IMAGE=launchroom-dev-e2e-dashboard:test
DAEMON_IMAGE=launchroom-dev-e2e-daemon:test
CADDY_IMAGE=launchroom-dev-e2e-caddy:test
DOMAIN=test.localhost
LR=/root/launchroom
OLD=dokploy-traefik
OWNER_EMAIL=owner@e2e.test
OWNER_PASSWORD="e2e-owner-password-1234"

in_vps() { docker exec "$VPS" "$@"; }
in_lr() { docker exec -w "$LR" "$VPS" "$@"; }
psql() { in_lr docker compose exec -T postgres psql -U launchroom -d launchroom -tAc "$1"; }
# tinker PHP: runs PHP in the dashboard with $owner, $server (the control-plane server) and $actor.
tinker() {
	# shellcheck disable=SC2016 # PHP code: its $variables are PHP's
	in_lr docker compose exec -T dashboard php artisan tinker --no-interaction --execute='
		$owner = App\Models\User::query()->where("email", "'"$OWNER_EMAIL"'")->firstOrFail();
		$server = App\Models\Server::query()->where("is_control_plane", true)->sole();
		$actor = App\Data\Audit\AuditActor::user($owner);
		'"$1"
}
# vps_curl ARGS: curl from the dashboard image on the VPS's host network.
vps_curl() { in_vps docker run --rm --network host --entrypoint curl "$DASHBOARD_IMAGE" "$@"; }
# listening PORT: the local address of a TCP socket listening on PORT in the VPS's network namespace.
listening() { in_vps cat /proc/net/tcp /proc/net/tcp6 | awk -v p="$(printf ':%04X' "$1")" '$4 == "0A" && substr($2, length($2) - 4) == p { print $2 }'; }
switch_status() { psql "SELECT status FROM server_ingress_switches WHERE server_id = (SELECT id FROM servers WHERE is_control_plane)"; }

TMP="$(mktemp -d)"
cleanup() {
	status=$?
	rm -rf "$TMP"
	docker rm -f "$BROWSERS" >/dev/null 2>&1 || true
	if [ "${KEEP:-0}" = 1 ]; then
		echo "KEEP=1: leaving $VPS running (remove: docker rm -f -v $VPS)"
	else
		docker rm -f -v "$VPS" >/dev/null 2>&1 || true
	fi
	exit "$status"
}
trap cleanup EXIT INT TERM

build_images "$DASHBOARD_IMAGE" "$CADDY_IMAGE"

step "starting a VPS that runs another platform ($VPS: swarm manager, $OLD on 80/443)"
docker rm -f -v "$VPS" >/dev/null 2>&1 || true
docker run -d --name "$VPS" --hostname e2e-sbs-vps --privileged \
	--label launchroom.dev=true \
	--mount type=volume,dst=/var/lib/docker,volume-label=launchroom.dev=true \
	"$LR_DIND_IMAGE" >/dev/null
retry 60 in_vps docker info || fail "the VPS's Docker daemon did not start"
in_vps docker swarm init >/dev/null || fail "could not make the VPS a swarm manager"
in_vps docker pull -q "$LR_BUSYBOX_IMAGE" >/dev/null
# shellcheck disable=SC2016 # expanded inside the container
in_vps docker run -d --name "$OLD" --restart always -p 80:80 -p 443:443 "$LR_BUSYBOX_IMAGE" \
	sh -c 'mkdir -p /www && echo old-proxy >/www/index.html && { httpd -f -p 443 -h /www & httpd -f -p 80 -h /www; }' >/dev/null
retry 30 sh -c "docker exec $VPS wget -qO- http://127.0.0.1/ | grep -qx old-proxy" || fail "the stand-in old proxy does not answer"
ok "Docker $(in_vps docker version --format '{{.Server.Version}}'), swarm $(in_vps docker info --format '{{.Swarm.LocalNodeState}}'), $OLD answers on 80"

step "loading launchroom-caddy, building launchroomd with its digest (as a release does)"
docker save "$CADDY_IMAGE" | docker exec -i "$VPS" docker load -q
caddy_digest="$(digest_in "$VPS" "$CADDY_IMAGE")"
CADDY_REF="docker.io/library/${CADDY_IMAGE%%:*}@$caddy_digest"
build_daemon "$DAEMON_IMAGE" "$caddy_digest"
docker save "$DASHBOARD_IMAGE" "$DAEMON_IMAGE" | docker exec -i "$VPS" docker load -q
docker cp deploy "$VPS:/opt/bundle"
ok "images loaded, bundle copied to /opt/bundle"

step "install.sh with the ports taken and no option: offers --side-by-side, changes nothing"
status=0
docker exec -w /root "$VPS" sh /opt/bundle/install/install.sh --bundle /opt/bundle --domain "$DOMAIN" --no-public-ip-detect >"$TMP/refused.log" 2>&1 || status=$?
[ "$status" != 0 ] || { cat "$TMP/refused.log"; fail "install.sh ran with the ports taken"; }
grep -q "port 80: the Docker container $OLD" "$TMP/refused.log" || { cat "$TMP/refused.log"; fail "the old proxy is not named"; }
grep -q 'add --side-by-side --domain' "$TMP/refused.log" || { cat "$TMP/refused.log"; fail "the refusal does not offer --side-by-side"; }
in_vps test ! -e "$LR" || fail "the refused run created a folder"
ok "refused, names $OLD and the side-by-side option"

step "install.sh --side-by-side --domain $DOMAIN"
docker exec -w /root -e LR_DASHBOARD_IMAGE="$DASHBOARD_IMAGE" -e LR_DAEMON_IMAGE="$DAEMON_IMAGE" -e LR_CADDY_IMAGE="$CADDY_REF" "$VPS" \
	sh /opt/bundle/install/install.sh --dir "$LR" --bundle /opt/bundle --domain "$DOMAIN" --no-public-ip-detect --side-by-side >"$TMP/install.log" 2>&1 ||
	{ cat "$TMP/install.log"; fail "install.sh --side-by-side failed"; }
cat "$TMP/install.log"
grep -q '^launchroom: launchroom runs beside Dokploy' "$TMP/install.log" || fail "the last screen does not name Dokploy"
grep -q "^    ssh -L 8000:127.0.0.1:8000 root@" "$TMP/install.log" || fail "no SSH tunnel command"
grep -q 'http://localhost:8000/setup?token=lr_setup_' "$TMP/install.log" || fail "no setup link through the tunnel"
grep -q 'swarm' "$TMP/install.log" || fail "no swarm address pool warning"
if grep -Eq 'lr_jt_[A-Za-z0-9_-]{20,}|base64:[A-Za-z0-9+/=]{20,}' "$TMP/install.log"; then fail "install output contains a secret"; fi
ok "installed beside Dokploy; tunnel and setup link printed; swarm warning"

step "standby: launchroomd online, the edge on loopback only, the old proxy on 80/443"
wait_healthy launchroomd in_lr
retry 120 sh -c "docker exec -w $LR $VPS docker compose exec -T postgres psql -U launchroom -d launchroom -tAc \"SELECT status FROM servers WHERE is_control_plane\" | grep -qx online" ||
	fail "the server is not online: $(psql 'SELECT status FROM servers')"
[ "$(switch_status)" = standby ] || fail "the server is not in standby: $(switch_status)"
[ "$(psql "SELECT platform FROM server_ingress_switches")" = dokploy ] || fail "the platform was not recorded"
retry 120 sh -c "[ \"\$(docker exec -w $LR $VPS docker compose exec -T postgres psql -U launchroom -d launchroom -tAc \"SELECT ingress_status->>'mode' FROM servers WHERE is_control_plane\")\" = standby ]" ||
	fail "launchroomd does not report standby: $(psql "SELECT ingress_status::text FROM servers WHERE is_control_plane")"
[ "$(listening 18443)" = 0100007F:480B ] || fail "the edge is not on 127.0.0.1:18443 only: $(listening 18443)"
[ "$(listening 18080)" = 0100007F:46A0 ] || fail "the edge is not on 127.0.0.1:18080 only: $(listening 18080)"
[ "$(in_vps wget -qO- http://127.0.0.1/)" = old-proxy ] || fail "the old proxy lost port 80"
retry 120 sh -c "docker exec $VPS docker run --rm --network host --entrypoint curl $DASHBOARD_IMAGE -fsk --resolve $DOMAIN:18443:127.0.0.1 -o /dev/null https://$DOMAIN:18443/up" ||
	fail "the standby edge does not serve the dashboard on 127.0.0.1:18443"
[ "$(vps_curl -s -o /dev/null -w '%{http_code}' http://127.0.0.1:8000/up)" = 200 ] || fail "the dashboard's loopback port (the tunnel's target) does not answer"
holders="$(psql "SELECT string_agg((p->>'port') || ':' || (p->>'free') || ':' || coalesce(p->>'process', ''), ' ' ORDER BY (p->>'port')::int) FROM servers, jsonb_array_elements(ingress_status->'standbyPorts') p WHERE is_control_plane")"
# The holder's name needs launchroomd to read root's /proc/<pid>/fd, which
# its container can't (docs/05 §4.2): "in use" is what counts here.
case "$holders" in "80:false:"*" 443:false:"*) ;; *) fail "the reported ports are '$holders'" ;; esac
[ "$(psql "SELECT runtime->>'swarm' FROM servers WHERE is_control_plane")" = manager ] || fail "the swarm is not reported"
ok "standby on 127.0.0.1:18080/18443, dashboard at 127.0.0.1:8000; 80 and 443 reported in use ($holders); swarm manager reported"

step "proof V3: signing in over http://localhost:8000 in Chromium, Firefox and WebKit"
token="$(in_lr docker compose exec -T dashboard php artisan launchroom:setup-token --plain)"
# shellcheck disable=SC2016 # PHP code: its $variables are PHP's
in_lr docker compose exec -T -e E2E_SETUP_TOKEN="$token" dashboard php artisan tinker --no-interaction --execute='
	app(App\Actions\Instance\CreateInstanceOwner::class)->handle(new App\Data\Instance\CreateOwnerData(getenv("E2E_SETUP_TOKEN"), "E2E Owner", "'"$OWNER_EMAIL"'", "'"$OWNER_PASSWORD"'"), App\Data\Audit\AuditActor::system());
	echo "owner-created\n";' | grep -q owner-created || fail "could not create the owner"
docker rm -f "$BROWSERS" >/dev/null 2>&1 || true
docker run --rm --name "$BROWSERS" --label launchroom.dev=true --network "container:$VPS" \
	-v "$PWD/deploy/test/side-by-side-browsers.py:/test/browsers.py:ro" \
	-e E2E_URL=http://localhost:8000 -e E2E_EMAIL="$OWNER_EMAIL" -e E2E_PASSWORD="$OWNER_PASSWORD" "$LR_PLAYWRIGHT_IMAGE" \
	sh -c "pip install -q --disable-pip-version-check --break-system-packages playwright==$LR_PLAYWRIGHT_VERSION >/dev/null 2>&1 && python3 /test/browsers.py" \
	>"$TMP/v3.log" 2>&1 || { cat "$TMP/v3.log"; fail "a browser could not sign in over http://localhost"; }
sed 's/^/    /' "$TMP/v3.log"
ok "signed in and stayed signed in, in all three"

step "Switch now while $OLD holds the ports: refused"
# shellcheck disable=SC2016 # PHP code: its $variables are PHP's
out="$(tinker 'try { app(App\Actions\Servers\Ingress\SwitchServerIngress::class)->handle($server, $actor); echo "switched\n"; } catch (Throwable $e) { echo "refused: ", $e->getMessage(), "\n"; }')"
case "$out" in *refused:*) ;; *) fail "the switch was not refused: $out" ;; esac
[ "$(switch_status)" = standby ] || fail "a refused switch left the server $(switch_status)"
ok "refused: ${out#*refused: }"

step "the user stops Dokploy's proxy (docker update --restart=no $OLD && docker stop $OLD)"
in_vps docker update --restart=no "$OLD" >/dev/null
in_vps docker stop "$OLD" >/dev/null
retry 180 sh -c "[ \"\$(docker exec -w $LR $VPS docker compose exec -T postgres psql -U launchroom -d launchroom -tAc \"SELECT bool_and((p->>'free')::bool) FROM servers, jsonb_array_elements(ingress_status->'standbyPorts') p WHERE is_control_plane\")\" = t ]" ||
	fail "launchroomd does not report 80 and 443 free: $(psql "SELECT ingress_status->'standbyPorts' FROM servers WHERE is_control_plane")"
ok "launchroomd reports 80 and 443 free"

step "Switch now: Caddy takes 80/443, the signed check confirms launchroom answers"
caddy_started="$(in_vps docker inspect -f '{{.State.StartedAt}}' lr-system-caddy)"
# shellcheck disable=SC2016 # PHP code: its $variables are PHP's
tinker 'app(App\Actions\Servers\Ingress\SwitchServerIngress::class)->handle($server, $actor); echo "switching\n";' | grep -q switching || fail "Switch now failed"
retry 180 sh -c "[ \"\$(docker exec -w $LR $VPS docker compose exec -T postgres psql -U launchroom -d launchroom -tAc \"SELECT status FROM server_ingress_switches\")\" != switching ]" ||
	fail "the switch did not finish: $(psql "SELECT status, last_error FROM server_ingress_switches")"
[ "$(switch_status)" = public ] || fail "the switch was blocked: $(psql "SELECT last_error FROM server_ingress_switches")"
[ -n "$(listening 443)" ] && [ -n "$(listening 80)" ] || fail "nothing listens on 80/443 after the switch"
[ -z "$(listening 18443)" ] || fail "the standby port is still open after the switch"
[ "$(in_vps docker inspect -f '{{.State.StartedAt}}' lr-system-caddy)" = "$caddy_started" ] || fail "the switch restarted Caddy"
[ "$(vps_curl -sk --resolve "$DOMAIN:443:127.0.0.1" -o /dev/null -w '%{http_code}' "https://$DOMAIN/up")" = 200 ] || fail "https://$DOMAIN/up is not served on 443"
redirect="$(vps_curl -s -o /dev/null -w '%{http_code} %{redirect_url}' -H "Host: $DOMAIN" http://127.0.0.1/up)"
[ "$redirect" = "308 https://$DOMAIN/up" ] || fail "port 80 answered '$redirect' instead of launchroom's redirect"
# Not tried here: starting the old proxy while launchroom holds the ports.
# Docker 29 then fails the start and leaves the container without its
# networks on every later start (docs/05 §4.2.1).
[ "$(psql "SELECT count(*) FROM audit_events WHERE action = 'server.ingress_switched'")" -ge 1 ] || fail "the switch was not audited"
ok "public: one load (no restart), https on 443, launchroom's redirect on 80, audited"

step "Switch back: Caddy returns to loopback, the user starts the old proxy again"
# shellcheck disable=SC2016 # PHP code: its $variables are PHP's
tinker 'app(App\Actions\Servers\Ingress\SwitchServerIngressBack::class)->handle($server, $actor); echo "back\n";' | grep -q back || fail "Switch back failed"
[ "$(switch_status)" = standby ] || fail "not in standby after switching back: $(switch_status)"
retry 120 sh -c "[ \"\$(docker exec -w $LR $VPS docker compose exec -T postgres psql -U launchroom -d launchroom -tAc \"SELECT ingress_status->>'mode' FROM servers WHERE is_control_plane\")\" = standby ]" ||
	fail "launchroomd does not report standby after switching back"
[ -z "$(listening 443)" ] && [ -z "$(listening 80)" ] || fail "80/443 still held after switching back"
in_vps docker update --restart=always "$OLD" >/dev/null
in_vps docker start "$OLD" >/dev/null || fail "the old proxy could not start again"
retry 30 sh -c "docker exec $VPS wget -qO- http://127.0.0.1/ | grep -qx old-proxy" || fail "the old proxy does not serve 80 again"
retry 60 sh -c "docker exec $VPS docker run --rm --network host --entrypoint curl $DASHBOARD_IMAGE -fsk --resolve $DOMAIN:18443:127.0.0.1 -o /dev/null https://$DOMAIN:18443/up" ||
	fail "the standby edge does not serve after switching back"
[ "$(psql "SELECT count(*) FROM audit_events WHERE action = 'server.ingress_switched_back'")" = 1 ] || fail "the switch back was not audited"
ok "standby again, the old proxy serves 80/443 as before"

step "launchroom uninstall: the old proxy and the swarm stay as they were"
printf 'uninstall\ndelete\n' | docker exec -i -w "$LR" "$VPS" ./launchroom uninstall >/dev/null
[ -z "$(in_vps docker ps -aq --filter label=launchroom.managed=true)" ] || fail "labelled containers left"
[ -z "$(in_vps docker volume ls -q --filter label=launchroom.managed=true)" ] || fail "labelled volumes left"
in_vps test ! -e "$LR" || fail "$LR still exists"
[ "$(in_vps docker inspect -f '{{.State.Running}} {{.HostConfig.RestartPolicy.Name}}' "$OLD")" = "true always" ] || fail "the old proxy was changed"
[ "$(in_vps docker info --format '{{.Swarm.LocalNodeState}}')" = active ] || fail "the swarm was left"
ok "launchroom removed; $OLD running with restart=always, swarm active"

printf '\nPASS: side-by-side install, standby on loopback, sign-in over the tunnel (V3), switch, switch back, uninstall\n'
