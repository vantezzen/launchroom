# install.sh step 5: the control-plane host's own launchroomd joins (docs/03
# §3, docs/11 §2.1) with a token the dashboard issues; the token only ever
# travels through a 0600 file.

enroll_local_daemon() {
	# After a restore the old control-plane server is dead: enroll this one and
	# open the dashboard in recovery mode, which replaces it (docs/14 §5.2).
	if [ "$RESTORE" = 1 ]; then
		out="$(artisan launchroom:servers:bootstrap-local --force --recovery)" || die "could not create the local launchroomd's enrollment: $out"
		# Databases were backed up after launchroom's own last backup (D194).
		run artisan launchroom:backups:adopt ||
			warn "could not look for backups newer than launchroom's own. Before you replace the old server in the recovery checklist, run in $DIR: docker compose exec dashboard php artisan launchroom:backups:adopt"
	elif [ "$SIDE_BY_SIDE" = 1 ]; then
		# The edge waits on loopback until the switch (D141).
		out="$(artisan launchroom:servers:bootstrap-local --ingress=standby "--platform=$PLATFORM")" || die "could not create the local launchroomd's enrollment: $out"
	else
		out="$(artisan launchroom:servers:bootstrap-local)" || die "could not create the local launchroomd's enrollment: $out"
	fi
	server="$(printf '%s' "$out" | json_field serverId)"
	if [ -n "$server" ] && [ ! -f "$DIR/data/daemon/enrollment.json" ]; then
		# The DB knows an enrolled daemon but its identity on disk is gone.
		say "this server lost its connection to the dashboard; connecting it again"
		out="$(artisan launchroom:servers:bootstrap-local --force)" || die "could not re-enroll the local launchroomd: $out"
	fi
	key="$(printf '%s' "$out" | json_field cpKey)"
	token="$(printf '%s' "$out" | json_field token)"
	[ -n "$key" ] || die "the dashboard did not return its signing key"
	printf '%s\n' "$key" >"$DIR/data/daemon/cp-key"

	if [ -z "$token" ]; then
		run dc up -d launchroomd || die "could not start this server's connection to the dashboard (see above). Running the installer again is safe."
		return
	fi
	printf '%s\n' "$token" >"$DIR/data/daemon/join-token"
	env_set LR_JOIN_TOKEN_FILE /data/join-token
	detail "starting the local launchroomd"
	run dc up -d launchroomd || die "could not start this server's connection to the dashboard (see above). Running the installer again is safe."
	detail "waiting for launchroomd to connect"
	i=0
	until [ -f "$DIR/data/daemon/enrollment.json" ]; do
		i=$((i + 1))
		[ "$i" -le 90 ] || die "the local launchroomd did not enroll within 3 minutes. Check ./launchroom logs launchroomd"
		sleep 2
	done
	# Used up: remove the token and restart launchroomd without it.
	rm -f "$DIR/data/daemon/join-token"
	env_set LR_JOIN_TOKEN_FILE ""
	run dc up -d launchroomd || die "could not restart this server's connection to the dashboard (see above). Running the installer again is safe."
}
