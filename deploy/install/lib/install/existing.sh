# install.sh: a launchroomd that already runs on this server from another
# folder (docs/11 §2.1i). A server runs one launchroomd: two would each
# remove what the other one deployed.

# check_existing_server: finds it by its label, whatever folder it was
# installed from. A move takes the server over (OLD_SERVER, adopt_server);
# everything else stops here, before anything is written. A folder that
# already holds an install is only updated.
OLD_SERVER=""
check_existing_server() {
	[ "$MOVE" = 1 ] || [ ! -f "$DIR/.env" ] || return 0
	abs="$(cd "$(dirname "$DIR")" 2>/dev/null && pwd)/$(basename "$DIR")"
	found="$(docker ps -a --filter label=launchroom.role=launchroomd \
		--format '{{.Label "com.docker.compose.project"}}|{{.Label "com.docker.compose.project.working_dir"}}' 2>/dev/null | sort -u)" || found=""
	while IFS='|' read -r project wd; do
		[ -n "$project$wd" ] || continue
		[ "$project|$wd" != "launchroom|$abs" ] || continue
		if [ "$project" = launchroom ]; then
			die "launchroom already runs on this server, in $wd. To update it, run this command with --dir $wd. Nothing was changed."
		fi
		if [ "$MOVE" = 1 ]; then
			[ ! -f "$wd/compose.rootless.yml" ] || die "this server is connected to launchroom through rootless Docker ($wd). The dashboard needs Docker as root. Nothing was changed."
			OLD_SERVER="$wd"
			continue
		fi
		url="$(sed -n 's/.*"controlPlaneUrl"[[:space:]]*:[[:space:]]*"\([^"]*\)".*/\1/p' "$wd/data/enrollment.json" 2>/dev/null | head -n 1)"
		[ "$RESTORE" = 0 ] || die "this server is already connected to launchroom${url:+ at $url}, from $wd. Restore on a server that isn't connected yet. Nothing was changed."
		die "this server is already connected to launchroom${url:+ at $url}, from $wd. To run that dashboard here, use its Settings → Move launchroom: the move takes this server over with its apps. For a separate launchroom, use another server. Nothing was changed."
	done <<LAUNCHROOM_EXISTING_EOF
$found
LAUNCHROOM_EXISTING_EOF
}

# adopt_server: the server that already runs here (OLD_SERVER, installed by
# server.sh) continues from this folder with its identity, state and local
# settings, so the move finds it connected (D103, D200). Its apps keep
# running. Every step can run again after an interruption.
adopt_server() {
	[ -n "$OLD_SERVER" ] || return 0
	say "this server is already connected to launchroom; continuing it from $DIR (its apps keep running)"
	(cd "$OLD_SERVER" && run docker compose stop) || die "could not stop the server's connection in $OLD_SERVER (see above)."
	if [ -d "$OLD_SERVER/data" ]; then
		[ ! -f "$DIR/data/daemon/enrollment.json" ] || die "both $OLD_SERVER and $DIR hold a connection to launchroom. Remove $DIR/data/daemon if it isn't the one in use, then run the command again."
		# What its administrator set there: local policy never comes from the dashboard.
		while IFS='=' read -r key value; do
			case "$key" in
			LR_DAEMON_IMAGE | LR_JOIN_TOKEN_FILE | LR_CP_KEY | LR_HOST_TIMEZONE | LR_DOCKER_SOCKET) ;;
			LR_[A-Z_]*) [ -z "$value" ] || env_set "$key" "$value" ;;
			esac
		done <"$OLD_SERVER/.env"
		key="$(sed -n 's/^LR_CP_KEY=//p' "$OLD_SERVER/.env" | tail -n 1)"
		rm -rf "$DIR/data/daemon"
		mv "$OLD_SERVER/data" "$DIR/data/daemon"
		printf '%s\n' "$key" >"$DIR/data/daemon/cp-key"
	fi
	# Not `down --volumes`: the edge serves static sites from one of them.
	(cd "$OLD_SERVER" && run docker compose down) || die "could not remove the old containers of $OLD_SERVER (see above)."
	# Its compose file must not start a second launchroomd later.
	mv "$OLD_SERVER" "$OLD_SERVER.moved"
	OLD_SERVER=""
	run dc up -d --wait --wait-timeout 180 launchroomd || die "could not start this server's connection to the dashboard again (see above). To retry, run: cd $DIR && ./launchroom move continue"
}
