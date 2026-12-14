# server.sh's last steps: launchroomd joins with the one-time token (docs/03
# §3), or, on a server that is already connected, is updated and restarted.

# read_token: LR_JOIN_TOKEN from the environment, else asked on the terminal
# (not echoed). Never an argument, so it does not show up in `ps`.
read_token() {
	if [ -z "${LR_JOIN_TOKEN:-}" ] && has_tty; then
		if ui_live; then
			ui_tty_question "Join token (from Servers > Add server):" "" 1 hidden || :
			LR_JOIN_TOKEN="$UI_REPLY"
		else
			printf 'Join token (from Servers > Add server): ' >>"$TTY"
			stty -echo <"$TTY" 2>/dev/null || true
			IFS= read -r LR_JOIN_TOKEN <"$TTY" || true
			stty echo <"$TTY" 2>/dev/null || true
			printf '\n' >>"$TTY"
		fi
	fi
	[ -n "${LR_JOIN_TOKEN:-}" ] || die "set LR_JOIN_TOKEN (curl … | LR_JOIN_TOKEN=lr_jt_… sh)."
	case "$LR_JOIN_TOKEN" in
	lr_jt_*) ;;
	*) die "LR_JOIN_TOKEN does not look like a launchroom join token (lr_jt_…)." ;;
	esac
}

# connect: the token goes into a 0600 file launchroomd reads once (never
# into argv); launchroomd starts, enrolls, and restarts without it.
connect() {
	read_token
	printf '%s\n' "$LR_JOIN_TOKEN" >"$DIR/data/join-token"
	set_env LR_JOIN_TOKEN_FILE /data/join-token
	detail "starting launchroomd (control plane: $LR_CONTROL_PLANE_URL)"
	run dc up -d --remove-orphans || die "could not start launchroomd (see above)."
	detail "waiting for launchroomd to connect"
	i=0
	until [ -e "$DIR/data/enrollment.json" ]; do
		i=$((i + 1))
		[ "$i" -le 90 ] || die "launchroomd did not enroll within 3 minutes. Check: (cd $DIR && docker compose logs launchroomd)"
		sleep 2
	done
	# Enrolled: the token is used up; remove it and restart without it.
	rm -f "$DIR/data/join-token"
	set_env LR_JOIN_TOKEN_FILE ""
	run dc up -d || die "could not restart launchroomd (see above)."
}

# update_enrolled: this folder's launchroomd is connected to this launchroom
# already: the new compose file and settings, and a restart.
update_enrolled() {
	if [ -n "${LR_JOIN_TOKEN:-}" ] && [ "${LR_BUNDLE_VERIFIED:-}" != 1 ]; then
		say "this server is already connected to this launchroom, so the join token was not used. Adding it to another team comes in a later update."
	fi
	say "this server is already enrolled; updating and restarting launchroomd only."
	run dc up -d --remove-orphans || die "could not restart launchroomd (see above)."
}
