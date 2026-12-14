# server.sh on a rootless Docker host (docs/11 §3.2, D49).

docker_is_rootless() {
	docker info --format '{{range .SecurityOptions}}{{.}} {{end}}' 2>/dev/null | grep -q 'name=rootless'
}

# setup_rootless: checks and settings for a rootless Docker host (D49):
# the user's Docker socket, RootlessKit's API socket for the edge ports,
# the unprivileged port range, and the compose override that hands the API
# socket to dockerd-guard. Nothing outside the install folder is changed;
# the sysctl is only checked and explained.
setup_rootless() {
	if [ "$ROOTLESS" != 1 ]; then
		if docker_is_rootless; then
			die "this Docker daemon runs rootless. Re-run with --rootless (… | sh -s -- --rootless)."
		fi
		rm -f "$DIR/compose.rootless.yml"
		unset_env COMPOSE_FILE
		return 0
	fi
	docker_is_rootless || die "--rootless was given, but this Docker daemon is not rootless (docker info shows no name=rootless)."
	runtime_dir="${XDG_RUNTIME_DIR:-/run/user/$(id -u)}"
	socket=""
	case "${DOCKER_HOST:-}" in unix://*) socket="${DOCKER_HOST#unix://}" ;; esac
	[ -n "$socket" ] || socket="$runtime_dir/docker.sock"
	[ -S "$socket" ] || die "the rootless Docker socket $socket does not exist (set DOCKER_HOST=unix:///path/to/docker.sock)."
	api="${LR_ROOTLESSKIT_API:-$runtime_dir/dockerd-rootless/api.sock}"
	[ -S "$api" ] || die "RootlessKit's API socket $api does not exist; launchroom needs it to expose ports 80 and 443 (set LR_ROOTLESSKIT_API)."
	start="$(cat /proc/sys/net/ipv4/ip_unprivileged_port_start 2>/dev/null || echo 1024)"
	if [ "$start" -gt 80 ] 2>/dev/null; then
		die "ports 80 and 443 need net.ipv4.ip_unprivileged_port_start <= 80 (it is $start). As root, once: sysctl -w net.ipv4.ip_unprivileged_port_start=80, and add that line to a file in /etc/sysctl.d/ to keep it after a reboot."
	fi
	[ -e /dev/net/tun ] || warn "/dev/net/tun is missing: this server cannot join the private network to other servers."
	if [ "$(docker info --format '{{.CgroupDriver}}' 2>/dev/null)" = none ]; then
		warn "rootless Docker runs without cgroups here: CPU, memory and process limits of apps are not enforced. Use cgroup v2 with systemd delegation (docs.docker.com/engine/security/rootless/#limiting-resources)."
	fi
	set_env LR_DOCKER_SOCKET "$socket"
	set_env LR_ROOTLESSKIT_API "$api"
	set_env COMPOSE_FILE "compose.yml:compose.rootless.yml"
	# MANAGED FILE (replaced by every run): hands RootlessKit's API to the guard.
	cat >"$DIR/compose.rootless.yml" <<'LAUNCHROOM_ROOTLESS_EOF'
# Rootless Docker (server.sh --rootless, docs/11 §3.2, D49). MANAGED FILE.
# Rootless Docker can't lower a container's OOM score below 0.
services:
  dockerd-guard:
    oom_score_adj: 0
    environment:
      LR_GUARD_ROOTLESSKIT_API: /run/rootlesskit/api.sock
    volumes:
      - ${LR_ROOTLESSKIT_API:?}:/run/rootlesskit/api.sock
  launchroomd:
    oom_score_adj: 0
LAUNCHROOM_ROOTLESS_EOF
	say "rootless Docker: socket $socket, edge ports through $api"
}
