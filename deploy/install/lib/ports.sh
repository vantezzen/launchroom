# Ports 80 and 443 (docs/11 §2.1d). launchroom's edge Caddy serves every
# app and the dashboard on them, so another web server there stops the
# install (install.sh) or public traffic (server.sh). The check names the
# program that holds the port and the command that frees it, before
# anything is installed. /proc is read under HOST_ROOT (test seam).
# Expects SUDO (lib/host.sh) and HOST_ROOT from the including script.

# port_in_use PORT: a TCP socket is listening on PORT in this network namespace.
port_in_use() {
	hex="$(printf ':%04X' "$1")"
	# cat: a missing tcp6 (IPv6 off) must not hide tcp.
	cat "$HOST_ROOT/proc/net/tcp" "$HOST_ROOT/proc/net/tcp6" 2>/dev/null |
		awk -v p="$hex" '$4 == "0A" && substr($2, length($2) - 4) == p { found = 1 } END { exit !found }'
}

# port_pid PORT: the process that owns the listening socket on PORT: the
# socket's inode from /proc/net/tcp*, then the process with that inode
# among its open files. Needs root to see other users' processes; prints
# nothing when unknown.
port_pid() {
	hex="$(printf ':%04X' "$1")"
	inodes=" $(cat "$HOST_ROOT/proc/net/tcp" "$HOST_ROOT/proc/net/tcp6" 2>/dev/null |
		awk -v p="$hex" '$4 == "0A" && substr($2, length($2) - 4) == p { printf "%s ", $10 }')"
	[ "$inodes" != " " ] || return 0
	for fd in "$HOST_ROOT"/proc/[0-9]*/fd/*; do
		link="$(readlink "$fd" 2>/dev/null)" || continue
		case "$link" in socket:\[*\]) ;; *) continue ;; esac
		inode="${link#socket:[}"
		case "$inodes" in *" ${inode%]} "*) ;; *) continue ;; esac
		pid="${fd#"$HOST_ROOT"/proc/}"
		printf '%s' "${pid%%/*}"
		return 0
	done
}

# port_owner PORT: who holds PORT in PORT_WHO (words), and in PORT_FIX the
# command that frees it ("" when there is no safe one to suggest). A
# Docker container (docker-proxy) is named by its container, a web server
# from the distribution by its systemd unit.
port_owner() {
	PORT_FIX="" PORT_WHO="another program"
	pid="$(port_pid "$1")"
	[ -n "$pid" ] || return 0
	name="$(head -n 1 "$HOST_ROOT/proc/$pid/comm" 2>/dev/null | tr -cd 'A-Za-z0-9._-')"
	[ -n "$name" ] || name=unknown
	case "$name" in
	docker-proxy)
		PORT_WHO="a Docker container"
		container="$(docker ps --filter "publish=$1" --format '{{.Names}}' 2>/dev/null | head -n 1 | tr -cd 'A-Za-z0-9._-')"
		if [ -n "$container" ]; then
			PORT_WHO="the Docker container $container"
			PORT_FIX="docker update --restart=no $container && ${SUDO}docker stop $container"
		fi
		return 0
		;;
	nginx | apache2 | httpd | caddy | lighttpd | traefik | haproxy | varnishd)
		unit="$name"
		[ "$name" != varnishd ] || unit=varnish
		PORT_FIX="systemctl disable --now $unit"
		;;
	esac
	PORT_WHO="$name (process $pid)"
}

# port_report PORTS: for each port of PORTS in use, one line of who holds
# it (PORT_LINES) and the commands that free them (PORT_FIXES, one per
# line). Returns 1 when no port is in use.
port_report() {
	PORT_LINES="" PORT_FIXES="" busy=1
	for port in $1; do
		port_in_use "$port" || continue
		busy=0
		port_owner "$port"
		PORT_LINES="${PORT_LINES:+$PORT_LINES
}    port $port: $PORT_WHO"
		[ -n "$PORT_FIX" ] || continue
		case "
$PORT_FIXES
" in *"
    $SUDO$PORT_FIX
"*) ;; *) PORT_FIXES="${PORT_FIXES:+$PORT_FIXES
}    $SUDO$PORT_FIX" ;; esac
	done
	return "$busy"
}
