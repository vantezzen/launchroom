# install.sh step 3: the install folder (docs/11 §2.1): compose files, the
# helper, .env with generated secrets (kept on a re-run), the dashboard
# address, image pins and the release pin for self-updates.

env_get() { sed -n "s/^$1=//p" "$DIR/.env" 2>/dev/null | tail -n 1; }

# env_set KEY VALUE: replace or append KEY=VALUE in .env (stays 0600: umask).
env_set() {
	{ grep -v "^$1=" "$DIR/.env" 2>/dev/null || true; printf '%s=%s\n' "$1" "$2"; } >"$DIR/.env.tmp"
	mv "$DIR/.env.tmp" "$DIR/.env"
}

# Reads a fixed amount: an endless tr would complain about the closed pipe
# where SIGPIPE is ignored (systemd, cloud-init).
rand_alnum() { head -c 2048 /dev/urandom | LC_ALL=C tr -dc 'A-Za-z0-9' | head -c "$1"; }

detect_public_ip() {
	for url in https://api.ipify.org https://ipv4.icanhazip.com https://ifconfig.me/ip; do
		ip="$(download "$url" - 2>/dev/null | tr -d ' \r\n' || true)"
		if printf '%s' "$ip" | grep -Eq '^([0-9]{1,3}\.){3}[0-9]{1,3}$'; then printf '%s' "$ip"; return; fi
	done
	for url in https://api6.ipify.org https://ipv6.icanhazip.com; do
		ip="$(download "$url" - 2>/dev/null | tr -d ' \r\n' || true)"
		if printf '%s' "$ip" | grep -Eq '^[0-9a-fA-F:]+:[0-9a-fA-F:]+$'; then printf '%s' "$ip"; return; fi
	done
}

dashboard_url() {
	if [ -n "$DOMAIN" ]; then
		printf '%s' "$DOMAIN" | grep -Eq '^[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)+$' ||
			die "--domain must be a lowercase host name like dash.example.com"
		printf 'https://%s' "$DOMAIN"
		return
	fi
	existing="$(env_get APP_URL)"
	if [ -n "$existing" ]; then printf '%s' "$existing"; return; fi
	[ "$DETECT_IP" = 1 ] || die "pass --domain HOST (public IP detection is off)"
	ip="$(detect_public_ip)"
	[ -n "$ip" ] || die "could not detect this server's public IP. Pass --domain HOST."
	# sslip.io resolves 1-2-3-4.sslip.io to 1.2.3.4 (and dashed IPv6 likewise).
	printf 'https://%s.sslip.io' "$(printf '%s' "$ip" | tr ':.' '--')"
}

# Before D27 launchroomd was "the agent": its data lived in data/agent and its
# compose service was called agent. Stop that container and move the data
# (keys, enrollment, state), so the server keeps its identity.
migrate_legacy_daemon_dir() {
	if [ ! -d "$DIR/data/agent" ] || [ -e "$DIR/data/daemon" ]; then
		return 0
	fi
	say "moving data/agent to data/daemon (launchroomd is the new name of the launchroom agent)"
	if [ -f "$DIR/compose.yml" ]; then
		run dc rm --stop --force agent || true
	fi
	mv "$DIR/data/agent" "$DIR/data/daemon"
	if [ -f "$DIR/.env" ]; then
		{ grep -v '^LR_AGENT_IMAGE=' "$DIR/.env" || true; } >"$DIR/.env.tmp"
		mv "$DIR/.env.tmp" "$DIR/.env"
	fi
}

prepare_folder() {
	migrate_legacy_daemon_dir
	mkdir -p "$DIR/data/keys" "$DIR/data/postgres" "$DIR/data/valkey" "$DIR/data/zot/storage" \
		"$DIR/data/daemon" "$DIR/data/backups" "$DIR/data/transfers" "$DIR/data/headscale/lib"
	# compose.yml extends launchroomd's services from daemon-compose.yml.
	cp "$BUNDLE/daemon/compose.yml" "$DIR/daemon-compose.yml"
	cp "$BUNDLE/control-plane/compose.yml" "$DIR/compose.yml"
	cp "$BUNDLE/control-plane/launchroom" "$DIR/launchroom"
	chmod 0700 "$DIR/launchroom"

	if [ ! -f "$DIR/.env" ]; then
		detail "generating secrets into $DIR/.env"
		cp "$BUNDLE/control-plane/.env.example" "$DIR/.env"
		env_set APP_KEY "base64:$(head -c 32 /dev/urandom | base64 | tr -d '\n')"
		env_set DB_PASSWORD "$(rand_alnum 40)"
		env_set VALKEY_PASSWORD "$(rand_alnum 40)"
		env_set REVERB_APP_ID "$(rand_alnum 12)"
		env_set REVERB_APP_KEY "$(rand_alnum 32)"
		env_set REVERB_APP_SECRET "$(rand_alnum 48)"
	fi

	detail "setting the dashboard address"
	apply_url "$(dashboard_url)"
	env_set LR_HOST_TIMEZONE "$(host_timezone)"
	# --unstable also offers pre-releases as updates (Settings → Updates can change it).
	[ "$UNSTABLE" = 0 ] || env_set LR_UPDATES_CHANNEL beta
	# --no-public-ip-detect also stops launchroomd's own detection (echo
	# services); LR_PUBLIC_IPS in .env then names the addresses. Kept on a
	# re-run without the flag. Updates pass the flag for the installer only
	# (LR_BUNDLE_VERIFIED=1) and change nothing here.
	if [ "$DETECT_IP" = 0 ] && { [ "${LR_BUNDLE_VERIFIED:-}" != 1 ] || [ "${LR_INSTALL_SUPERVISED:-}" = 1 ]; }; then
		env_set LR_PUBLIC_IP_DETECT off
	fi

	# --no-hibernation: launchroomd's operator kill switch (docs/24 §9).
	[ "$NO_HIBERNATION" = 0 ] || env_set LR_HIBERNATION off

	# Image pins of this bundle, overridable from the environment.
	grep -E '^LR_[A-Z_]+_IMAGE=' "$BUNDLE/control-plane/images.env" | while IFS= read -r line; do
		key="${line%%=*}" value="${line#*=}"
		eval "override=\${$key:-}"
		[ -z "$override" ] || value="$override"
		case "$value" in *@sha256:*) ;; *) warn "$key=$value is not pinned by digest" ;; esac
		env_set "$key" "$value"
	done

	write_trust "$DIR/data/daemon/trust.json"
	write_guard_trust

	if [ -n "$KIT" ]; then
		[ -r "$KIT" ] || die "cannot read the recovery kit $KIT"
		ui_on_exit cleanup_restore
		cp "$KIT" "$DIR/data/backups/recovery-kit"
	fi
}

# apply_url URL: APP_URL, the session cookie flag and the registry's token
# realm (docs/05 §6), which is the dashboard.
apply_url() {
	printf '%s' "$1" | grep -Eq '^https?://[][A-Za-z0-9.:-]+$' || die "invalid dashboard URL: $1"
	env_set APP_URL "$1"
	case "$1" in http://*) env_set SESSION_SECURE_COOKIE false ;; *) env_set SESSION_SECURE_COOKIE true ;; esac
	# Zot's config: the template only for a new install; afterwards the
	# dashboard renders it (registry settings: local disk or S3, docs/14
	# §9.11), see render_registry_config.
	if [ ! -s "$DIR/data/zot/config.json" ]; then
		sed "s#__LAUNCHROOM_URL__#$1#g" "$BUNDLE/images/zot/config.json" >"$DIR/data/zot/config.json"
		chmod 0600 "$DIR/data/zot/config.json"
	fi
	# The mesh's coordination server is the dashboard's origin (docs/05 §2).
	sed "s#__LAUNCHROOM_URL__#$1#g" "$BUNDLE/images/headscale/config.yaml" >"$DIR/data/headscale/config.yaml"
	chmod 0644 "$DIR/data/headscale/config.yaml"
}
