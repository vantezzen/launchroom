# server.sh: options and the root check (docs/11 §1, §3).

parse_args() {
	while [ $# -gt 0 ]; do
		case "$1" in
		--rootless) ROOTLESS=1 ;;
		--install-docker) INSTALL_DOCKER=1 ;;
		--no-install-docker) NO_INSTALL_DOCKER=1 ;;
		--raise-inotify) RAISE_INOTIFY=1 ;;
		--tune-network) TUNE_NETWORK=1 ;;
		--allow-buildkit-userns) ALLOW_BUILDKIT_USERNS=1 ;;
		--create-swap) CREATE_SWAP=1 ;;
		--harden) harden_option all ;;
		--harden=*) harden_option "${1#--harden=}" ;;
		--no-harden) harden_option none ;;
		--recommended) RECOMMENDED=1 ;;
		--verbose) VERBOSE=1 ;;
		-h | --help) sed -n '2,/^set -eu$/p' "$0" 2>/dev/null | sed -e '$d' -e '/^# GENERATED/,/^#$/d' -e 's/^# \{0,1\}//'; exit 0 ;;
		*) die "unknown option $1 (see --help)" ;;
		esac
		shift
	done
	# A flag wins over LR_HARDEN.
	[ -n "$HARDEN" ] || [ -z "${LR_HARDEN:-}" ] || harden_option "$LR_HARDEN"
	recommended_apply
}

# check_root: on Linux the installer runs as root (D116), except for
# rootless Docker, which belongs to a user. Without root it stops before
# changing anything and prints the command with sudo. On a Mac it runs as
# the user whose Docker it uses, never as root. A self-update (in a
# container, LR_BUNDLE_VERIFIED=1) and a re-run on an install this user
# already owns go on as they are.
check_root() {
	[ "${LR_BUNDLE_VERIFIED:-}" != 1 ] || return 0
	if [ "$OS" = Darwin ]; then
		[ "$(id -u)" != 0 ] ||
			die "on a Mac, run the command without sudo: Docker runs as your user there. Nothing was changed."
		return 0
	fi
	[ "$(id -u)" != 0 ] && [ "$ROOTLESS" = 0 ] || return 0
	[ ! -w "$DIR/.env" ] || return 0
	! docker_is_rootless || return 0
	command -v sudo >/dev/null 2>&1 ||
		die "setting up a server needs root: launchroom installs Docker if it's missing and prepares this server. Nothing was changed. This system has no sudo: log in as root and run the command without sudo."
	die "setting up a server needs root: launchroom installs Docker if it's missing and prepares this server. Nothing was changed. Run it with sudo:

    curl -fsSL $LR_CONTROL_PLANE_URL/install/server.sh | sudo env${LR_JOIN_TOKEN:+ LR_JOIN_TOKEN=$LR_JOIN_TOKEN} LR_CP_KEY=$LR_CP_KEY LR_CONTROL_PLANE_URL=$LR_CONTROL_PLANE_URL sh
"
}
