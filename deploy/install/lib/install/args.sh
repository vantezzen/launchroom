# install.sh: options and the root check (docs/11 §1, §2.1).

# usage: the comment at the top of the script (without the generated note).
usage() { sed -n '2,/^set -eu$/p' "$0" 2>/dev/null | sed -e '$d' -e '/^# GENERATED/,/^#$/d' -e 's/^# \{0,1\}//'; }

# shell_quote TEXT: TEXT in single quotes. shell_word WORD: the same, only
# when WORD needs it.
shell_quote() { printf "'%s'" "$(printf '%s' "$1" | sed "s/'/'\\\\''/g")"; }
shell_word() {
	case "$1" in
	"" | *[!A-Za-z0-9._/:=@%+,-]*) shell_quote "$1" ;;
	*) printf '%s' "$1" ;;
	esac
}

parse_args() {
	for arg; do ARGS="$ARGS $(shell_word "$arg")"; done
	while [ $# -gt 0 ]; do
		case "$1" in
		--dir) DIR="${2:?--dir needs a value}"; shift ;;
		--domain) DOMAIN="${2:?--domain needs a value}"; shift ;;
		--version) VERSION="${2:?--version needs a value}"; shift ;;
		--unstable) UNSTABLE=1 ;;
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
		--first-boot) FIRST_BOOT=1 ;;
		--bundle) BUNDLE="${2:?--bundle needs a value}"; shift ;;
		--no-public-ip-detect) DETECT_IP=0 ;;
		--no-hibernation) NO_HIBERNATION=1 ;;
		--skip-port-check) PORT_CHECK=0 ;;
		--side-by-side) SIDE_BY_SIDE=1 ;;
		--allow-unsigned) ALLOW_UNSIGNED=1 ;;
		--restore) RESTORE=1 ;;
		--recovery-kit) KIT="${2:?--recovery-kit needs a file}"; RESTORE=1; shift ;;
		--restore-allow-http) RESTORE_HTTP=1; RESTORE=1 ;;
		--move) LR_MOVE_TOKEN="${2:?--move needs the token from Settings → Move launchroom}"; export LR_MOVE_TOKEN; MOVE=1; shift ;;
		--move-url) MOVE_URL="${2:?--move-url needs an address}"; MOVE=1; shift ;;
		--move-continue) MOVE_CONTINUE=1; MOVE=1 ;;
		--verbose) VERBOSE=1 ;;
		-h | --help) usage; exit 0 ;;
		*) die "unknown option $1 (see --help)" ;;
		esac
		shift
	done
	# A flag wins over LR_HARDEN.
	[ -n "$HARDEN" ] || [ -z "${LR_HARDEN:-}" ] || harden_option "$LR_HARDEN"
	recommended_apply
	if [ "$UNSTABLE" = 1 ] && [ "$VERSION" != "latest" ]; then
		die "--unstable picks the newest release itself; use either --unstable or --version"
	fi
}

# check_root: the installer runs as root (D116): it installs Docker,
# prepares the host and owns the install folder. Without root it stops
# before changing anything and prints the same command with sudo. Two runs
# go on as they are: one on an install this user already owns (installed
# from the docker group before D116), and one an update supervisor started
# (in a container, as root anyway).
check_root() {
	[ "$(id -u)" != 0 ] || return 0
	[ "${LR_BUNDLE_VERIFIED:-}" != 1 ] && [ "${LR_INSTALL_SUPERVISED:-}" != 1 ] || return 0
	[ ! -w "$DIR/.env" ] || return 0
	if [ -f "$0" ]; then
		cmd="sudo sh $(shell_word "$0")$ARGS"
	else
		cmd="curl -fsSL https://launchroom.vantezzen.io/install | sudo sh${ARGS:+ -s --$ARGS}"
	fi
	command -v sudo >/dev/null 2>&1 ||
		die "the installer needs root: it sets up Docker and this server for launchroom. Nothing was changed. This system has no sudo: log in as root and run the command without sudo."
	die "the installer needs root: it sets up Docker and this server for launchroom. Nothing was changed. Run it with sudo:

    $cmd
"
}
