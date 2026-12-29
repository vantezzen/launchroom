# Network settings for serving (docs/11 §2.1h, D190). Linux shrinks a
# connection's sending window again after every pause, so each click on a
# kept connection starts slowly: with 94 ms between visitor and server, a
# 71 KB file took 303 ms, and 102 ms without the shrinking. HTTP/3 wants
# larger UDP buffers than the kernel's default of 208 KB (Caddy logs it).
# A value that is already as good is kept.
# Expects TUNE_NETWORK and HOST_ROOT (test seam) from the including script.
NETWORK_FILE=/etc/sysctl.d/60-launchroom-network.conf
NETWORK_UDP_BUFFER=7500000

# network_untuned: true when a setting can be improved (sets the lines of
# the file, the sysctl -w arguments, the values before and the undo).
network_untuned() {
	net_conf="" net_assign="" net_undo=""
	network_value net/ipv4/tcp_slow_start_after_idle
	[ "$net_now" != 1 ] || network_add net.ipv4.tcp_slow_start_after_idle 0
	for net_key in rmem_max wmem_max; do
		network_value "net/core/$net_key"
		case "$net_now" in "" | *[!0-9]*) continue ;; esac
		[ "$net_now" -ge "$NETWORK_UDP_BUFFER" ] || network_add "net.core.$net_key" "$NETWORK_UDP_BUFFER"
	done
	[ -n "$net_conf" ]
}

network_value() {
	net_now="$(cat "$HOST_ROOT/proc/sys/$1" 2>/dev/null || true)"
}

network_add() {
	net_conf="${net_conf:+$net_conf
}$1 = $2"
	net_assign="${net_assign:+$net_assign }$1=$2"
	net_undo="${net_undo:+$net_undo }$1=$net_now"
}

# check_network: applies the settings after asking (or with --tune-network),
# else prints the commands. Writes NETWORK_FILE outside the install folder.
# Never during an update, like check_inotify.
check_network() {
	[ "${LR_BUNDLE_VERIFIED:-}" != 1 ] || return 0
	network_untuned || return 0
	if [ "$(id -u)" != 0 ]; then
		network_manual "sudo " "Sites load faster with other network settings on this server. Set them as root:"
		return 0
	fi
	if [ "$TUNE_NETWORK" != 1 ]; then
		if ! has_tty; then
			network_manual "" "Sites load faster with other network settings on this server. Set them with these commands, or run this again with --tune-network:"
			return 0
		fi
		if ! ask "Tune this server's network settings, so sites load faster for visitors far away?"; then
			network_manual "" "Kept the network settings. To change them later:"
			return 0
		fi
	fi

	file="$HOST_ROOT$NETWORK_FILE"
	(umask 022 && mkdir -p "${file%/*}" && {
		printf '# Written by the launchroom installer: faster responses on kept connections and HTTP/3.\n'
		printf '# Undo: delete this file, then reboot or run: sysctl -w %s\n' "$net_undo"
		printf '%s\n' "$net_conf"
	} >"$file") || { warn "could not write $NETWORK_FILE"; network_manual "" "Set the network settings by hand:"; return 0; }
	for kv in $net_assign; do
		if command -v sysctl >/dev/null 2>&1; then
			sysctl -w "$kv" >/dev/null || warn "sysctl -w $kv failed; it applies after a reboot"
		else
			net_key="$(printf '%s' "${kv%%=*}" | tr . /)"
			printf '%s\n' "${kv#*=}" >"$HOST_ROOT/proc/sys/$net_key" || warn "could not set ${kv%%=*}; it applies after a reboot"
		fi
	done
	say "tuned the network settings ($NETWORK_FILE)"
}

# network_manual SUDO MESSAGE: the message and the exact commands. A note,
# not a warning: everything works without them.
network_manual() {
	say "$2"
	net_lines="$(printf '%s\n' "$net_conf" | sed "s/.*/'&'/" | tr '\n' ' ')"
	code "$(printf '    printf %s %s| %stee %s' "'%s\n'" "$net_lines" "$1" "$NETWORK_FILE")"
	code "$(printf '    %ssysctl -w %s' "$1" "$net_assign")"
}
