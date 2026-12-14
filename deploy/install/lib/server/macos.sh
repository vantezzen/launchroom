# server.sh on a Mac (docs/11 §3.3, D53): launchroomd runs inside the Linux VM
# of OrbStack, Docker Desktop or Colima. A Mac builds (and, with OrbStack or
# Colima, runs apps); it never serves public traffic.

MAC_ENGINES="OrbStack (orbstack.dev), Docker Desktop (docker.com/products/docker-desktop) or Colima (brew install colima docker docker-compose, then colima start)"

# check_macos: launchroomd runs inside the Linux VM of a supported engine
# (D53). Finds the engine and the socket the docker CLI uses, and refuses
# anything else: a remote engine, an unknown one, rootless, a folder the
# VM cannot see.
check_macos() {
	[ "$ROOTLESS" != 1 ] || die "--rootless is for Linux servers. On a Mac, Docker runs in the engine's VM; run this without --rootless."
	endpoint="${DOCKER_HOST:-}"
	[ -n "$endpoint" ] || endpoint="$(docker context inspect --format '{{.Endpoints.docker.Host}}' 2>/dev/null || true)"
	case "$endpoint" in
	unix://*) ;;
	*) die "the docker command talks to ${endpoint:-an unknown endpoint}, not to an engine on this Mac. Use the local engine (docker context use orbstack, desktop-linux or colima) and run this again." ;;
	esac
	info="$(docker info --format '{{.OperatingSystem}}|{{.Name}}' 2>/dev/null || true)"
	case "$info" in
	"Docker Desktop|"*) MAC_ENGINE=docker-desktop ;;
	"OrbStack|"*) MAC_ENGINE=orbstack ;;
	*"|colima" | *"|colima-"*) MAC_ENGINE=colima ;;
	*) die "this Docker engine (${info%%|*}) is not supported on macOS. Use $MAC_ENGINES. Rancher Desktop, Podman and others are not supported." ;;
	esac
	arch="$(docker info --format '{{.Architecture}}' 2>/dev/null || true)"
	case "$arch" in
	x86_64 | aarch64) ;;
	*) die "the engine's VM runs ${arch:-an unknown architecture}; launchroom needs x86_64 or aarch64." ;;
	esac
	if docker_is_rootless; then
		die "this engine runs Docker rootless, which launchroom does not support on macOS."
	fi
	case "$DIR" in
	/*) abs="$DIR" ;;
	*) abs="$(pwd)/$DIR" ;;
	esac
	case "$abs" in
	"$HOME"/*) ;;
	*)
		[ "$MAC_ENGINE" != colima ] || die "Colima only shares your home folder with its VM. Install under $HOME (unset LAUNCHROOM_DAEMON_DIR)."
		warn "$abs is outside your home folder; make sure $(mac_engine_name) shares it with its VM (file sharing settings)."
		;;
	esac
	say "macOS: $(mac_engine_name) ($arch VM), Docker $server_version at ${endpoint#unix://}"
}

mac_engine_name() {
	case "$MAC_ENGINE" in
	docker-desktop) printf 'Docker Desktop' ;;
	orbstack) printf 'OrbStack' ;;
	colima) printf 'Colima' ;;
	esac
}

# mac_model: the Mac's model name ("Mac mini", "MacBook Pro") for the device
# picture; the VM cannot see it. -detailLevel mini leaves out serial numbers
# and UUIDs. Prints nothing when unknown.
mac_model() {
	model="$(system_profiler -detailLevel mini SPHardwareDataType 2>/dev/null | sed -n 's/^ *Model Name: *//p' | head -n 1)"
	[ -n "$model" ] || model="$(sysctl -n hw.model 2>/dev/null || true)"
	if printf '%s' "$model" | grep -Eq '^[A-Za-z][A-Za-z0-9 ,.()-]{0,63}$'; then
		printf '%s' "$model"
	fi
}

# setup_macos: the settings of a Mac install (D53). dockerd-guard mounts the
# engine's socket as the VM sees it (/var/run/docker.sock, the default),
# never the Mac-side socket of the docker CLI, so LR_DOCKER_SOCKET stays unset.
setup_macos() {
	set_env LR_HOST_OS darwin
	set_env LR_HOST_MODEL "$(mac_model)"
	unset_env LR_DOCKER_SOCKET
	if [ "$MAC_ENGINE" = docker-desktop ]; then
		warn "Docker Desktop: this Mac can build, but not run apps (Docker Desktop opens published ports on the Mac, not on the private network). Use OrbStack or Colima to run apps here."
	fi
}

# macos_notes: how the containers come back after a restart. They use
# Docker's restart policy; the engine has to start at login.
macos_notes() {
	case "$MAC_ENGINE" in
	orbstack) ui_text "Keep OrbStack's \"Start at login\" on (OrbStack > Settings) so launchroomd comes back after a restart." ;;
	docker-desktop) ui_text "Keep \"Start Docker Desktop when you sign in\" on (Settings > General) so launchroomd comes back after a restart." ;;
	colima) ui_text "To start Colima at login: brew services start colima. Otherwise run colima start after a restart." ;;
	esac
	ui_text "A sleeping Mac is unreachable: for a build server, turn on \"Prevent automatic sleeping\" (System Settings > Energy)."
}

