# Docker when it is missing (docs/11 §1). Expects INSTALL_DOCKER and
# NO_INSTALL_DOCKER from the including script, and lib/apt.sh.

# install_docker: Docker Engine with the compose plugin through Docker's
# official convenience script (https://get.docker.com), when Docker is
# missing on Linux. The script picks the distribution's packages, uses sudo
# itself when we are not root, and installs docker-compose-plugin. Asks
# first; without a terminal only with --install-docker (LR_INSTALL_DOCKER=1).
# --no-install-docker (LR_NO_INSTALL_DOCKER=1) never installs. Its output
# goes to the log (the progress view shows its last line).
install_docker() {
	manual="Install Docker Engine >= 24 with the compose plugin (https://docs.docker.com/engine/install/), then run this again."
	[ "$NO_INSTALL_DOCKER" != 1 ] || die "Docker is not installed. $manual"
	if [ "$(id -u)" != 0 ] && ! command -v sudo >/dev/null 2>&1; then
		die "Docker is not installed, and installing it needs root. Run this as root, or install Docker first (https://docs.docker.com/engine/install/)."
	fi
	if [ "$INSTALL_DOCKER" != 1 ]; then
		has_tty || die "Docker is not installed. $manual To install it with Docker's official script (get.docker.com) instead, run this again with --install-docker."
		ask "Docker is not installed. Install it now with Docker's official script (get.docker.com)?" ||
			die "Docker is not installed. $manual"
	fi
	say "installing Docker Engine with Docker's official script (https://get.docker.com)"
	script="$(mktemp)"
	download https://get.docker.com "$script" || { rm -f "$script"; die "could not download https://get.docker.com"; }
	apt_wait
	# Other programs may still take apt's lock in between: apt-get waits for it.
	apt_conf="$(mktemp)"
	printf 'DPkg::Lock::Timeout "%s";\n' "$APT_LOCK_SECONDS" >"$apt_conf"
	chmod 644 "$apt_conf"
	# The usual umask: the installer runs with 077, and apt's sandbox user must
	# read the keyring and sources file the script writes.
	(umask 022 && run env APT_CONFIG="$apt_conf" sh "$script") || { rm -f "$script" "$apt_conf"; die "Docker's install script failed (see its output above)."; }
	rm -f "$script" "$apt_conf"
	if command -v systemctl >/dev/null 2>&1; then
		if [ "$(id -u)" = 0 ]; then systemctl enable --now docker >/dev/null 2>&1 || true; else sudo systemctl enable --now docker >/dev/null 2>&1 || true; fi
	fi
	command -v docker >/dev/null 2>&1 || die "Docker's install script finished, but docker is still not on PATH."
	if [ "$(id -u)" != 0 ] && ! docker version >/dev/null 2>&1; then
		die "Docker is installed. Your user can't use it yet: run 'sudo usermod -aG docker $(id -un)', log out and back in, then run this again."
	fi
	say "Docker installed: $(docker version --format '{{.Server.Version}}' 2>/dev/null || echo 'version unknown')"
}
