#!/bin/sh
# End-to-end test of the unattended install (`make test-cloud-init`, docs/11
# §2.1g, D179): the cloud-init block of the "Get a server" docs page, run by
# the distribution's own cloud-init on a first boot.
#
# A privileged container with systemd plays the server: Debian or Ubuntu with
# cloud-init and its NoCloud data source, no Docker. The block is taken from
# the docs page; only the download address is replaced by this repo's
# installer (a file, with --bundle and the locally built images' names).
#
#   1. First boot: --recommended really installs Docker (get.docker.com),
#      security updates and fail2ban. The install then stops, because the
#      locally built images can't be pulled: cloud-init reports an error and
#      the next login says the install stopped, why and how to go on.
#   2. The images are loaded and cloud-init runs the same block again: the
#      whole stack starts, no setup link is in any log, the login names the
#      command, and that command prints a link and clears the message.
#   3. A third unattended run (an image of this server) changes nothing.
#
# A container is not a cloud server: the provider's own image, metadata
# service, firewall and console are not covered.
#
#   DISTROS="debian:12 ubuntu:24.04"   which images (default: the pinned two)
#   SKIP_BUILD=1, KEEP=1               as in e2e-install.sh
set -eu

# shellcheck source=deploy/test/lib.sh
. deploy/test/lib.sh

VPS=launchroom-dev-e2e-cloud-init
DASHBOARD_IMAGE=launchroom-dev-e2e-dashboard:test
DAEMON_IMAGE=launchroom-dev-e2e-daemon:test
CADDY_IMAGE=launchroom-dev-e2e-caddy:test
DOMAIN=test.localhost
LR=/root/launchroom
NOTICE=/etc/profile.d/launchroom-setup.sh
DOCS=site/content/docs/getting-started/get-a-server.mdx
TMP="$(mktemp -d)"

in_vps() { docker exec "$VPS" "$@"; }
# login: what an interactive login shell shows.
login() { docker exec "$VPS" bash -lic : 2>/dev/null; }
# cloud_init_done: waits until cloud-init's last stage, which runs the block,
# has ended (cloud-init status can say "error" while it still runs).
cloud_init_done() {
	since=$(date +%s)
	while :; do
		case "$(in_vps systemctl is-active cloud-final.service 2>/dev/null || true)" in active | failed) return 0 ;; esac
		[ $(($(date +%s) - since)) -lt 1200 ] || { boot_log; fail "cloud-init still runs after 20 minutes"; }
		sleep 5
	done
}
boot_log() { in_vps tail -n 80 /var/log/cloud-init-output.log || true; }
# no_link: the setup link is in no log, not in the message, not in the journal.
no_link() {
	if in_vps grep -rqE 'lr_setup_[A-Za-z0-9]|setup\?token=' /var/log "$LR/install.log" "$NOTICE" 2>/dev/null; then fail "a log or the login message has the setup link"; fi
	if in_vps sh -c 'journalctl --no-pager 2>/dev/null | grep -qE "lr_setup_[A-Za-z0-9]|setup\?token="'; then fail "the journal has the setup link"; fi
}
again() {
	in_vps cloud-init clean --logs >/dev/null
	in_vps rm -f /var/log/cloud-init-output.log
	docker restart -t 30 "$VPS" >/dev/null
	retry 60 in_vps systemctl is-active cloud-init-local || :
	cloud_init_done
}

cleanup() {
	status=$?
	rm -rf "$TMP"
	[ "${KEEP:-0}" = 1 ] || docker rm -f -v "$VPS" >/dev/null 2>&1 || true
	exit "$status"
}
trap cleanup EXIT INT TERM

build_images "$DASHBOARD_IMAGE" "$CADDY_IMAGE"

for distro in ${DISTROS:-$LR_E2E_DEBIAN_IMAGE $LR_E2E_UBUNTU_IMAGE}; do
	image="launchroom-dev-e2e-cloud-init:$(printf '%s' "${distro%%@*}" | tr -c 'a-z0-9.\n' '-')"
	step "$distro: a server with cloud-init and without Docker"
	docker build -q --label launchroom.dev=true --build-arg BASE="$distro" -t "$image" - >/dev/null <<'DOCKERFILE'
ARG BASE
FROM $BASE
RUN apt-get update && DEBIAN_FRONTEND=noninteractive apt-get install -y --no-install-recommends \
	systemd systemd-sysv dbus cloud-init iproute2 iptables ca-certificates openssh-server lsb-release \
	&& rm -rf /var/lib/apt/lists/* \
	&& systemctl mask systemd-networkd-wait-online.service systemd-resolved.service
RUN printf 'datasource_list: [NoCloud]\nnetwork: {config: disabled}\nlocale: false\n' >/etc/cloud/cloud.cfg.d/99-test.cfg
STOPSIGNAL SIGRTMIN+3
CMD ["/sbin/init"]
DOCKERFILE

	# The block as the docs show it, with this repo's installer.
	mkdir -p "$TMP/seed"
	printf 'instance-id: e2e-1\nlocal-hostname: e2e-cloud-init\n' >"$TMP/seed/meta-data"
	awk '/^```/ { on = 0 } on { print } /^```yaml/ { on = 1 }' "$DOCS" >"$TMP/seed/docs"
	[ "$(head -n 1 "$TMP/seed/docs")" = '#cloud-config' ] || fail "no cloud-init block in $DOCS"
	grep -q 'https://launchroom.vantezzen.io/install$' "$TMP/seed/docs" || fail "the docs block doesn't download the installer"
	sed -e 's#https://launchroom.vantezzen.io/install#file:///opt/bundle/install/install.sh#' \
		-e "s#sh /root/launchroom-install.sh#LR_DASHBOARD_IMAGE=$DASHBOARD_IMAGE LR_DAEMON_IMAGE=$DAEMON_IMAGE LR_CADDY_IMAGE=CADDY_REF &#" \
		-e "s#--recommended#--recommended --bundle /opt/bundle --domain $DOMAIN --no-public-ip-detect#" "$TMP/seed/docs" >"$TMP/seed/user-data"
	grep -q -- "--bundle /opt/bundle" "$TMP/seed/user-data" || fail "could not adapt the docs block"

	docker rm -f -v "$VPS" >/dev/null 2>&1 || true
	docker create --name "$VPS" --hostname e2e-cloud-init --privileged --cgroupns private \
		--label launchroom.dev=true --tmpfs /run --tmpfs /tmp \
		--mount type=volume,dst=/var/lib/docker,volume-label=launchroom.dev=true \
		--mount type=volume,dst=/var/lib/containerd,volume-label=launchroom.dev=true "$image" >/dev/null
	docker cp -q deploy "$VPS:/opt/bundle"
	docker cp -q "$TMP/seed" "$VPS:/var/lib/cloud/seed/nocloud" 2>/dev/null || {
		mkdir -p "$TMP/cloud/seed" && cp -r "$TMP/seed" "$TMP/cloud/seed/nocloud" && docker cp -q "$TMP/cloud" "$VPS:/var/lib/"
	}

	step "$distro: first boot, stopped by an image that can't be pulled"
	docker start "$VPS" >/dev/null
	retry 60 in_vps test -e "$NOTICE" && login | grep -q 'launchroom is being installed' ||
		echo "    (the running install wasn't caught at login)"
	cloud_init_done
	in_vps grep -q 'makes these changes outside the install folder without asking' /var/log/cloud-init-output.log || { boot_log; fail "no list of changes"; }
	in_vps docker version --format 'Docker {{.Server.Version}}' || { boot_log; fail "Docker was not installed"; }
	in_vps test -s /etc/apt/apt.conf.d/52launchroom-security-updates || { boot_log; fail "no automatic security updates"; }
	in_vps fail2ban-client status sshd >/dev/null || { boot_log; fail "fail2ban's SSH jail doesn't run"; }
	in_vps cloud-init status 2>/dev/null | grep -q 'status: error' || { boot_log; fail "cloud-init doesn't report the failed install"; }
	login >"$TMP/login"
	grep -q 'The launchroom install stopped before it was done.' "$TMP/login" || { cat "$TMP/login"; fail "the login doesn't say the install stopped"; }
	in_vps grep launchroom /var/log/cloud-init-output.log | grep -q 'launchroom: error:' || { boot_log; fail "the command from the login message shows no error"; }
	cat "$TMP/login"
	ok "Docker, updates and fail2ban are set up; the failure shows at login"

	step "$distro: the same block again, with the images there"
	docker save "$CADDY_IMAGE" | docker exec -i "$VPS" docker load -q
	caddy_digest="$(digest_in "$VPS" "$CADDY_IMAGE")"
	build_daemon "$DAEMON_IMAGE" "$caddy_digest"
	docker save "$DASHBOARD_IMAGE" "$DAEMON_IMAGE" | docker exec -i "$VPS" docker load -q
	in_vps sed -i "s#CADDY_REF#docker.io/library/${CADDY_IMAGE%%:*}@$caddy_digest#" /var/lib/cloud/seed/nocloud/user-data
	again
	in_vps cloud-init status 2>/dev/null | grep -q 'status: done' || { boot_log; in_vps cloud-init status --long || true; fail "the install failed"; }
	in_vps grep -q "launchroom is running at https://$DOMAIN" /var/log/cloud-init-output.log || { boot_log; fail "the install didn't finish"; }
	no_link
	login >"$TMP/login"
	grep -qx "    $LR/launchroom setup-token" "$TMP/login" || { cat "$TMP/login"; fail "the login doesn't name the command"; }
	cat "$TMP/login"
	ok "installed unattended, no setup link in a log"
	in_vps "$LR/launchroom" setup-token | grep -q "https://$DOMAIN/setup?token=lr_setup_" || fail "setup-token printed no link"
	[ -z "$(login)" ] || fail "the login message is still there"
	ok "setup-token prints the link and clears the message"

	step "$distro: a third unattended run"
	key="$(in_vps sed -n 's/^APP_KEY=//p' "$LR/.env")"
	again
	in_vps cloud-init status 2>/dev/null | grep -q 'status: done' || { boot_log; fail "the third run failed"; }
	[ "$(in_vps sed -n 's/^APP_KEY=//p' "$LR/.env")" = "$key" ] || fail "the third run changed APP_KEY"
	in_vps grep -q 'this server needs no changes outside the install folder' /var/log/cloud-init-output.log || { boot_log; fail "the third run changed the server"; }
	no_link
	ok "nothing changed"
	docker rm -f -v "$VPS" >/dev/null
	rm -rf "$TMP/seed" "$TMP/cloud"
done
step "all unattended installs passed"
