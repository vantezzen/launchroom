# install.sh on an existing install: the update through launchroomd's
# update supervisor (docs/11 §4.4).

# supervised_update: on an existing install, hands the update to
# launchroomd's update supervisor (`launchroomd update-local`, docs/11 §4.4),
# which backs up the managed files and dumps the database, runs this
# bundle's installer (with LR_INSTALL_SUPERVISED=1, so it doesn't hand over
# again) and goes back to the previous files and database if it fails. It
# runs from the install's current (known-good) launchroomd image with the
# Docker socket and the folder, like an update from the dashboard. Returns 1
# (and the installer goes on by itself) for a fresh install, a restore, a
# move, a run started by a supervisor, or a launchroomd too old for it.
supervised_update() {
	[ "$RESTORE" = 0 ] && [ "$MOVE" = 0 ] || return 1
	[ "${LR_BUNDLE_VERIFIED:-}" != 1 ] && [ "${LR_INSTALL_SUPERVISED:-}" != 1 ] || return 1
	is_update || return 1
	image="$(env_get LR_DAEMON_IMAGE)"
	[ -n "$image" ] && docker image inspect "$image" >/dev/null 2>&1 || return 1
	if ! docker run --rm --network none --label launchroom.managed=true --label launchroom.role=updater \
		--entrypoint /usr/local/bin/launchroomd "$image" update-local --probe >/dev/null 2>&1; then
		warn "this install's launchroomd can't take a backup before updating; updating without one."
		return 1
	fi
	step "Updating launchroom"
	say "files and database are backed up first, and a failed update goes back to them"
	socket="${LR_DOCKER_SOCKET:-/var/run/docker.sock}"
	set -- run --rm -i --label launchroom.managed=true --label launchroom.role=updater \
		-v "$socket:/var/run/docker.sock" -v "$DIR:$DIR"
	case "$BUNDLE" in "$DIR"/*) ;; *) set -- "$@" -v "$BUNDLE:$BUNDLE:ro" ;; esac
	set -- "$@" --entrypoint /usr/local/bin/launchroomd "$image" update-local --dir "$DIR" --bundle "$BUNDLE"
	for key in LR_DASHBOARD_IMAGE LR_DAEMON_IMAGE LR_CADDY_IMAGE LR_POSTGRES_IMAGE LR_VALKEY_IMAGE LR_ZOT_IMAGE \
		LR_HEADSCALE_IMAGE LR_COMPOSE_IMAGE LAUNCHROOM_RELEASE_BASE; do
		eval "value=\${$key:-}"
		[ -z "$value" ] || set -- "$@" --env "$key=$value"
	done
	set -- "$@" --
	[ -z "$DOMAIN" ] || set -- "$@" --domain "$DOMAIN"
	[ "$DETECT_IP" = 1 ] || set -- "$@" --no-public-ip-detect
	[ "$UNSTABLE" = 0 ] || set -- "$@" --unstable
	run_forward docker "$@" || die "the update did not finish (see above). Run $DIR/launchroom doctor to see where things stand."
	step_done "Updated launchroom"
}

# is_update: this folder holds an install whose launchroomd is connected
# (the case supervised_update takes; plan_steps counts its steps).
is_update() {
	[ -f "$DIR/.env" ] && [ -f "$DIR/daemon-compose.yml" ] && [ -f "$DIR/data/daemon/enrollment.json" ]
}
