# server.sh step 1: what launchroomd needs from this server (docs/11 §3).
# Docker, inotify, AppArmor, swap and disk/clock come from the shared modules.

check_prerequisites() {
	case "$OS" in
	Linux)
		recommended_list
		# Rootless Docker is set up per user: never install the system daemon for it.
		if ! command -v docker >/dev/null 2>&1; then
			[ "$ROOTLESS" = 0 ] || die "Docker is not installed. Set up rootless Docker first (https://docs.docker.com/engine/security/rootless/)."
			install_docker
		fi
		case "$(command -v docker)" in
		/snap/*) die "Docker from snap is not supported (it cannot see files outside your home folder). Install Docker Engine from docs.docker.com." ;;
		esac
		server_version="$(docker version --format '{{.Server.Version}}' 2>/dev/null)" ||
			die "cannot talk to the Docker daemon. Is it running, and may this user use it (root or the docker group)?"
		;;
	Darwin)
		command -v docker >/dev/null 2>&1 || die "no Docker found. Install and start $MAC_ENGINES."
		server_version="$(docker version --format '{{.Server.Version}}' 2>/dev/null)" ||
			die "cannot talk to Docker. Start OrbStack, Docker Desktop or Colima (colima start) and run this again."
		;;
	*) die "launchroom servers run on Linux or macOS (found $OS)." ;;
	esac
	[ "${server_version%%.*}" -ge 24 ] 2>/dev/null || die "Docker Engine >= 24 is required (found $server_version)."
	docker compose version >/dev/null 2>&1 || die "the Docker compose plugin is missing (https://docs.docker.com/compose/install/)."
	[ "$OS" != Darwin ] || check_macos
	check_ports
}

# check_ports: a server that serves traffic needs 80 and 443 (docs/11
# §2.1d). The installer doesn't know the server's roles, so it warns and
# goes on: the server can still build and run apps. Skipped on a Mac (it
# never serves traffic) and when launchroom's own Caddy holds them.
check_ports() {
	[ "$OS" = Linux ] || return 0
	[ -z "$(docker ps -q --filter label=launchroom.managed=true --filter name=lr-system-caddy 2>/dev/null)" ] || return 0
	port_report "80 443" || return 0
	fix="Free them before it serves public traffic."
	[ -z "$PORT_FIXES" ] || fix="If nothing on this server needs it, free them with:
$PORT_FIXES"
	warn "ports 80 and 443 are in use. This server can build and run apps, but it can't serve public traffic until they are free:
$PORT_LINES
  $fix"
}

