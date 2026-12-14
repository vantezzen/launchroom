# install.sh --restore: disaster recovery from a control-plane backup
# (docs/14 §5.2, docs/11 §2.2). install_restored_files and
# restored_app_url serve a move too (lib/install/move.sh).

# cleanup_restore: the restore's plaintext material (the recovery kit with
# the S3 keys and repository password, the restored KEK, signing keys and
# APP_KEY) never outlives the installer, also when it fails (2026-10 review
# L6). Runs on every exit while a restore is in progress (ui_on_exit).
cleanup_restore() {
	rm -f "$DIR/.restored.env"
	rm -rf "$DIR/data/backups/restore" "$DIR/data/backups/recovery-kit" 2>/dev/null ||
		dc run --rm --no-deps --user 0 --entrypoint rm dashboard -rf /data/backups/restore /data/backups/recovery-kit >/dev/null 2>&1 ||
		warn "could not remove $DIR/data/backups/restore and $DIR/data/backups/recovery-kit; delete them by hand (they hold plaintext keys)"
}

# docs/14 §5.2: restore the database, the key files and the .env secrets
# from a control-plane backup with the dashboard's `launchroom:restore`. It
# reads the destination and secrets from the recovery kit (--recovery-kit),
# LR_RESTORE_* / LR_RECOVERY_PASSPHRASE in the environment, or asks on the
# terminal (it gets the terminal then: passthrough); restores the database
# into the new Postgres; and writes keys/<files> plus restored.env to
# --keys-out.
restore_control_plane() {
	ui_on_exit cleanup_restore
	dc run --rm --no-deps dashboard php artisan list --raw 2>/dev/null | grep -q '^launchroom:restore ' ||
		die "this release cannot restore yet (no launchroom:restore command in the dashboard image)."
	say "restoring the control plane from a backup"
	set -- dashboard php artisan launchroom:restore --keys-out=/data/backups/restore
	[ -z "$KIT" ] || set -- "$@" --kit=/data/backups/recovery-kit
	[ "$RESTORE_HTTP" = 0 ] || set -- "$@" --allow-http
	# Secrets travel as environment variables (only their names in argv).
	for var in LR_RESTORE_ENDPOINT LR_RESTORE_BUCKET LR_RESTORE_PREFIX LR_RESTORE_REGION LR_RESTORE_ACCESS_KEY_ID \
		LR_RESTORE_SECRET_ACCESS_KEY LR_RESTORE_REPOSITORY_PASSWORD LR_RECOVERY_PASSPHRASE; do
		eval "given=\${$var:-}"
		[ -z "$given" ] || set -- -e "$var" "$@"
	done
	if has_tty; then
		passthrough dc run --rm "$@"
	else
		run dc run --rm -T "$@" --no-interaction
	fi || die "the restore failed; nothing else was started. Fix the problem and run the installer with --restore again."

	install_restored_files /data/backups/restore
	dc run --rm --no-deps --user 0 --entrypoint rm dashboard -rf /data/backups/restore /data/backups/recovery-kit
	ui_on_exit ""
}

# install_restored_files DIR: puts what `launchroom:restore` or
# `launchroom:move:receive` wrote to DIR (inside the dashboard container) in
# place: key files into data/keys, the restored secrets into .env (except
# the connection passwords of this new stack), APP_URL (restored_app_url)
# and Headscale's state.
install_restored_files() {
	from="$1"
	# Key files into data/keys (owned by the dashboard user).
	dc run --rm --no-deps --user 0 --entrypoint sh dashboard -c \
		"cp -a $from/keys/. /data/keys/ && chown -R $DASHBOARD_UID:$DASHBOARD_UID /data/keys"
	dc run --rm --no-deps --user 0 --entrypoint cat dashboard "$from/restored.env" >"$DIR/.restored.env"
	while IFS= read -r line; do
		key="${line%%=*}" value="${line#*=}"
		case "$key" in
		APP_KEY | APP_PREVIOUS_KEYS | REVERB_APP_ID | REVERB_APP_KEY | REVERB_APP_SECRET) env_set "$key" "$value" ;;
		APP_URL) [ -n "$DOMAIN" ] || apply_url "$(restored_app_url "$value")" ;;
		esac
	done <"$DIR/.restored.env"
	rm -f "$DIR/.restored.env"
	# Headscale's state (docs/14 §9.6), when there is one: the mesh keeps its
	# identity and nodes, so every server's mesh client reconnects. It goes
	# into data/headscale/lib before Headscale starts (stale database files
	# of an earlier attempt are replaced, never mixed).
	dc stop headscale >/dev/null 2>&1 || true
	dc run --rm --no-deps --user 0 -v "$DIR/data/headscale/lib:/headscale" --entrypoint sh dashboard -c \
		"[ -f $from/headscale/noise_private.key ] || exit 0
		rm -f /headscale/db.sqlite /headscale/db.sqlite-wal /headscale/db.sqlite-shm
		cp $from/headscale/* /headscale/ && chown 0:$DASHBOARD_UID /headscale/* && chmod 0640 /headscale/*" ||
		die "could not put the restored mesh state in place"
}

# restored_app_url URL: the dashboard address after a restore or a move. A
# restore keeps the old address (the server it belonged to is gone). A move
# keeps it when it is a domain of your own (you point it here); an address
# tied to the old server's IP (an IP, or <ip>.sslip.io) becomes this
# server's (docs/14 §13.4).
restored_app_url() {
	host="$(printf '%s' "$1" | sed -e 's#^[a-z]*://##' -e 's#^\[##' -e 's#\].*##' -e 's#[:/].*##')"
	if [ "$MOVE" = 1 ]; then
		case "$host" in
		*.sslip.io) dashboard_url; return ;;
		esac
		if printf '%s' "$host" | grep -Eq '^([0-9]{1,3}\.){3}[0-9]{1,3}$|^[0-9a-fA-F:]+:[0-9a-fA-F:]*$'; then
			dashboard_url
			return
		fi
	fi
	printf '%s' "$1"
}
