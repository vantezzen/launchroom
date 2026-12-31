# install.sh --move: launchroom moves here from another server (docs/14
# §13.4, docs/11 §2.2a). join → hand-over → takeover → finish, from wherever
# an earlier run stopped. launchroom:move:receive prints its progress for
# people on stderr (the code to compare, "Waiting for the code to be
# confirmed…"): relay shows those lines under the step.

# A move goes into a fresh folder, or continues one it started (its state in
# data/backups/move, its options in .move). It never overwrites a running install.
# --move-continue (`./launchroom move continue`) takes the token from the state
# and the options from .move.
check_move_target() {
	[ "$RESTORE" = 0 ] || die "--move and --restore can't be combined"
	if [ "$MOVE_CONTINUE" = 1 ]; then
		[ -f "$DIR/.move" ] || die "no move is in progress in $DIR. Moves start with the command from Settings → Move launchroom in the old dashboard."
		[ -n "$DOMAIN" ] || DOMAIN="$(move_option domain)"
		[ -n "$MOVE_URL" ] || MOVE_URL="$(move_option move-url)"
		[ "$(move_option detect-ip)" != 0 ] || DETECT_IP=0
		[ "$(move_option port-check)" != 0 ] || PORT_CHECK=0
		say "continuing the move in $DIR"
		return
	fi
	[ -n "${LR_MOVE_TOKEN:-}" ] || die "--move needs the token from Settings → Move launchroom in the old dashboard"
	if [ -f "$DIR/.env" ] && [ ! -f "$DIR/data/backups/move/token" ] && [ ! -f "$DIR/.move" ]; then
		die "$DIR already holds a launchroom install. A move needs a new server (or an empty --dir)."
	fi
	[ -f "$DIR/.move" ] || : >"$DIR/.move"
}

# move_option KEY: a value .move recorded for `./launchroom move continue`.
move_option() { sed -n "s/^$1=//p" "$DIR/.move" 2>/dev/null | tail -n 1; }

# move_record: what a continued move needs again (.move, next to .env): the
# bundle this move runs from (a downloaded one stays in .tmp until the move
# finished) and the options that change what the installer writes.
move_record() {
	{
		printf 'bundle=%s\n' "$BUNDLE"
		printf 'domain=%s\n' "$DOMAIN"
		printf 'move-url=%s\n' "$MOVE_URL"
		printf 'detect-ip=%s\n' "$DETECT_IP"
		printf 'port-check=%s\n' "$PORT_CHECK"
	} >"$DIR/.move.tmp"
	mv "$DIR/.move.tmp" "$DIR/.move"
}

# receive ARGS...: launchroom:move:receive in a one-off dashboard container
# (the token by environment, never argv), output (JSON) on stdout, its
# messages under the step. receive_quiet: its messages only in the log.
receive() { receive_with relay "$@"; }
receive_quiet() { receive_with run "$@"; }
receive_with() {
	how="$1"
	shift
	set -- dashboard php artisan launchroom:move:receive "$@" --json
	[ -z "$MOVE_URL" ] || set -- "$@" --url="$MOVE_URL"
	LR_MOVE_HOSTNAME="${LR_MOVE_HOSTNAME:-$(hostname 2>/dev/null || echo new-server)}"
	export LR_MOVE_HOSTNAME
	"$how" dc run --rm -T -e LR_MOVE_TOKEN -e LR_MOVE_HOSTNAME "$@"
}

move_state_file() { dc run --rm --no-deps --user 0 --entrypoint sh dashboard -c "[ ! -f /data/backups/move/$1 ] || cat /data/backups/move/$1"; }

# move_prove_server: this machine's launchroomd already enrolled with the old
# dashboard (a cancelled move keeps the server it joined, D103) and can't
# enroll again, so the claim names that server and proves it with its
# identity key. A one-off root container reads the key (root's, 0600) from
# the read-only data folder; only the signature is left in the move's state.
move_prove_server() {
	relay dc run --rm -T --user 0 -e LR_MOVE_TOKEN -v "$DIR/data/daemon:/run/launchroom-server:ro" \
		dashboard php artisan launchroom:move:receive --prove-server=/run/launchroom-server --json >/dev/null
}

# move_join: claims the move (both sides show a code the owner compares),
# then enrolls this server's launchroomd with the OLD dashboard as a regular
# server, so every app, database and volume can move here first. A machine
# that is already a server of the old dashboard continues as that server.
move_join() {
	say "connecting to the old dashboard"
	unenroll="as root: cd $DIR && docker compose stop launchroomd && rm -rf data/daemon"
	again="cd $DIR && ./launchroom move continue"
	adopt_server
	if [ -f "$DIR/data/daemon/enrollment.json" ]; then
		say "this machine is already connected to launchroom; checking which server it is"
		move_prove_server || die "could not read this machine's connection (see above). If it belongs to another launchroom, remove it ($unenroll), then run: $again"
	fi
	out="$(receive --join)" || {
		[ ! -f "$DIR/data/daemon/enrollment.json" ] ||
			warn "if the old dashboard refused this machine's existing connection, remove it ($unenroll), then run: $again"
		die "could not join the move (see above). To retry, run: $again"
	}
	url="$(printf '%s' "$out" | json_field url)"
	[ -n "$url" ] || die "the old dashboard's address is unknown"
	key="$(move_state_file cp-key)"
	[ -n "$key" ] || die "the old dashboard did not name its signing key"
	printf '%s\n' "$key" >"$DIR/data/daemon/cp-key"
	connected="$(printf '%s' "$out" | json_field connected)"
	token="$(move_state_file join-token)"
	env_set LR_CONTROL_PLANE_URL "$url"
	if [ -n "$connected" ]; then
		say "this machine is already connected to $url as $connected. The move continues with that server."
	elif [ -n "$token" ] && [ -f "$DIR/data/daemon/enrollment.json" ]; then
		# An older dashboard: it issued a join token this launchroomd can't use.
		dc run --rm --no-deps --user 0 --entrypoint rm dashboard -f /data/backups/move/join-token
		die "this machine is already connected to launchroom, so it can't use the join token, and the old dashboard can't continue the move with it (it runs an older release). Cancel the move there, update the old dashboard, then start a new move."
	elif [ -n "$token" ]; then
		printf '%s\n' "$token" >"$DIR/data/daemon/join-token"
		env_set LR_JOIN_TOKEN_FILE /data/join-token
		say "starting launchroomd for $url"
		run dc up -d launchroomd
		i=0
		until [ -f "$DIR/data/daemon/enrollment.json" ]; do
			i=$((i + 1))
			[ "$i" -le 90 ] || die "launchroomd did not enroll with the old dashboard within 3 minutes. Check ./launchroom logs launchroomd"
			sleep 2
		done
		rm -f "$DIR/data/daemon/join-token"
		dc run --rm --no-deps --user 0 --entrypoint rm dashboard -f /data/backups/move/join-token
	fi
	env_set LR_JOIN_TOKEN_FILE ""
	run dc up -d launchroomd
	[ -n "$connected" ] || say "this server joined launchroom at $url."
}

# move_handover: waits (the apps and data move meanwhile, driven from the old
# dashboard), then restores the old dashboard's final dump and keys here.
move_handover() {
	say "now continue in the old dashboard: Settings → Move launchroom. Keep this running;"
	say "it finishes the move when you hand over. If it stops, run: cd $DIR && ./launchroom move continue"
	receive --handover --force >/dev/null || {
		receive_quiet --abort="the new server could not restore the hand-over" || true
		die "the hand-over failed (see above). The old dashboard takes changes again; to try again, run: cd $DIR && ./launchroom move continue"
	}
	say "the old dashboard's data and keys are here"
}

# move_local_state: where the move stands in this server's database: none
# (nothing restored yet), ready (restored, not taken over) or done (taken
# over). Releases without the check answer nothing, which counts as none.
move_local_state() {
	dc run --rm -T dashboard php artisan launchroom:move:takeover --status --json 2>/dev/null | json_field state || true
}

# move_install: the restored keys, secrets and mesh state into place. The
# installer that restored them is the one that installs them (the restore
# folder holds plaintext keys and goes when it exits).
move_install() {
	dc stop launchroomd >/dev/null 2>&1 || true
	rm -f "$DIR/data/daemon/control-plane.json"
	env_set LR_CONTROL_PLANE_URL ""
	install_restored_files /data/backups/move/restore
	dc run --rm --no-deps --user 0 --entrypoint rm dashboard -rf /data/backups/move/restore
}

# move_take_over: this server becomes the control plane. launchroomd stops
# talking to the old dashboard (its address and the origin it may have
# adopted from there are dropped) and keeps its identity, which is in the
# restored database. A refusal is printed with its reason; the old dashboard
# takes changes again (the hand-over is aborted there) so it can be fixed,
# and `./launchroom move continue` then picks up the next hand-over.
move_take_over() {
	start_stack
	say "taking over as the control plane"
	out="$(relay artisan launchroom:move:takeover --json)" && return 0
	reason="$(printf '%s' "$out" | json_field error)"
	[ -n "$reason" ] || reason="see $DIR/launchroom logs dashboard"
	receive_quiet --abort="$(printf 'the new server refused to take over: %s' "$reason" | cut -c1-480)" || true
	dc stop dashboard horizon reverb scheduler >/dev/null 2>&1 || true
	die "the new server refused to take over: $reason
  The old dashboard takes changes again and shows this. Fix it there (Settings → Move launchroom),
  hand over again, then run: cd $DIR && ./launchroom move continue"
}

# move_finish: the local launchroomd connects to this dashboard, the old one
# hears that the move finished (it stays frozen and points here), and the
# move's state goes. Every step can run again.
move_finish() {
	step "Connecting this server"
	enroll_local_daemon
	i=0
	until receive_quiet --complete="$(dashboard_address)"; do
		i=$((i + 1))
		if [ "$i" -ge 5 ]; then
			warn "could not tell the old dashboard that the move finished. It stays frozen; delete the old server once DNS points here."
			break
		fi
		sleep 3
	done
	dc run --rm --no-deps --user 0 --entrypoint rm dashboard -rf /data/backups/move
	rm -f "$DIR/.move"
	step_done "Connected this server"
}

# move_cleanup: the restored plaintext keys never outlive the installer.
move_cleanup() {
	dc run --rm --no-deps --user 0 --entrypoint rm dashboard -rf /data/backups/move/restore >/dev/null 2>&1 || true
}

# move_control_plane: join → hand-over → takeover → finish. Until this server
# took over, the old dashboard is in charge: the hand-over is fetched again
# (it may be a new one after an aborted takeover) and restored over what is here.
move_control_plane() {
	ui_on_exit move_cleanup
	state="$(move_local_state)"
	if [ "$state" = "done" ]; then
		say "this server already took over; finishing the move"
		start_stack
	else
		# A dashboard restored by an earlier run must not hold the database open.
		[ "$state" != ready ] || dc stop dashboard horizon reverb scheduler >/dev/null 2>&1 || true
		move_join
		move_handover
		move_install
		move_take_over
	fi
	step_done "Moved launchroom here"
	move_finish
	ui_on_exit ""
}
