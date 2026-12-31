# server.sh: the install folder's .env and compose project.

set_env() {
	tmp="$DIR/.env.tmp"
	{ grep -v "^$1=" "$DIR/.env" 2>/dev/null || true; printf '%s=%s\n' "$1" "$2"; } >"$tmp"
	mv "$tmp" "$DIR/.env"
}

unset_env() {
	tmp="$DIR/.env.tmp"
	{ grep -v "^$1=" "$DIR/.env" 2>/dev/null || true; } >"$tmp"
	mv "$tmp" "$DIR/.env"
}

dc() { (cd "$DIR" && docker compose "$@"); }

# record_public_ip_settings: LR_PUBLIC_IP_DETECT and LR_PUBLIC_IPS from the
# environment go into .env (grammar-checked), so restarts and self-updates
# keep them. Unset: .env is left as it is.
record_public_ip_settings() {
	if [ -n "${LR_PUBLIC_IP_DETECT:-}" ]; then
		case "$LR_PUBLIC_IP_DETECT" in
		on | off) set_env LR_PUBLIC_IP_DETECT "$LR_PUBLIC_IP_DETECT" ;;
		*) die "LR_PUBLIC_IP_DETECT must be on or off." ;;
		esac
	fi
	if [ -n "${LR_PUBLIC_IPS:-}" ]; then
		printf '%s' "$LR_PUBLIC_IPS" | grep -Eq '^[0-9A-Fa-f.:]+(,[0-9A-Fa-f.:]+)*$' ||
			die "LR_PUBLIC_IPS must be IP addresses separated by commas (203.0.113.7,2001:db8::7)."
		set_env LR_PUBLIC_IPS "$LR_PUBLIC_IPS"
	fi
	if [ -n "${LR_HIBERNATION:-}" ]; then
		case "$LR_HIBERNATION" in
		on | off) set_env LR_HIBERNATION "$LR_HIBERNATION" ;;
		*) die "LR_HIBERNATION must be on or off." ;;
		esac
	fi
	record_host_inspection
}

# record_host_inspection: LR_HOST_INSPECTION=on|on,volumes|off from the
# environment becomes the guard's switch in .env, with an expiry
# LR_HOST_INSPECTION_DAYS (1 to 30, default 7) days from now (D143).
record_host_inspection() {
	[ -n "${LR_HOST_INSPECTION:-}" ] || return 0
	case "$LR_HOST_INSPECTION" in
	off)
		set_env LR_HOST_INSPECTION off
		set_env LR_HOST_INSPECTION_UNTIL ""
		unset LR_HOST_INSPECTION
		return 0
		;;
	on) mode="read" ;;
	on,volumes) mode="read,volumes" ;;
	*) die "LR_HOST_INSPECTION must be on, on,volumes or off." ;;
	esac
	days="${LR_HOST_INSPECTION_DAYS:-7}"
	case "$days" in '' | *[!0-9]*) die "LR_HOST_INSPECTION_DAYS must be a number from 1 to 30." ;; esac
	[ "$days" -ge 1 ] && [ "$days" -le 30 ] || die "LR_HOST_INSPECTION_DAYS must be a number from 1 to 30."
	t=$(($(date +%s) + days * 86400))
	until="$(date -u -d "@$t" +%Y-%m-%dT%H:%M:%SZ 2>/dev/null || date -u -r "$t" +%Y-%m-%dT%H:%M:%SZ)"
	set_env LR_HOST_INSPECTION "$mode"
	set_env LR_HOST_INSPECTION_UNTIL "$until"
	# Compose prefers the environment to .env, and the guard doesn't know "on".
	unset LR_HOST_INSPECTION
	say "imports may read the other containers on this server until $until (LR_HOST_INSPECTION)."
}


env_value() { sed -n "s/^$2=//p" "$1" 2>/dev/null | tail -n 1; }
