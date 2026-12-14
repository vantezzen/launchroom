# server.sh: what this server already has (docs/11 §3): an install from
# before D27, or a launchroomd connected to this or another launchroom.


# Before D27 the default folder was ./launchroom-agent (compose project
# launchroom-agent). Stop that project and move its folder (keys, enrollment,
# state) to the new default, so the server keeps its identity.
migrate_legacy_dir() {
	legacy="./launchroom-agent"
	if [ "$OS" = Darwin ] || [ -n "${LAUNCHROOM_DAEMON_DIR:-}" ] || [ ! -d "$legacy" ] || [ -e "$DIR" ]; then
		return 0
	fi
	say "moving $legacy to $DIR (launchroomd is the new name of the launchroom agent)"
	(cd "$legacy" && run docker compose down --remove-orphans) || die "could not stop the old compose project in $legacy."
	mv "$legacy" "$DIR"
	if [ -f "$DIR/.env" ]; then
		sed 's/^LR_AGENT_IMAGE=/LR_DAEMON_IMAGE=/' "$DIR/.env" >"$DIR/.env.tmp" && mv "$DIR/.env.tmp" "$DIR/.env"
	fi
}

# check_existing: finds every launchroomd on this Docker by its label
# (launchroom.role=launchroomd), whatever folder it was installed from; the
# control plane's own launchroomd (compose project launchroom) counts too.
# Decides before anything is written: another folder's launchroomd, or one
# connected to another launchroom, stops the install with nothing changed.
# This folder's own install connected to this launchroom sets ENROLLED=1
# (update and restart only).
ENROLLED=0
check_existing() {
	abs="$(cd "$(dirname "$DIR")" 2>/dev/null && pwd)/$(basename "$DIR")"
	found="$(docker ps -a --filter label=launchroom.role=launchroomd \
		--format '{{.Label "com.docker.compose.project"}}|{{.Label "com.docker.compose.project.working_dir"}}' 2>/dev/null | sort -u)" || found=""
	while IFS='|' read -r project wd; do
		[ -n "$project$wd" ] || continue
		[ "$project|$wd" != "launchroomd|$abs" ] || continue
		data="$wd/data"
		pinned="$(env_value "$wd/.env" LR_CP_KEY)"
		if [ "$project" = launchroom ]; then
			data="$wd/data/daemon"
			pinned="$(head -n 1 "$data/cp-key" 2>/dev/null || true)"
		fi
		url="$(enrolled_url "$data/enrollment.json")"
		if [ -z "$pinned" ]; then
			die "launchroomd already runs on this server (installed from ${wd:-another folder}). A server runs one launchroomd; nothing was changed."
		fi
		if [ "$pinned" = "$LR_CP_KEY" ]; then
			die "this server is already connected to this launchroom${url:+ ($url)}, from ${wd:-another folder}. Adding it to another team comes in a later update. Nothing was changed."
		fi
		die "this server is already connected to another launchroom${url:+ at $url}. To connect it here, move its apps away and remove the server in that dashboard, uninstall launchroomd (${wd:-its folder}), then run this command again. Nothing was changed."
	done <<LAUNCHROOM_EXISTING_EOF
$found
LAUNCHROOM_EXISTING_EOF
	[ -e "$DIR/data/enrollment.json" ] || return 0
	current="$(env_value "$DIR/.env" LR_CP_KEY)"
	if [ -n "$current" ] && [ "$current" != "$LR_CP_KEY" ]; then
		url="$(enrolled_url "$DIR/data/enrollment.json")"
		die "this server is already connected to another launchroom${url:+ at $url}. To connect it here, move its apps away and remove the server in that dashboard, uninstall launchroomd ($DIR), then run this command again. Nothing was changed."
	fi
	ENROLLED=1
}

enrolled_url() { sed -n 's/.*"controlPlaneUrl"[[:space:]]*:[[:space:]]*"\([^"]*\)".*/\1/p' "$1" 2>/dev/null | head -n 1; }
