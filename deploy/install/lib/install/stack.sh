# install.sh step 4: the control plane's containers (docs/11 §2.1). Every
# docker compose call that prints goes through run (lib/ui.sh): its output
# is in install.log, and the progress view shows its last line.

dc() { (cd "$DIR" && docker compose "$@"); }
artisan() { dc exec -T dashboard php artisan "$@"; }
json_field() { sed -n "s/.*\"$1\":\"\([^\"]*\)\".*/\1/p"; }

start_databases() {
	detail "starting postgres and valkey"
	# The images' own users must be able to enter their bind-mounted dirs
	# (the folder is created with umask 077).
	run dc run --rm --no-deps --quiet-pull --user 0 --entrypoint sh postgres -c \
		"chown postgres:postgres /var/lib/postgresql && chmod 0700 /var/lib/postgresql" ||
		die "could not prepare the database folder (see above). Running the installer again is safe."
	run dc up -d --wait --wait-timeout 300 --quiet-pull postgres valkey ||
		die "the database did not start (see above). $DIR/launchroom logs postgres shows why; running the installer again is safe."
	# data/keys, data/backups and data/transfers (import and download
	# chunks, docs/14 §12.1) belong to the dashboard image's user.
	run dc run --rm --no-deps --quiet-pull --user 0 --entrypoint sh dashboard -c \
		"chown -R $DASHBOARD_UID:$DASHBOARD_UID /data/keys /data/backups /data/transfers && chmod 0700 /data/keys /data/backups /data/transfers &&
		chown $DASHBOARD_UID:$DASHBOARD_UID /data/zot/config.json &&
		chmod 0600 /data/zot/config.json" ||
		die "could not prepare the dashboard's folders (see above). Running the installer again is safe."
}

# Headscale's key files are 0600 root and its folder is created 0700 (umask
# 077); control-plane backups (run as the dashboard user) read the keys and
# the database through a read-only mount (docs/14 §9.6), so the dashboard's
# group may enter the folder and read them. Idempotent.
share_headscale_state() {
	run dc run --rm --no-deps --user 0 -v "$DIR/data/headscale/lib:/headscale" --entrypoint sh dashboard -c \
		"chgrp $DASHBOARD_UID /headscale && chmod 0750 /headscale &&
		for f in /headscale/noise_private.key /headscale/derp_server_private.key /headscale/db.sqlite /headscale/db.sqlite-wal; do
			[ ! -f \"\$f\" ] || { chgrp $DASHBOARD_UID \"\$f\" && chmod g+r,o-rwx \"\$f\"; }
		done" || warn "could not share the mesh state with the dashboard; control-plane backups will fail once the mesh is on"
}

start_stack() {
	detail "creating keys (kept if they exist)"
	run dc run --rm dashboard php artisan launchroom:keys:generate --no-interaction ||
		die "could not create launchroom's keys (see above). Running the installer again is safe."
	detail "starting the control plane (first start runs database migrations)"
	# Compose replaces the queue store before its users; without it the job
	# runner hangs until its stop timeout (60 s) with the dashboard down.
	run dc stop horizon scheduler >/dev/null 2>&1 || true
	run dc up -d --wait --wait-timeout 600 --quiet-pull --remove-orphans dashboard horizon reverb scheduler mcp zot headscale postgres valkey ||
		die "launchroom did not start (see above). $DIR/launchroom logs dashboard shows why; running the installer again is safe."
	apply_domain
	render_registry_config
	share_headscale_state
	bootstrap_mesh_key
}

# --domain wins over Settings → Dashboard domain (docs/05 §4.1): when the
# dashboard was moved to another domain in the UI, an explicit --domain makes
# APP_URL canonical again (the earlier address keeps forwarding).
apply_domain() {
	[ -n "$DOMAIN" ] || return 0
	artisan list --raw 2>/dev/null | grep -q '^launchroom:dashboard-domain:reset ' || return 0
	current="$(artisan launchroom:dashboard-url 2>/dev/null | tail -n 1)"
	[ "$current" != "$(env_get APP_URL)" ] || return 0
	say "making $(env_get APP_URL) the dashboard address again (was $current)"
	run artisan launchroom:dashboard-domain:reset --force || warn "could not reset the dashboard domain; run $DIR/launchroom dashboard-domain-reset"
}

# dashboard_address: the canonical address (Settings → Dashboard domain, else APP_URL).
dashboard_address() {
	url="$(artisan launchroom:dashboard-url 2>/dev/null | tail -n 1)" || url=""
	case "$url" in http://* | https://*) printf '%s' "$url" ;; *) env_get APP_URL ;; esac
}

# Zot's config from the registry settings (docs/14 §9.11): the dashboard
# writes data/zot/config.json (current URL as token realm; S3 storage when
# configured, which also brings a restored control plane's images back);
# zot restarts only when the file changed.
render_registry_config() {
	artisan list --raw 2>/dev/null | grep -q '^launchroom:registry:config ' || return 0
	out="$(artisan launchroom:registry:config --write)" ||
		{ warn "could not write the registry config; run $DIR/launchroom registry apply"; return 0; }
	[ "$(printf '%s\n' "$out" | tail -n 1)" = changed ] || return 0
	detail "restarting the registry with its new config"
	run dc restart zot
}

# The first Headscale API key can only be created inside its container. It
# goes straight to the dashboard over stdin (never argv, never printed),
# which replaces it with its own envelope-encrypted key when the mesh turns
# on (docs/05 §2). Only while the dashboard has none.
bootstrap_mesh_key() {
	artisan launchroom:mesh:bootstrap-key --check >/dev/null 2>&1 || return 0
	detail "handing the dashboard its first mesh key"
	dc exec -T headscale headscale apikeys create --expiration 87600h 2>/dev/null | tail -n 1 |
		artisan launchroom:mesh:bootstrap-key >/dev/null || warn "could not create the first mesh key; the mesh can't be turned on until the installer runs again"
}
