# install.sh step 1: what the control plane needs from this server (docs/11
# §2.1). Docker, inotify, AppArmor, swap and disk/clock come from the shared
# modules (lib/docker.sh, lib/inotify.sh, lib/apparmor.sh, lib/swap.sh,
# lib/health.sh).

check_prerequisites() {
	[ "$(uname -s)" = "Linux" ] || die "the control plane runs on Linux (found $(uname -s)). Docker Desktop is only supported for build servers and development."
	for tool in awk sed tr head base64 grep; do
		command -v "$tool" >/dev/null 2>&1 || die "missing required tool: $tool"
	done
	check_ports
	recommended_list
	command -v docker >/dev/null 2>&1 || install_docker
	case "$(command -v docker)" in
	/snap/*) die "Docker from snap is not supported (it cannot see files outside your home folder). Install Docker Engine from docs.docker.com." ;;
	esac
	server_version="$(docker version --format '{{.Server.Version}}' 2>/dev/null)" ||
		die "cannot talk to the Docker daemon. Is it running, and may this user use it (root or the docker group)?"
	[ "${server_version%%.*}" -ge 24 ] 2>/dev/null || die "Docker Engine >= 24 is required (found $server_version)."
	docker compose version >/dev/null 2>&1 ||
		die "the Docker compose plugin is missing (https://docs.docker.com/compose/install/linux/)."
	check_side_by_side

	mem_kb="$(awk '/^MemTotal:/ { print $2 }' /proc/meminfo 2>/dev/null || echo 0)"
	if [ "${mem_kb:-0}" -lt 1900000 ]; then
		warn "this server has less than 2 GB of memory. The control plane fits, but builds may run out of memory without swap or a separate build server."
	fi
}

# check_ports: 80 and 443 must be free for launchroom's edge (docs/11
# §2.1d). Runs before Docker or anything else is installed. Names who
# holds a port and how to free it. Skipped when our own Caddy holds them
# (a re-run) and with --skip-port-check. When a known platform's proxy holds
# them, it offers the side-by-side install (D141, lib/install/side-by-side.sh):
# launchroom's edge then waits on loopback until the user switches on the
# server page.
check_ports() {
	[ "$PORT_CHECK" = 1 ] || return 0
	if command -v docker >/dev/null 2>&1 &&
		[ -n "$(docker ps -q --filter label=launchroom.managed=true --filter name=lr-system-caddy 2>/dev/null)" ]; then
		SIDE_BY_SIDE=0
		return 0
	fi
	if ! port_report "80 443"; then
		[ "$SIDE_BY_SIDE" = 0 ] || say "ports 80 and 443 are free, so launchroom installs normally (no side-by-side install needed)"
		SIDE_BY_SIDE=0
		return 0
	fi
	detect_platform
	if [ "$SIDE_BY_SIDE" = 1 ]; then
		[ -n "$PLATFORM" ] || PLATFORM=other
		return 0
	fi
	if [ -n "$PLATFORM_NAME" ] && has_tty &&
		ask "$PLATFORM_NAME's proxy holds ports 80 and 443. Install launchroom beside it and switch later?"; then
		SIDE_BY_SIDE=1
		return 0
	fi
	fix="Stop it, then run the installer again."
	[ -z "$PORT_FIXES" ] || fix="If nothing on this server needs it, stop it and run the installer again:
$PORT_FIXES"
	die "launchroom serves your apps and the dashboard on ports 80 and 443, and they are in use:
$PORT_LINES
  $fix
  To install beside it and switch later, add --side-by-side --domain <dashboard name>.
  To install anyway (the dashboard then only answers on 127.0.0.1:8000), add --skip-port-check.
  Nothing was changed."
}
