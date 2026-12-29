# --recommended (LR_RECOMMENDED=1; docs/11 §2.1g, D179): the recommended
# answer to every question about a change outside the install folder, given
# at once. Each step still decides whether this server needs its change, and
# --no-install-docker and --no-harden (or --harden=…) win.

# recommended_apply: sets what the single options set (after the arguments
# and LR_HARDEN are read).
recommended_apply() {
	[ "$RECOMMENDED" = 1 ] || return 0
	INSTALL_DOCKER=1 RAISE_INOTIFY=1 TUNE_NETWORK=1 ALLOW_BUILDKIT_USERNS=1 CREATE_SWAP=1
	[ -n "$HARDEN" ] || harden_option all
}

# recommended_list: what this run is going to change outside the install
# folder, before the first of these changes.
recommended_list() {
	[ "$RECOMMENDED" = 1 ] && [ "${LR_BUNDLE_VERIFIED:-}" != 1 ] && [ "${LR_INSTALL_SUPERVISED:-}" != 1 ] || return 0
	_rl_list=""
	if ! command -v docker >/dev/null 2>&1 && [ "$NO_INSTALL_DOCKER" != 1 ]; then
		recommended_add "install Docker with Docker's official script (get.docker.com)"
	fi
	if [ "$(id -u)" = 0 ]; then
		! inotify_low || recommended_add "raise the inotify limits ($INOTIFY_FILE)"
		! network_untuned || recommended_add "tune the network settings so sites load faster ($NETWORK_FILE)"
		! apparmor_missing || recommended_add "allow user namespaces for launchroom's build container ($APPARMOR_PROFILE)"
		! swap_missing || recommended_add "create a 2 GB swap file ($SWAP_FILE)"
		for _rl_m in $(harden_missing); do
			case " $HARDEN " in *" $_rl_m "*) recommended_add "turn on $(harden_name "$_rl_m")" ;; esac
		done
	fi
	if [ -z "$_rl_list" ]; then
		say "--recommended: this server needs no changes outside the install folder."
		return 0
	fi
	say "--recommended makes these changes outside the install folder without asking:"
	printf '%s\n' "$_rl_list" | while IFS= read -r _rl_line; do say "- $_rl_line"; done
}

recommended_add() {
	_rl_list="${_rl_list:+$_rl_list
}$1"
}
