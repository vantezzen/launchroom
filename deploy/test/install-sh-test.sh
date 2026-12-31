#!/bin/sh
# Unit tests for install/install.sh's host preparation (docs/11 §2): the
# Docker prompt (get.docker.com), the inotify prompt, the update channel
# kept across re-runs and --no-public-ip-detect in .env. Runs in a throwaway busybox container (make
# test-install-sh): docker, curl, sysctl and id are stubs on PATH, the
# terminal is a file (LR_TEST_TTY) and /proc/sys and /etc/sysctl.d live under
# a fake root (LR_TEST_ROOT). Nothing is installed anywhere but the
# container's /tmp.
set -eu

SCRIPT="${1:-/mnt/install/install.sh}"
BUNDLE_DIR="${2:-/mnt}"
WORK="$(mktemp -d)"
STUBS="$WORK/bin"
mkdir -p "$STUBS" "$WORK/nodocker"
FAILED=0

fail() {
	printf 'FAIL: %s\n' "$*" >&2
	FAILED=1
}

cat >"$STUBS/docker" <<'EOF'
#!/bin/sh
printf 'docker %s\n' "$*" >>"$STUB_LOG"
case "$*" in
"version --format {{.Server.Version}}") printf '28.5.1\n' ;;
"compose version") printf 'Docker Compose version v2.40.0\n' ;;
"ps -q"*) ;;
"ps -a --filter label=launchroom.role=launchroomd"*) [ -z "${STUB_EXISTING:-}" ] || printf '%s\n' "$STUB_EXISTING" ;;
"ps --filter publish="*) printf '%s\n' "${STUB_PUBLISHER:-}" ;;
*"bootstrap-key --check"*) exit 1 ;;
info) [ "${STUB_INFO_FAIL:-}" != 1 ] ;;
"info --format {{.Swarm.LocalNodeState}}") printf '%s\n' "${STUB_SWARM:-inactive}" ;;
"info --format {{range .Swarm.Cluster.DefaultAddrPool}}"*) printf '%s\n' "${STUB_POOLS:-}" ;;
"image inspect "*) [ "${STUB_IMAGE:-}" = 1 ] ;;
"run --rm --network none "*"update-local --probe") [ "${STUB_PROBE:-}" = 1 ] || exit 2 ;;
"run --rm -i"*" update-local --dir "*)
	# The supervisor's own lines, then the inner installer's.
	printf 'update-local: backing up\nlaunchroom: helper output (install)\n    launchroom: [3/5] Preparing the install folder\n    launchroom: making https://x the dashboard address again\n'
	exit "${STUB_UPDATE_EXIT:-0}" ;;
"run --rm -i"*" doctor --dir "*) ;;
"compose exec -T postgres psql"*) [ "${STUB_PSQL_FAIL:-}" != 1 ] || exit 1; printf 'srv_01 online\n' ;;
# A move (install.sh --move): the receiver's answers come from STUB_MOVE_*.
*"launchroom:move:receive --join"*) printf '%s\n' "${STUB_MOVE_JOIN:-}" ;;
*"launchroom:move:receive --handover"*) [ "${STUB_MOVE_HANDOVER:-}" = ok ] || exit 1 ;;
# Where the move stands in this server's database, and the takeover's answer.
*"launchroom:move:takeover --status --json"*) printf '[launchroom] warming caches\n{"state":"%s"}\n' "${STUB_MOVE_STATE:-none}" ;;
*"launchroom:move:takeover --json"*)
	[ -z "${STUB_TAKEOVER_ERROR:-}" ] || { printf '{"error":"%s"}\n' "$STUB_TAKEOVER_ERROR"; exit 1; }
	printf '{"move":"cpm_1"}\n' ;;
*"launchroom:servers:bootstrap-local"*) printf '%s\n' "${STUB_BOOTSTRAP:-}" ;;
*"cat /data/backups/move/cp-key") printf 'ed25519:c3R1Yg==\n' ;;
*"cat /data/backups/move/join-token") printf '%s' "${STUB_MOVE_JOIN_TOKEN:-}" ;;
"compose up -d --wait --wait-timeout 300"*)
	printf ' Container launchroom-postgres-1 Started\n'
	[ "${STUB_DB_FAIL:-}" != 1 ] || { printf 'Error response from daemon: pull access denied for postgres\n' >&2; exit 1; } ;;
*"launchroom:setup-token --plain") [ "${STUB_SETUP_DONE:-}" != 1 ] || exit 1; printf 'lr_setup_STUB\n' ;;
"compose"*) ;;
*) printf 'unexpected: docker %s\n' "$*" >&2; exit 1 ;;
esac
EOF
# curl: only get.docker.com, whose "script" puts the docker stub on PATH.
cat >"$STUBS/curl" <<'EOF'
#!/bin/sh
for last; do :; done
case "$last" in
https://get.docker.com)
	while [ "$1" != -o ]; do shift; done
	printf '#!/bin/sh\nprintf "get.docker.com ran\\n" >>"$STUB_LOG"\ncp "$STUB_DOCKER" "$STUB_LATE/docker"\n' >"$2" ;;
*) printf 'unexpected: curl %s\n' "$*" >&2; exit 1 ;;
esac
EOF
cat >"$STUBS/sysctl" <<'EOF'
#!/bin/sh
printf 'sysctl %s\n' "$*" >>"$STUB_LOG"
[ "$1" = -w ] || exit 1
key="${2%%=*}"
mkdir -p "$LR_TEST_ROOT/proc/sys/$(dirname "$(printf %s "$key" | tr . /)")"
printf '%s\n' "${2#*=}" >"$LR_TEST_ROOT/proc/sys/$(printf %s "$key" | tr . /)"
EOF
cat >"$STUBS/id" <<'EOF'
#!/bin/sh
case "$1" in
-u) printf '%s\n' "${STUB_UID:-0}" ;;
*) printf 'me\n' ;;
esac
EOF
# apparmor_parser: records the call; STUB_AA_FAIL=1 makes the load fail.
cat >"$STUBS/apparmor_parser" <<'EOF'
#!/bin/sh
printf 'apparmor_parser %s\n' "$*" >>"$STUB_LOG"
[ "${STUB_AA_FAIL:-}" != 1 ] || { printf 'apparmor_parser: syntax error\n' >&2; exit 1; }
EOF
# Swap stubs: record the call; fallocate/dd create the file (STUB_FALLOCATE_FAIL=1
# makes fallocate fail), df reports STUB_DF_KB free (default 50 GB).
for tool in mkswap swapon; do
	# shellcheck disable=SC2016 # the stub expands $* and $STUB_LOG itself
	printf '#!/bin/sh\nprintf "%s %%s\\n" "$*" >>"$STUB_LOG"\n' "$tool" >"$STUBS/$tool"
done
# shellcheck disable=SC2016 # expanded by the stub
printf '[ "${STUB_SWAPON_FAIL:-}" != 1 ]\n' >>"$STUBS/swapon"
cat >"$STUBS/fallocate" <<'EOF'
#!/bin/sh
printf 'fallocate %s\n' "$*" >>"$STUB_LOG"
[ "${STUB_FALLOCATE_FAIL:-}" != 1 ] || exit 1
printf 'swap\n' >"$3"
EOF
cat >"$STUBS/dd" <<'EOF'
#!/bin/sh
printf 'dd %s\n' "$*" >>"$STUB_LOG"
for a; do case "$a" in of=*) printf 'swap\n' >"${a#of=}" ;; esac; done
EOF
cat >"$STUBS/df" <<'EOF'
#!/bin/sh
printf 'Filesystem 1024-blocks Used Available Capacity Mounted on\n/dev/vda1 60000000 1000 %s 1%% /\n' "${STUB_DF_KB:-50000000}"
EOF
# Basic hardening stubs (D164): apt-get "installs" unattended-upgrades (its
# binary under the fake root) and fail2ban (a marker); STUB_APT_FAIL=1 makes
# installs fail. apt-config reports apt's daily run on when launchroom's file
# exists or STUB_UU=1; fail2ban-client's SSH jail runs once systemctl started
# it, or with STUB_F2B=1 (STUB_F2B_FAIL=1: it never starts).
cat >"$STUBS/apt-get" <<'EOF'
#!/bin/sh
printf 'apt-get %s\n' "$*" >>"$STUB_LOG"
[ "$1" = update ] && exit 0
[ "${STUB_APT_FAIL:-}" != 1 ] || { printf 'E: Unable to locate package\n' >&2; exit 100; }
for a; do
	case "$a" in
	unattended-upgrades) mkdir -p "$LR_TEST_ROOT/usr/bin" && printf '#!/bin/sh\n' >"$LR_TEST_ROOT/usr/bin/unattended-upgrade" && chmod +x "$LR_TEST_ROOT/usr/bin/unattended-upgrade" ;;
	fail2ban) : >"$LR_TEST_ROOT/fail2ban-installed" ;;
	esac
done
EOF
cat >"$STUBS/apt-config" <<'EOF'
#!/bin/sh
on=0
{ [ "${STUB_UU:-}" = 1 ] || [ -f "$LR_TEST_ROOT/etc/apt/apt.conf.d/52launchroom-security-updates" ]; } && on=1
printf 'APT::Periodic::Update-Package-Lists "1";\nAPT::Periodic::Unattended-Upgrade "%s";\n' "$on"
EOF
cat >"$STUBS/fail2ban-client" <<'EOF'
#!/bin/sh
[ "$*" = "status sshd" ] || exit 1
[ "${STUB_F2B:-}" = 1 ] || [ -f "$LR_TEST_ROOT/fail2ban-running" ]
EOF
cat >"$STUBS/systemctl" <<'EOF'
#!/bin/sh
printf 'systemctl %s\n' "$*" >>"$STUB_LOG"
# STUB_APT_BUSY=1: apt's daily job still runs at the first look.
if [ "$1" = is-active ] && [ "${STUB_APT_BUSY:-}" = 1 ] && [ ! -e "$LR_TEST_ROOT/apt-looked" ]; then
	: >"$LR_TEST_ROOT/apt-looked"
	printf 'activating\ninactive\n'
	exit 3
fi
[ "$*" = "restart fail2ban" ] && [ -f "$LR_TEST_ROOT/fail2ban-installed" ] && [ "${STUB_F2B_FAIL:-}" != 1 ] && : >"$LR_TEST_ROOT/fail2ban-running"
exit 0
EOF
chmod +x "$STUBS"/*
# sudo exists only where a test says so (STUB_SUDO=1); it is never run.
mkdir -p "$WORK/sudo-bin"
# shellcheck disable=SC2016 # expanded by the stub
printf '#!/bin/sh\nprintf "sudo %%s\\n" "$*" >>"$STUB_LOG"\nexit 1\n' >"$WORK/sudo-bin/sudo"
chmod +x "$WORK/sudo-bin/sudo"
for tool in curl sysctl id apparmor_parser mkswap swapon fallocate dd df; do cp "$STUBS/$tool" "$WORK/nodocker/"; done

# harden_root ROOT: /etc/os-release and /run/systemd for the hardening step.
harden_root() {
	[ -n "${STUB_OS:-}" ] || return 0
	case "$STUB_OS" in
	debian) pretty='Debian GNU/Linux 12 (bookworm)' ;;
	ubuntu) pretty='Ubuntu 24.04.1 LTS' ;;
	*) pretty='Alpine Linux v3.21' ;;
	esac
	mkdir -p "$1/etc"
	printf 'PRETTY_NAME="%s"
NAME="x"
ID=%s
' "$pretty" "$STUB_OS" >"$1/etc/os-release"
	[ "${STUB_SYSTEMD:-1}" = 0 ] || mkdir -p "$1/run/systemd/system"
	if [ "${STUB_UU:-}" = 1 ]; then
		mkdir -p "$1/usr/bin" && printf '#!/bin/sh\n' >"$1/usr/bin/unattended-upgrade" && chmod +x "$1/usr/bin/unattended-upgrade"
	fi
}

# run NAME [args…]: runs install.sh in $WORK/NAME. Output in $WORK/NAME.out,
# docker/sysctl calls in $WORK/NAME/log, exit status in $STATUS.
#   STUB_TTY       set: the terminal answers this line (empty = Enter); unset: no terminal
#   STUB_WATCHES   fs.inotify.max_user_watches (default 524288)
#   STUB_INSTANCES fs.inotify.max_user_instances (default 512)
#   STUB_SLOWSTART net.ipv4.tcp_slow_start_after_idle (unset: no network settings)
#   STUB_RMEM      net.core.rmem_max (default 212992)
#   STUB_NO_DOCKER 1 = docker is missing until get.docker.com "installs" it
#   STUB_USERNS    kernel.apparmor_restrict_unprivileged_userns (unset: no such file)
#   STUB_APPARMOR  /sys/module/apparmor/parameters/enabled (default Y)
#   STUB_MEM_KB    MemTotal in /proc/meminfo (unset: no meminfo, the swap step skips)
#   STUB_SWAP_KB   SwapTotal (default 0)
#   STUB_SWAPS     a line for /proc/swaps after its header (default none)
#   STUB_UID       the user id (default 0, root)
#   STUB_OWNED     1 = the install folder exists with a .env this user can
#                  write (a re-run of an install made from the docker group)
#   STUB_SUDO      1 = sudo is installed
#   STUB_DOMAIN    the --domain value (default test.example.com; empty: no --domain)
#   STUB_OS        /etc/os-release's ID (debian, ubuntu, alpine; unset: no file)
#   STUB_SYSTEMD   0 = no /run/systemd/system (default: there when STUB_OS is set)
#   STUB_UU, STUB_F2B  1 = unattended-upgrades / fail2ban are already on
#   STUB_APT_FAIL, STUB_F2B_FAIL  1 = apt-get install fails / fail2ban never starts
#   STUB_CLOUD_INIT  1 = the installer runs in cloud-init's last stage
#   STUB_SETUP_DONE  1 = the dashboard has its owner (no setup link)
#   STUB_PORTS     "PORT:NAME:PID …": programs listening on ports, in a fake
#                  /proc/net/tcp with their /proc/PID/comm and socket fd; set,
#                  the port check runs (else --skip-port-check is passed)
# Without --bundle in the args, a missing bundle stops the run right after
# the host checks.
run() {
	name="$1"
	shift
	case="$WORK/$name"
	mkdir -p "$case/root/proc/sys/fs/inotify" "$case/late" "$case/root/etc"
	mkdir -p "$case/root/proc/sys/kernel" "$case/root/sys/module/apparmor/parameters"
	[ -z "${STUB_USERNS:-}" ] || printf '%s\n' "$STUB_USERNS" >"$case/root/proc/sys/kernel/apparmor_restrict_unprivileged_userns"
	printf '%s\n' "${STUB_APPARMOR:-Y}" >"$case/root/sys/module/apparmor/parameters/enabled"
	printf '%s\n' "${STUB_WATCHES:-524288}" >"$case/root/proc/sys/fs/inotify/max_user_watches"
	printf '%s\n' "${STUB_INSTANCES:-512}" >"$case/root/proc/sys/fs/inotify/max_user_instances"
	if [ -n "${STUB_SLOWSTART:-}" ]; then
		mkdir -p "$case/root/proc/sys/net/ipv4" "$case/root/proc/sys/net/core"
		printf '%s\n' "$STUB_SLOWSTART" >"$case/root/proc/sys/net/ipv4/tcp_slow_start_after_idle"
		printf '%s\n' "${STUB_RMEM:-212992}" >"$case/root/proc/sys/net/core/rmem_max"
		printf '212992\n' >"$case/root/proc/sys/net/core/wmem_max"
	fi
	if [ -n "${STUB_MEM_KB:-}" ]; then
		printf 'MemTotal:       %s kB\nSwapTotal:      %s kB\n' "$STUB_MEM_KB" "${STUB_SWAP_KB:-0}" >"$case/root/proc/meminfo"
		printf 'Filename\t\t\t\tType\t\tSize\t\tUsed\t\tPriority\n%s' "${STUB_SWAPS:+$STUB_SWAPS
}" >"$case/root/proc/swaps"
	fi
	[ "${STUB_OWNED:-}" != 1 ] || { mkdir -p "$case/lr" && : >"$case/lr/.env"; }
	harden_root "$case/root"
	[ "${STUB_CLOUD_INIT:-}" != 1 ] || { mkdir -p "$case/root/proc/self" && printf '0::/system.slice/cloud-final.service\n' >"$case/root/proc/self/cgroup"; }
	skip=--skip-port-check
	if [ -n "${STUB_PORTS:-}" ]; then
		skip=""
		mkdir -p "$case/root/proc/net"
		printf '  sl  local_address rem_address   st tx_queue rx_queue tr tm->when retrnsmt   uid  timeout inode\n' >"$case/root/proc/net/tcp"
		: >"$case/root/proc/net/tcp6"
		sock=0
		for entry in $STUB_PORTS; do
			p_port="${entry%%:*}" p_rest="${entry#*:}"
			p_name="${p_rest%%:*}" p_pid="${p_rest#*:}"
			sock=$((sock + 1))
			printf '   %s: 00000000:%04X 00000000:0000 0A 00000000:00000000 00:00000000 00000000     0        0 %s 1 0000000000000000 100 0 0 10 0\n' \
				"$sock" "$p_port" "$((4200 + sock))" >>"$case/root/proc/net/tcp"
			mkdir -p "$case/root/proc/$p_pid/fd"
			printf '%s\n' "$p_name" >"$case/root/proc/$p_pid/comm"
			ln -sf "socket:[$((4200 + sock))]" "$case/root/proc/$p_pid/fd/$sock"
		done
	fi
	tty="$case/no-tty"
	if [ -n "${STUB_TTY+set}" ]; then
		tty="$case/tty"
		printf '%s\n' "$STUB_TTY" >"$tty"
	fi
	path="$STUBS:/bin:/usr/bin:/sbin:/usr/sbin"
	[ "${STUB_NO_DOCKER:-}" != 1 ] || path="$case/late:$WORK/nodocker:/bin:/usr/bin:/sbin:/usr/sbin"
	[ "${STUB_SUDO:-}" != 1 ] || path="$WORK/sudo-bin:$path"
	dom="${STUB_DOMAIN-test.example.com}"
	STATUS=0
	(cd "$case" && PATH="$path" STUB_LOG="$case/log" STUB_DOCKER="$STUBS/docker" STUB_LATE="$case/late" \
		LR_TEST_TTY="$tty" LR_TEST_ROOT="$case/root" \
		sh "$SCRIPT" --dir "$case/lr" ${dom:+--domain "$dom"} --no-public-ip-detect $skip "$@") \
		>"$WORK/$name.out" 2>&1 || STATUS=$?
	touch "$case/log"
}

has() { grep -q -- "$2" "$1" || fail "$1 lacks '$2': $(cat "$1")"; }
lacks() { ! grep -q -- "$2" "$1" || fail "$1 has '$2'"; }
# checked NAME: the host checks passed (the run stopped at the missing bundle).
checked() { has "$WORK/$1.out" '/missing is not a launchroom bundle'; }
refused() {
	[ "$STATUS" != 0 ] || fail "$1 should have been refused"
	has "$WORK/$1.out" "$2"
	lacks "$WORK/$1.out" 'not a launchroom bundle'
}
asked() { has "$WORK/$1/tty" "$2"; }
not_asked() { [ ! -f "$WORK/$1/tty" ] || lacks "$WORK/$1/tty" '\[Y/n\]'; }
CONF=/etc/sysctl.d/60-launchroom-inotify.conf
DOCKER_Q="Docker is not installed. Install it now with Docker's official script (get.docker.com)? \[Y/n\]"

# --- Docker is missing --------------------------------------------------
for answer in y Y yes ''; do
	STUB_NO_DOCKER=1 STUB_TTY="$answer" run "docker-yes-$answer" --bundle /missing
	checked "docker-yes-$answer"
	asked "docker-yes-$answer" "$DOCKER_Q"
	has "$WORK/docker-yes-$answer/log" 'get.docker.com ran'
	has "$WORK/docker-yes-$answer.out" 'Docker installed: 28.5.1'
done

for answer in n no nope; do
	STUB_NO_DOCKER=1 STUB_TTY="$answer" run "docker-no-$answer" --bundle /missing
	refused "docker-no-$answer" 'Docker is not installed. Install Docker Engine >= 24'
	asked "docker-no-$answer" "$DOCKER_Q"
	lacks "$WORK/docker-no-$answer/log" 'get.docker.com'
done

# No terminal (automation): stop, and name the flag.
STUB_NO_DOCKER=1 run docker-no-tty --bundle /missing
refused docker-no-tty 'run this again with --install-docker'
lacks "$WORK/docker-no-tty/log" 'get.docker.com'

STUB_NO_DOCKER=1 run docker-flag --install-docker --bundle /missing
checked docker-flag
has "$WORK/docker-flag/log" 'get.docker.com ran'

# LR_INSTALL_DOCKER=1 also skips the prompt on a terminal.
STUB_NO_DOCKER=1 STUB_TTY=n LR_INSTALL_DOCKER=1 run docker-env --bundle /missing
checked docker-env
not_asked docker-env
has "$WORK/docker-env/log" 'get.docker.com ran'

# --no-install-docker / LR_NO_INSTALL_DOCKER=1 never install, not even with --install-docker.
STUB_NO_DOCKER=1 STUB_TTY=y run docker-never --no-install-docker --bundle /missing
refused docker-never 'Docker is not installed. Install Docker Engine >= 24'
not_asked docker-never
lacks "$WORK/docker-never/log" 'get.docker.com'

STUB_NO_DOCKER=1 STUB_TTY=y LR_NO_INSTALL_DOCKER=1 run docker-never-env --install-docker --bundle /missing
refused docker-never-env 'Docker is not installed'
lacks "$WORK/docker-never-env/log" 'get.docker.com'

# A re-run as the user that owns the install (docker group), without sudo:
# refused before asking.
STUB_NO_DOCKER=1 STUB_TTY=y STUB_UID=1000 STUB_OWNED=1 run docker-no-sudo --bundle /missing
refused docker-no-sudo 'installing it needs root'
not_asked docker-no-sudo

# --- not root (D116) -------------------------------------------------------
# Stops before anything else, with the command to run instead (its options
# kept), and changes nothing: no folder, no prompt, no Docker install.
nothing_changed() {
	[ ! -e "$WORK/$1/lr" ] || fail "$1 created the install folder"
	not_asked "$1"
	lacks "$WORK/$1/log" 'get.docker.com'
	lacks "$WORK/$1/log" '^docker'
	lacks "$WORK/$1/log" '^sudo'
	has "$WORK/$1.out" 'Nothing was changed'
	lacks "$WORK/$1.out" '\[1/'
}
STUB_NO_DOCKER=1 STUB_TTY=y STUB_UID=1000 STUB_SUDO=1 run user-sudo --unstable
refused user-sudo 'the installer needs root'
has "$WORK/user-sudo.out" "^    sudo sh $SCRIPT --dir $WORK/user-sudo/lr --domain test.example.com --no-public-ip-detect --skip-port-check --unstable\$"
nothing_changed user-sudo

# From a pipe ($0 is not a file): the curl command with sudo, options after -s --.
STATUS=0
(cd "$WORK" && PATH="$WORK/sudo-bin:$STUBS:/bin:/usr/bin" STUB_UID=1000 STUB_LOG="$WORK/pipe.log" LR_TEST_TTY="$WORK/no-tty" \
	sh -s -- --domain 'dash.example.com' --dir "my dir" <"$SCRIPT") >"$WORK/pipe.out" 2>&1 || STATUS=$?
[ "$STATUS" != 0 ] || fail "pipe should have been refused"
has "$WORK/pipe.out" "^    curl -fsSL https://launchroom.vantezzen.io/install | sudo sh -s -- --domain dash.example.com --dir 'my dir'\$"
[ ! -e "$WORK/my dir" ] || fail "pipe created the install folder"

# No sudo on the system: log in as root.
STUB_NO_DOCKER=1 STUB_TTY=y STUB_UID=1000 run user-no-sudo
refused user-no-sudo 'This system has no sudo: log in as root'
nothing_changed user-no-sudo

# Root through sudo: commands printed for the user carry sudo (finish, fixes).
STUB_TTY=y SUDO_USER=me STUB_PORTS="80:nginx:812" run sudo-port --bundle /missing
refused sudo-port 'port 80: nginx (process 812)'
has "$WORK/sudo-port.out" '^    sudo systemctl disable --now nginx$'

# An update supervisor's run (in a container) is never stopped.
STUB_UID=1000 LR_BUNDLE_VERIFIED=1 run user-supervisor --bundle /missing
checked user-supervisor

# --- ports 80 and 443 (docs/11 §2.1d) ----------------------------------------
# Taken: stops before Docker is installed, names the program and the fix.
STUB_NO_DOCKER=1 STUB_TTY=y STUB_PORTS="80:nginx:812 443:nginx:812" run port-nginx --bundle /missing
refused port-nginx 'launchroom serves your apps and the dashboard on ports 80 and 443, and they are in use:'
has "$WORK/port-nginx.out" '^    port 80: nginx (process 812)$'
has "$WORK/port-nginx.out" '^    port 443: nginx (process 812)$'
has "$WORK/port-nginx.out" '^    systemctl disable --now nginx$'
[ "$(grep -c 'systemctl disable' "$WORK/port-nginx.out")" = 1 ] || fail "port-nginx repeats the fix"
has "$WORK/port-nginx.out" 'add --skip-port-check'
has "$WORK/port-nginx.out" 'Nothing was changed'
not_asked port-nginx
lacks "$WORK/port-nginx/log" 'get.docker.com'

# A Docker container: named by the container, stopped with docker.
STUB_PORTS="443:docker-proxy:900" STUB_PUBLISHER=old-proxy run port-container --bundle /missing
refused port-container '^    port 443: the Docker container old-proxy$'
has "$WORK/port-container.out" '^    docker update --restart=no old-proxy && docker stop old-proxy$'

# Something else: the program and its process, no command guessed.
STUB_PORTS="80:node:77" run port-other --bundle /missing
refused port-other '^    port 80: node (process 77)$'
has "$WORK/port-other.out" 'Stop it, then run the installer again.'

# --- side by side with another platform's proxy (D141) ---------------------
SBS_PORTS="80:docker-proxy:900 443:docker-proxy:900"
SBS_Q="Dokploy's proxy holds ports 80 and 443. Install launchroom beside it and switch later? \[Y/n\]"
# A known platform's proxy on a terminal: asked, Enter installs beside it.
STUB_TTY='' STUB_PORTS="$SBS_PORTS" STUB_PUBLISHER=dokploy-traefik run sbs-ask --bundle /missing
checked sbs-ask
asked sbs-ask "$SBS_Q"
# No: the refusal names the side-by-side option.
STUB_TTY=n STUB_PORTS="$SBS_PORTS" STUB_PUBLISHER=dokploy-traefik run sbs-no --bundle /missing
refused sbs-no 'add --side-by-side --domain <dashboard name>'
has "$WORK/sbs-no.out" '^    port 80: the Docker container dokploy-traefik$'
# No terminal and no option: refused, nothing asked.
STUB_PORTS="$SBS_PORTS" STUB_PUBLISHER=coolify-proxy run sbs-no-tty --bundle /missing
refused sbs-no-tty 'add --side-by-side'
not_asked sbs-no-tty
# An unknown program: never asked, but --side-by-side installs beside it.
STUB_TTY=y STUB_PORTS="80:nginx:812" run sbs-unknown --bundle /missing
refused sbs-unknown 'port 80: nginx (process 812)'
not_asked sbs-unknown
STUB_PORTS="80:nginx:812" run sbs-flag --side-by-side --bundle /missing
checked sbs-flag
# Needs a domain of the user's own (DNS-01 until the switch).
STUB_DOMAIN='' STUB_PORTS="$SBS_PORTS" STUB_PUBLISHER=captain-nginx.1.x run sbs-no-domain --side-by-side --bundle /missing
refused sbs-no-domain '--side-by-side needs --domain'
has "$WORK/sbs-no-domain.out" 'Nothing was changed'
[ ! -e "$WORK/sbs-no-domain/lr" ] || fail "sbs-no-domain created the install folder"
# A swarm whose address pool covers launchroom's range: a warning.
STUB_SWARM=active STUB_POOLS="10.0.0.0/8" STUB_PORTS="$SBS_PORTS" STUB_PUBLISHER=captain-nginx.1.x run sbs-swarm --side-by-side --bundle /missing
checked sbs-swarm
has "$WORK/sbs-swarm.out" 'part of a Docker swarm. launchroom runs beside it and never joins or leaves it'
has "$WORK/sbs-swarm.out" 'LAUNCHROOM_ENVIRONMENT_RANGE'
STUB_SWARM=active STUB_POOLS="172.30.0.0/16" STUB_PORTS="$SBS_PORTS" STUB_PUBLISHER=captain-nginx.1.x run sbs-swarm-other --side-by-side --bundle /missing
lacks "$WORK/sbs-swarm-other.out" 'Docker swarm'
# Free ports: the option isn't needed and the install is a normal one.
STUB_PORTS="8080:node:77" run sbs-free --side-by-side --bundle /missing
checked sbs-free
has "$WORK/sbs-free.out" 'launchroom installs normally'
# The whole run: enrolled in standby with the platform, the tunnel on the last screen.
STUB_TTY='' STUB_PORTS="$SBS_PORTS" STUB_PUBLISHER=dokploy-traefik STUB_BOOTSTRAP='{"serverId":"srv_1","cpKey":"ed25519:c3R1Yg=="}' \
	run sbs-full --bundle "$BUNDLE_DIR"
has "$WORK/sbs-full/log" 'launchroom:servers:bootstrap-local --ingress=standby --platform=dokploy'
has "$WORK/sbs-full.out" '^launchroom: launchroom runs beside Dokploy'
has "$WORK/sbs-full.out" "^    ssh -L 8000:127.0.0.1:8000 root@<this server's address>\$"
has "$WORK/sbs-full.out" 'Get started asks for your DNS provider'
has "$WORK/sbs-full.out" 'After the switch the dashboard is at https://test.example.com'
lacks "$WORK/sbs-full.out" 'launchroom is running at'

# Free ports: no word about them.
STUB_PORTS="8080:node:77" run port-free --bundle /missing
checked port-free
lacks "$WORK/port-free.out" 'in use'

# --- progress and the first question ------------------------------------------
checked docker-yes-y
has "$WORK/docker-yes-y.out" '^launchroom: \[1/5\] Checking this server$'
has "$WORK/docker-yes-y.out" '^launchroom: \[2/5\] Downloading launchroom$'
asked docker-yes-y 'Enter accepts the recommended choice.'

# --- network settings (docs/11 §2.1h) --------------------------------------
NETCONF=/etc/sysctl.d/60-launchroom-network.conf
NETWORK_Q="Tune this server's network settings, so sites load faster for visitors far away? \[Y/n\]"
STUB_SLOWSTART=1 STUB_TTY=y run network-yes --bundle /missing
checked network-yes
asked network-yes "$NETWORK_Q"
has "$WORK/network-yes/root$NETCONF" '^net.ipv4.tcp_slow_start_after_idle = 0$'
has "$WORK/network-yes/root$NETCONF" '^net.core.rmem_max = 7500000$'
has "$WORK/network-yes/root$NETCONF" '^# Undo: .* sysctl -w net.ipv4.tcp_slow_start_after_idle=1 net.core.rmem_max=212992 net.core.wmem_max=212992$'
has "$WORK/network-yes/log" '^sysctl -w net.core.wmem_max=7500000$'

# Values that are as good already stay as they are.
STUB_SLOWSTART=0 STUB_RMEM=16777216 run network-partly --tune-network --bundle /missing
checked network-partly
lacks "$WORK/network-partly/root$NETCONF" 'slow_start\|rmem'
has "$WORK/network-partly/root$NETCONF" '^net.core.wmem_max = 7500000$'

STUB_SLOWSTART=1 STUB_TTY=n run network-no --bundle /missing
checked network-no
[ ! -e "$WORK/network-no/root$NETCONF" ] || fail "network-no wrote $NETCONF"
has "$WORK/network-no.out" '    sysctl -w net.ipv4.tcp_slow_start_after_idle=0 net.core.rmem_max=7500000 net.core.wmem_max=7500000$'

STUB_SLOWSTART=1 run network-no-tty --bundle /missing
checked network-no-tty
[ ! -e "$WORK/network-no-tty/root$NETCONF" ] || fail "network-no-tty wrote $NETCONF"
has "$WORK/network-no-tty.out" 'run this again with --tune-network'

# --- inotify limits -------------------------------------------------------
INOTIFY_Q="This server's inotify limits are low (max_user_watches 8192, max_user_instances 128). Raise them to max_user_watches 524288, max_user_instances 512 now? \[Y/n\]"

for answer in y ''; do
	STUB_WATCHES=8192 STUB_INSTANCES=128 STUB_TTY="$answer" run "inotify-yes-$answer" --bundle /missing
	c="$WORK/inotify-yes-$answer"
	checked "inotify-yes-$answer"
	asked "inotify-yes-$answer" "$INOTIFY_Q"
	has "$c/root$CONF" '^fs.inotify.max_user_watches = 524288$'
	has "$c/root$CONF" '^fs.inotify.max_user_instances = 512$'
	has "$c/root$CONF" '^# Undo: delete this file, then reboot or run: sysctl -w fs.inotify.max_user_watches=8192 fs.inotify.max_user_instances=128$'
	has "$c/log" '^sysctl -w fs.inotify.max_user_watches=524288$'
	has "$c/log" '^sysctl -w fs.inotify.max_user_instances=512$'
	has "$c/root/proc/sys/fs/inotify/max_user_instances" '^512$'
	has "$WORK/inotify-yes-$answer.out" "raised the inotify limits to max_user_watches 524288, max_user_instances 512 ($CONF)"
	perms="$(stat -c %A "$c/root$CONF")"
	[ "$perms" = "-rw-r--r--" ] || fail "inotify-yes-$answer: $CONF is $perms"
done

STUB_WATCHES=8192 STUB_INSTANCES=128 STUB_TTY=n run inotify-no --bundle /missing
checked inotify-no
asked inotify-no "$INOTIFY_Q"
[ ! -e "$WORK/inotify-no/root$CONF" ] || fail "inotify-no wrote $CONF"
lacks "$WORK/inotify-no/log" 'sysctl'
has "$WORK/inotify-no.out" 'Kept the inotify limits'
has "$WORK/inotify-no.out" "printf '%s\\\\n' 'fs.inotify.max_user_watches = 524288' 'fs.inotify.max_user_instances = 512' | tee $CONF"
has "$WORK/inotify-no.out" '    sysctl -w fs.inotify.max_user_watches=524288 fs.inotify.max_user_instances=512$'

# No terminal: nothing changes; the warning names the commands and the flag.
STUB_WATCHES=8192 STUB_INSTANCES=128 run inotify-no-tty --bundle /missing
checked inotify-no-tty
[ ! -e "$WORK/inotify-no-tty/root$CONF" ] || fail "inotify-no-tty wrote $CONF"
lacks "$WORK/inotify-no-tty/log" 'sysctl'
has "$WORK/inotify-no-tty.out" 'run this again with --raise-inotify'
has "$WORK/inotify-no-tty.out" "| tee $CONF"

STUB_WATCHES=8192 STUB_INSTANCES=128 run inotify-flag --raise-inotify --bundle /missing
checked inotify-flag
has "$WORK/inotify-flag/root$CONF" '^fs.inotify.max_user_instances = 512$'
has "$WORK/inotify-flag/log" '^sysctl -w fs.inotify.max_user_instances=512$'

STUB_WATCHES=8192 STUB_INSTANCES=128 STUB_TTY=n LR_RAISE_INOTIFY=1 run inotify-env --bundle /missing
checked inotify-env
not_asked inotify-env
has "$WORK/inotify-env/root$CONF" '^fs.inotify.max_user_watches = 524288$'

# Not root: the sudo commands, nothing written, no prompt.
STUB_WATCHES=8192 STUB_INSTANCES=128 STUB_TTY=y STUB_UID=1000 STUB_OWNED=1 run inotify-user --raise-inotify --bundle /missing
checked inotify-user
not_asked inotify-user
[ ! -e "$WORK/inotify-user/root$CONF" ] || fail "inotify-user wrote $CONF"
has "$WORK/inotify-user.out" 'Raise them as root:'
has "$WORK/inotify-user.out" "| sudo tee $CONF"
has "$WORK/inotify-user.out" '    sudo sysctl -w fs.inotify.max_user_watches=524288 fs.inotify.max_user_instances=512$'

# A higher value is never lowered: only the low key is written.
STUB_WATCHES=1048576 STUB_INSTANCES=128 STUB_TTY=y run inotify-partial --bundle /missing
checked inotify-partial
asked inotify-partial "Raise them to max_user_instances 512 now?"
has "$WORK/inotify-partial/root$CONF" '^fs.inotify.max_user_instances = 512$'
lacks "$WORK/inotify-partial/root$CONF" 'max_user_watches ='
lacks "$WORK/inotify-partial/log" 'max_user_watches'
has "$WORK/inotify-partial/root/proc/sys/fs/inotify/max_user_watches" '^1048576$'

# Low watches, instances between the minimum and the raised value: both go up.
STUB_WATCHES=8192 STUB_INSTANCES=300 run inotify-mixed --raise-inotify --bundle /missing
checked inotify-mixed
has "$WORK/inotify-mixed/root$CONF" '^fs.inotify.max_user_watches = 524288$'
has "$WORK/inotify-mixed/root$CONF" '^fs.inotify.max_user_instances = 512$'

# At the minimum: no prompt, no change.
STUB_WATCHES=65536 STUB_INSTANCES=256 STUB_TTY=y run inotify-ok --bundle /missing
checked inotify-ok
not_asked inotify-ok
[ ! -e "$WORK/inotify-ok/root$CONF" ] || fail "inotify-ok wrote $CONF"
lacks "$WORK/inotify-ok.out" 'inotify'

# An update (launchroomd's supervisor runs the installer in a container) never checks.
STUB_WATCHES=8192 STUB_INSTANCES=128 STUB_TTY=y LR_BUNDLE_VERIFIED=1 run inotify-update --raise-inotify --bundle /missing
checked inotify-update
[ ! -e "$WORK/inotify-update/root$CONF" ] || fail "inotify-update wrote $CONF"
lacks "$WORK/inotify-update.out" 'inotify'

# Docker missing and low limits on one terminal: both prompts.
STUB_NO_DOCKER=1 STUB_WATCHES=8192 STUB_INSTANCES=128 STUB_TTY=y run both --bundle /missing
checked both
asked both "$DOCKER_Q"
asked both "$INOTIFY_Q"
has "$WORK/both/log" 'get.docker.com ran'
has "$WORK/both/root$CONF" '^fs.inotify.max_user_instances = 512$'
# The Enter hint comes once, before the first question.
[ "$(grep -c 'Enter accepts the recommended choice' "$WORK/both/tty")" = 1 ] || fail "both: the Enter hint is not there once"

# --- AppArmor profile for BuildKit (D58) ---------------------------------
AA=/etc/apparmor.d/launchroom-buildkit
AA_Q="This server restricts user namespaces (Ubuntu 23.10 and later), and builds need one. Allow it for launchroom's build container only (AppArmor profile $AA)? \[Y/n\]"
# The printed command, matched as a fixed string.
aa_cmd() { printf "    printf 'abi <abi/4.0>,\\\\ninclude <tunables/global>\\\\nprofile launchroom-buildkit flags=(unconfined) {\\\\n  userns,\\\\n}\\\\n' | %stee %s >/dev/null && %sapparmor_parser -r -W %s" "$1" "$AA" "$1" "$AA"; }
has_fixed() { grep -qF -- "$2" "$1" || fail "$1 lacks '$2': $(cat "$1")"; }

for answer in y ''; do
	 STUB_USERNS=1 STUB_TTY="$answer" run "aa-yes-$answer" --bundle /missing
	c="$WORK/aa-yes-$answer"
	checked "aa-yes-$answer"
	has "$c/tty" "$AA_Q"
	has "$c/root$AA" '^profile launchroom-buildkit flags=(unconfined) {$'
	has "$c/root$AA" '^  userns,$'
	has "$c/root$AA" '^abi <abi/4.0>,$'
	has "$c/root$AA" '^# Undo: apparmor_parser -R /etc/apparmor.d/launchroom-buildkit, then delete this file.$'
	has "$c/log" "^apparmor_parser -r -W $c/root$AA\$"
	has "$WORK/aa-yes-$answer.out" "allowed user namespaces for launchroom's build container ($AA)"
	perms="$(stat -c %A "$c/root$AA")"
	[ "$perms" = "-rw-r--r--" ] || fail "aa-yes-$answer: $AA is $perms"
done

 STUB_USERNS=1 STUB_TTY=n run aa-no --bundle /missing
checked aa-no
has "$WORK/aa-no/tty" "$AA_Q"
[ ! -e "$WORK/aa-no/root$AA" ] || fail "aa-no wrote $AA"
lacks "$WORK/aa-no/log" 'apparmor_parser'
has "$WORK/aa-no.out" 'Builds on this server will fail until'
has_fixed "$WORK/aa-no.out" "$(aa_cmd '')"

# No terminal: the commands and the flag; nothing written.
 STUB_USERNS=1 run aa-no-tty --bundle /missing
checked aa-no-tty
[ ! -e "$WORK/aa-no-tty/root$AA" ] || fail "aa-no-tty wrote $AA"
has "$WORK/aa-no-tty.out" 'run this again with --allow-buildkit-userns'

 STUB_USERNS=1 run aa-flag --allow-buildkit-userns --bundle /missing
checked aa-flag
has "$WORK/aa-flag/root$AA" '^  userns,$'
has "$WORK/aa-flag/log" 'apparmor_parser -r -W'

 STUB_USERNS=1 STUB_TTY=n LR_BUILDKIT_APPARMOR=1 run aa-env --bundle /missing
checked aa-env
lacks "$WORK/aa-env/tty" 'user namespaces'
has "$WORK/aa-env/root$AA" '^  userns,$'

# Not root: the sudo commands, nothing written, no prompt.
 STUB_USERNS=1 STUB_TTY=y STUB_UID=1000 STUB_OWNED=1 run aa-user --allow-buildkit-userns --bundle /missing
checked aa-user
[ ! -e "$WORK/aa-user/root$AA" ] || fail "aa-user wrote $AA"
lacks "$WORK/aa-user/log" 'apparmor_parser'
lacks "$WORK/aa-user/tty" 'user namespaces'
has_fixed "$WORK/aa-user.out" "$(aa_cmd 'sudo ')"

# The load fails: a warning, the install goes on.
 STUB_USERNS=1 STUB_AA_FAIL=1 run aa-fail --allow-buildkit-userns --bundle /missing
checked aa-fail
has "$WORK/aa-fail.out" "apparmor_parser could not load $AA"

# Restriction off, missing (older kernels) or AppArmor off: nothing happens.
for v in 0 ''; do
	 STUB_USERNS="$v" STUB_TTY=y run "aa-open-$v" --bundle /missing
	checked "aa-open-$v"
	[ ! -e "$WORK/aa-open-$v/root$AA" ] || fail "aa-open-$v wrote $AA"
	lacks "$WORK/aa-open-$v.out" 'user namespaces'
done
 STUB_USERNS=1 STUB_APPARMOR=N STUB_TTY=y run aa-off --bundle /missing
checked aa-off
[ ! -e "$WORK/aa-off/root$AA" ] || fail "aa-off wrote $AA"

# Already allowed (a re-run): reloaded without asking.
mkdir -p "$WORK/aa-rerun/root/etc/apparmor.d"
cp "$WORK/aa-flag/root$AA" "$WORK/aa-rerun/root$AA"
 STUB_USERNS=1 STUB_TTY=n run aa-rerun --bundle /missing
checked aa-rerun
lacks "$WORK/aa-rerun/tty" 'user namespaces'
has "$WORK/aa-rerun/log" 'apparmor_parser -r -W'
lacks "$WORK/aa-rerun.out" 'Builds on this server will fail'

# An update never touches it.
LR_BUNDLE_VERIFIED=1 STUB_USERNS=1 STUB_TTY=y run aa-update --allow-buildkit-userns --bundle /missing
checked aa-update
[ ! -e "$WORK/aa-update/root$AA" ] || fail "aa-update wrote $AA"
lacks "$WORK/aa-update.out" 'user namespaces'

# --- Swap on small hosts (D59) -----------------------------------------------
SW=/swapfile-launchroom
SW_CONF=/etc/sysctl.d/60-launchroom-swap.conf
SW_Q="This server has 1.9 GB of memory and no swap, so builds can run out of memory. Create a 2 GB swap file ($SW)? \[Y/n\]"
SMALL=2014000
# swap_made NAME: the file, its fstab line (once), swappiness and the calls.
swap_made() {
	c="$WORK/$1"
	[ -f "$c/root$SW" ] || fail "$1: no $SW"
	perms="$(stat -c %A "$c/root$SW")"
	[ "$perms" = "-rw-------" ] || fail "$1: $SW is $perms"
	[ "$(grep -c "^$SW none swap sw 0 0\$" "$c/root/etc/fstab")" = 1 ] || fail "$1: fstab line missing or twice: $(cat "$c/root/etc/fstab")"
	has "$c/root$SW_CONF" '^vm.swappiness = 10$'
	has "$c/log" "^swapon $c/root$SW\$"
	has "$c/log" '^sysctl -w vm.swappiness=10$'
	has "$WORK/$1.out" "created a 2 GB swap file ($SW, vm.swappiness=10)"
}
no_swap_made() {
	[ ! -e "$WORK/$1/root$SW" ] || fail "$1 created $SW"
	lacks "$WORK/$1/log" 'swapon'
}

for answer in y ''; do
	STUB_MEM_KB=$SMALL STUB_TTY="$answer" run "swap-yes-$answer" --bundle /missing
	checked "swap-yes-$answer"
	asked "swap-yes-$answer" "$SW_Q"
	has "$WORK/swap-yes-$answer/log" "^fallocate -l 2048M $WORK/swap-yes-$answer/root$SW\$"
	has "$WORK/swap-yes-$answer/log" "^mkswap $WORK/swap-yes-$answer/root$SW\$"
	swap_made "swap-yes-$answer"
done

STUB_MEM_KB=$SMALL run swap-flag --create-swap --bundle /missing
checked swap-flag
swap_made swap-flag
# A re-run reuses the file: no new file, one fstab line.
mv "$WORK/swap-flag.out" "$WORK/swap-flag-first.out"
: >"$WORK/swap-flag/log"
STUB_MEM_KB=$SMALL run swap-flag --create-swap --bundle /missing
checked swap-flag
lacks "$WORK/swap-flag/log" 'fallocate'
swap_made swap-flag

mkdir -p "$WORK/swap-existing/root"
printf 'keep this file\n' >"$WORK/swap-existing/root$SW"
STUB_MEM_KB=$SMALL STUB_SWAPON_FAIL=1 run swap-existing --create-swap --bundle /missing
checked swap-existing
has "$WORK/swap-existing/root$SW" '^keep this file$'
lacks "$WORK/swap-existing/log" 'mkswap'
has "$WORK/swap-existing.out" 'an existing file is never reformatted'

# A new file the file system can't swap on is removed again.
STUB_MEM_KB=$SMALL STUB_SWAPON_FAIL=1 run swap-unsupported --create-swap --bundle /missing
checked swap-unsupported
[ ! -e "$WORK/swap-unsupported/root$SW" ] || fail "swap-unsupported left $SW behind"
lacks "$WORK/swap-unsupported/log" 'sysctl -w vm.swappiness'
has "$WORK/swap-unsupported.out" 'may not support swap files); removed it'

mkdir -p "$WORK/swap-link/root"
printf 'keep this target\n' >"$WORK/swap-link/target"
ln -s "$WORK/swap-link/target" "$WORK/swap-link/root$SW"
STUB_MEM_KB=$SMALL run swap-link --create-swap --bundle /missing
checked swap-link
lacks "$WORK/swap-link/log" 'swapon'
has "$WORK/swap-link/target" '^keep this target$'
has "$WORK/swap-link.out" 'is not a regular file; skipped'

STUB_MEM_KB=$SMALL STUB_TTY=n LR_CREATE_SWAP=1 run swap-env --bundle /missing
checked swap-env
not_asked swap-env
swap_made swap-env

# fallocate unsupported (some filesystems): dd writes the file instead.
STUB_MEM_KB=$SMALL STUB_FALLOCATE_FAIL=1 run swap-dd --create-swap --bundle /missing
checked swap-dd
has "$WORK/swap-dd/log" "^dd if=/dev/zero of=$WORK/swap-dd/root$SW bs=1M count=2048\$"
swap_made swap-dd

STUB_MEM_KB=$SMALL STUB_TTY=n run swap-no --bundle /missing
checked swap-no
asked swap-no "$SW_Q"
no_swap_made swap-no
has "$WORK/swap-no.out" 'Kept the server without swap'
has "$WORK/swap-no.out" "^    fallocate -l 2G $SW\$"
has "$WORK/swap-no.out" "^    echo '$SW none swap sw 0 0' | tee -a /etc/fstab\$"
has "$WORK/swap-no.out" '^    sysctl -w vm.swappiness=10$'

STUB_MEM_KB=$SMALL run swap-no-tty --bundle /missing
checked swap-no-tty
no_swap_made swap-no-tty
has "$WORK/swap-no-tty.out" 'run this again with --create-swap'
has "$WORK/swap-no-tty.out" "^    mkswap $SW\$"

STUB_MEM_KB=$SMALL STUB_TTY=y STUB_UID=1000 STUB_OWNED=1 run swap-user --create-swap --bundle /missing
checked swap-user
not_asked swap-user
no_swap_made swap-user
has "$WORK/swap-user.out" 'Add a 2 GB swap file as root:'
has "$WORK/swap-user.out" "^    sudo fallocate -l 2G $SW\$"
has "$WORK/swap-user.out" "^    sudo swapon $SW\$"
has "$WORK/swap-user.out" "^    echo 'vm.swappiness = 10' | sudo tee $SW_CONF\$"

# Not enough disk: a warning, nothing created.
STUB_MEM_KB=$SMALL STUB_DF_KB=2000000 run swap-disk --create-swap --bundle /missing
checked swap-disk
no_swap_made swap-disk
has "$WORK/swap-disk.out" 'not enough free disk space for a 2 GB swap file (1953 MB free, 3072 MB needed); skipped.'

# Enough memory, or swap already on: nothing happens.
STUB_MEM_KB=8000000 STUB_TTY=y run swap-big --bundle /missing
checked swap-big
not_asked swap-big
no_swap_made swap-big
STUB_MEM_KB=$SMALL STUB_SWAP_KB=1048572 STUB_TTY=y run swap-has --bundle /missing
checked swap-has
not_asked swap-has
no_swap_made swap-has
STUB_MEM_KB=$SMALL STUB_SWAPS='/dev/zram0 partition 1048572 0 100' STUB_TTY=y run swap-zram --bundle /missing
checked swap-zram
not_asked swap-zram
no_swap_made swap-zram

# An update never touches it.
LR_BUNDLE_VERIFIED=1 STUB_MEM_KB=$SMALL STUB_TTY=y run swap-update --create-swap --bundle /missing
checked swap-update
no_swap_made swap-update
lacks "$WORK/swap-update.out" 'swap'

# --- update channel -------------------------------------------------------
# The run stops at the local launchroomd's enrollment (the stub dashboard
# returns no key), after .env is written.
run channel-beta --unstable --bundle "$BUNDLE_DIR"
has "$WORK/channel-beta/lr/.env" '^LR_UPDATES_CHANNEL=beta$'
has "$WORK/channel-beta.out" 'did not return its signing key'
mv "$WORK/channel-beta.out" "$WORK/channel-beta-first.out"
run channel-beta --bundle "$BUNDLE_DIR"
has "$WORK/channel-beta/lr/.env" '^LR_UPDATES_CHANNEL=beta$'
[ "$(grep -c '^LR_UPDATES_CHANNEL=' "$WORK/channel-beta/lr/.env")" = 1 ] || fail "LR_UPDATES_CHANNEL twice in .env"

run channel-stable --bundle "$BUNDLE_DIR"
lacks "$WORK/channel-stable/lr/.env" 'LR_UPDATES_CHANNEL'
has "$WORK/channel-stable/lr/compose.yml" 'LAUNCHROOM_UPDATES_CHANNEL: ..LR_UPDATES_CHANNEL[:}]'

# --- moving launchroom here (install.sh --move, docs/14 §13.4) -----------
# Each run stops at the hand-over (the stub receiver fails it).
JOINED='{"move":"cpm_1","code":"AAAA-BBBB","url":"https://old.example.com","joined":true'
# enrolled NAME: this machine's launchroomd already enrolled (an earlier,
# cancelled move left it a server of the old dashboard).
enrolled() { mkdir -p "$WORK/$1/lr/data/daemon" && printf '{"serverId":"srv_1"}\n' >"$WORK/$1/lr/data/daemon/enrollment.json"; }

# Already a server: proven with its key (root, read-only data folder), then
# the move continues with it; no join token is written.
enrolled move-connected
STUB_MOVE_JOIN="$JOINED,\"connected\":\"netcup\"}" run move-connected --move lrmv1.tok --bundle "$BUNDLE_DIR"
has "$WORK/move-connected/log" "compose run --rm -T --user 0 -e LR_MOVE_TOKEN -v $WORK/move-connected/lr/data/daemon:/run/launchroom-server:ro dashboard php artisan launchroom:move:receive --prove-server=/run/launchroom-server --json"
has "$WORK/move-connected.out" 'already connected to https://old.example.com as netcup. The move continues with that server.'
lacks "$WORK/move-connected.out" 'this server joined'
[ ! -f "$WORK/move-connected/lr/data/daemon/join-token" ] || fail "move-connected wrote a join token"
has "$WORK/move-connected.out" 'the hand-over failed'

# An older dashboard issued a join token this machine can't use: say so
# instead of skipping it (the dashboard would wait for it forever).
enrolled move-old-dashboard
STUB_MOVE_JOIN="$JOINED}" STUB_MOVE_JOIN_TOKEN=lr_jt_x run move-old-dashboard --move lrmv1.tok --bundle "$BUNDLE_DIR"
refused move-old-dashboard "already connected to launchroom, so it can't use the join token"
lacks "$WORK/move-old-dashboard.out" 'this server joined'

# A new machine: no proof, it joins with the join token as before.
STUB_MOVE_JOIN="$JOINED}" run move-new --move lrmv1.tok --bundle "$BUNDLE_DIR"
lacks "$WORK/move-new/log" 'prove-server'
has "$WORK/move-new.out" 'this server joined launchroom at https://old.example.com.'

# A server that joined with server.sh (its own folder): the move continues it
# from the new folder with its identity and local settings, and only one
# launchroomd is left.
old_server() {
	mkdir -p "$WORK/$1/launchroomd/data"
	printf '{"serverId":"srv_1","controlPlaneUrl":"https://old.example.com"}\n' >"$WORK/$1/launchroomd/data/enrollment.json"
	printf 'LR_DAEMON_IMAGE=old\nLR_CONTROL_PLANE_URL=https://old.example.com\nLR_CP_KEY=ed25519:b2xk\nLR_REMOTE_ACCESS=off\nLR_PUBLIC_IPS=\n' >"$WORK/$1/launchroomd/.env"
}
old_server move-adopt
STUB_EXISTING="launchroomd|$WORK/move-adopt/launchroomd" STUB_MOVE_JOIN="$JOINED,\"connected\":\"netcup\"}" \
	run move-adopt --move lrmv1.tok --bundle "$BUNDLE_DIR"
has "$WORK/move-adopt.out" 'already connected to https://old.example.com as netcup. The move continues with that server.'
has "$WORK/move-adopt/log" 'prove-server=/run/launchroom-server'
has "$WORK/move-adopt/lr/data/daemon/enrollment.json" 'srv_1'
has "$WORK/move-adopt/lr/.env" '^LR_REMOTE_ACCESS=off$'
lacks "$WORK/move-adopt/lr/.env" '^LR_DAEMON_IMAGE=old$'
[ ! -e "$WORK/move-adopt/launchroomd" ] || fail "move-adopt left the old folder in place"
[ -f "$WORK/move-adopt/launchroomd.moved/.env" ] || fail "move-adopt removed the old folder's settings"

# Without a move, a second launchroomd is refused before anything is written.
old_server second-daemon
STUB_EXISTING="launchroomd|$WORK/second-daemon/launchroomd" run second-daemon --bundle "$BUNDLE_DIR"
refused second-daemon 'this server is already connected to launchroom at https://old.example.com'
[ ! -e "$WORK/second-daemon/lr/.env" ] || fail "second-daemon wrote an install"
STUB_EXISTING="launchroom|/srv/launchroom" run second-dashboard --bundle "$BUNDLE_DIR"
refused second-dashboard 'launchroom already runs on this server, in /srv/launchroom'

# The takeover refuses: the reason is printed, the old dashboard gets it
# (the hand-over is aborted there) and the continue command is named.
STUB_MOVE_JOIN="$JOINED}" STUB_MOVE_HANDOVER=ok STUB_TAKEOVER_ERROR='web (Shop / production) still runs on old-box. Move, stop or remove it first.' \
	run move-refused --move lrmv1.tok --bundle "$BUNDLE_DIR"
refused move-refused 'the new server refused to take over: web (Shop / production) still runs on old-box. Move, stop or remove it first.'
has "$WORK/move-refused.out" "run: cd $WORK/move-refused/lr && ./launchroom move continue"
has "$WORK/move-refused/log" 'launchroom:move:receive --abort=the new server refused to take over: web (Shop / production) still runs on old-box'
has "$WORK/move-refused/log" 'compose stop dashboard horizon reverb scheduler'
has "$WORK/move-refused/lr/.move" "^bundle=$BUNDLE_DIR\$"
has "$WORK/move-refused/lr/.move" '^domain=test.example.com$'
has "$WORK/move-refused/lr/.move" '^port-check=0$'

# Continued after an interrupted takeover: not taken over yet, so the old
# dashboard's (next) hand-over is fetched and restored again.
STUB_MOVE_STATE=ready STUB_MOVE_JOIN="$JOINED}" STUB_MOVE_HANDOVER=ok STUB_TAKEOVER_ERROR=again \
	run move-refused --move-continue --bundle "$BUNDLE_DIR"
refused move-refused 'the new server refused to take over: again'
has "$WORK/move-refused.out" 'continuing the move in'
has "$WORK/move-refused.out" 'continuing with the bundle this move started with'
lacks "$WORK/move-refused.out" 'NOT signature-verified'

# Continued once it took over: no join, no hand-over; the local launchroomd
# connects, the old dashboard hears that the move finished, the state goes.
mkdir -p "$WORK/move-done/lr/data/daemon"
printf '{"serverId":"srv_1"}\n' >"$WORK/move-done/lr/data/daemon/enrollment.json"
printf 'bundle=%s\ndomain=test.example.com\nmove-url=\ndetect-ip=0\nport-check=0\n' "$BUNDLE_DIR" >"$WORK/move-done/lr/.move"
STUB_MOVE_STATE="done" STUB_BOOTSTRAP='{"serverId":"srv_1","cpKey":"ed25519:c3R1Yg=="}' \
	run move-done --move-continue --bundle "$BUNDLE_DIR"
[ "$STATUS" = 0 ] || fail "move-done exited $STATUS: $(cat "$WORK/move-done.out")"
has "$WORK/move-done.out" 'this server already took over; finishing the move'
lacks "$WORK/move-done/log" 'move:receive --join'
lacks "$WORK/move-done/log" 'move:receive --handover'
lacks "$WORK/move-done/log" 'launchroom:move:takeover --json'
has "$WORK/move-done/log" 'launchroom:move:receive --complete=https://test.example.com'
has "$WORK/move-done/log" 'entrypoint rm dashboard -rf /data/backups/move$'
[ ! -f "$WORK/move-done/lr/.move" ] || fail "move-done kept .move"

# Nothing to continue without a move here.
run move-nothing --move-continue --bundle "$BUNDLE_DIR"
refused move-nothing 'no move is in progress in'

# --- public IP detection -------------------------------------------------
# Every run passes --no-public-ip-detect: launchroomd follows it (.env)…
has "$WORK/channel-stable/lr/.env" '^LR_PUBLIC_IP_DETECT=off$'
# …except in an update, where launchroomd's supervisor passes the flag.
LR_BUNDLE_VERIFIED=1 run update-ip --bundle "$BUNDLE_DIR"
lacks "$WORK/update-ip/lr/.env" 'LR_PUBLIC_IP_DETECT'

# --- hibernation kill switch (docs/24 §9) ----------------------------------
run no-hibernation --bundle "$BUNDLE_DIR" --no-hibernation
has "$WORK/no-hibernation/lr/.env" '^LR_HIBERNATION=off$'
lacks "$WORK/update-ip/lr/.env" 'LR_HIBERNATION'

# --- low disk and an unsynchronised clock: warnings, never a stop ---------
# shellcheck disable=SC2016 # the stub expands $STUB_NTP itself
printf '#!/bin/sh\nprintf "%%s\\n" "${STUB_NTP:-yes}"\n' >"$STUBS/timedatectl"
chmod +x "$STUBS/timedatectl"
STUB_DF_KB=2000000 STUB_NTP=no run host-health --bundle /missing
checked host-health
has "$WORK/host-health.out" 'only 1953 MB of disk space is free here'
has "$WORK/host-health.out" "clock isn't synchronised"
run host-health-ok --bundle /missing
lacks "$WORK/host-health-ok.out" 'disk space is free'
lacks "$WORK/host-health-ok.out" 'synchronised'
LR_BUNDLE_VERIFIED=1 STUB_DF_KB=2000000 STUB_NTP=no run host-health-update --bundle /missing
lacks "$WORK/host-health-update.out" 'disk space is free'

# --- re-running on an existing install hands over to the update supervisor
existing() {
	mkdir -p "$WORK/$1/lr/data/daemon"
	printf 'APP_KEY=base64:keep\nLR_DAEMON_IMAGE=ghcr.io/vantezzen/launchroomd@sha256:%s\n' \
		0000000000000000000000000000000000000000000000000000000000000000 >"$WORK/$1/lr/.env"
	printf 'services: {}\n' >"$WORK/$1/lr/daemon-compose.yml"
	printf '{}\n' >"$WORK/$1/lr/data/daemon/enrollment.json"
}
existing supervised
STUB_IMAGE=1 STUB_PROBE=1 LR_CADDY_IMAGE=ghcr.io/vantezzen/launchroom-caddy@sha256:1111111111111111111111111111111111111111111111111111111111111111 \
	run supervised --bundle "$BUNDLE_DIR"
[ "$STATUS" = 0 ] || fail "supervised exited $STATUS: $(cat "$WORK/supervised.out")"
has "$WORK/supervised/log" "update-local --dir $WORK/supervised/lr --bundle $BUNDLE_DIR --env LR_CADDY_IMAGE=ghcr.io/vantezzen/launchroom-caddy@sha256:1111"
has "$WORK/supervised/log" "-- --domain test.example.com --no-public-ip-detect"
has "$WORK/supervised/log" "-v /var/run/docker.sock:/var/run/docker.sock -v $WORK/supervised/lr:$WORK/supervised/lr -v $BUNDLE_DIR:$BUNDLE_DIR:ro"
has "$WORK/supervised.out" 'backed up first'
# The inner installer's messages show; its steps and the supervisor's lines go to the log.
has "$WORK/supervised.out" '^launchroom: making https://x the dashboard address again$'
lacks "$WORK/supervised.out" 'Preparing the install folder'
lacks "$WORK/supervised.out" 'update-local: backing up'
lacks "$WORK/supervised.out" 'helper output'
has "$WORK/supervised/lr/install.log" '^update-local: backing up$'
[ ! -e "$WORK/supervised/lr/compose.yml" ] || fail "supervised: the installer wrote the folder itself"
has "$WORK/supervised/lr/.env" '^APP_KEY=base64:keep$'

# A failed supervised update stops the installer.
existing supervised-fail
STUB_IMAGE=1 STUB_PROBE=1 STUB_UPDATE_EXIT=1 run supervised-fail --bundle "$BUNDLE_DIR"
refused supervised-fail 'the update did not finish'
[ ! -e "$WORK/supervised-fail/lr/compose.yml" ] || fail "supervised-fail went on by itself"

# A launchroomd without the supervisor's manual mode: the old path, with a warning.
existing old-daemon
STUB_IMAGE=1 run old-daemon --bundle "$BUNDLE_DIR"
has "$WORK/old-daemon.out" "can't take a backup before updating"
[ -e "$WORK/old-daemon/lr/compose.yml" ] || fail "old-daemon: the installer did not update the folder"

# Run by the supervisor itself: never hands over again.
existing inner
STUB_IMAGE=1 STUB_PROBE=1 LR_BUNDLE_VERIFIED=1 LR_INSTALL_SUPERVISED=1 run inner --bundle "$BUNDLE_DIR"
lacks "$WORK/inner/log" 'update-local'
has "$WORK/inner.out" 'updating from the bundle the installer checked'
has "$WORK/inner/lr/.env" '^LR_PUBLIC_IP_DETECT=off$'
lacks "$WORK/inner.out" 'launchroom is running at'

# --- output (docs/11 §2.1e) -----------------------------------------------
# Not a terminal: plain lines, no escape codes; commands' output goes to
# install.log in the install folder, never the secrets the installer writes.
ESC="$(printf '\033')"
run plain --bundle "$BUNDLE_DIR"
lacks "$WORK/plain.out" "$ESC"
has "$WORK/plain.out" '^launchroom: \[3/5\] Preparing the install folder$'
has "$WORK/plain.out" '^launchroom: \[4/5\] Starting launchroom (2 to 5 minutes the first time)$'
lacks "$WORK/plain.out" 'Container launchroom-postgres-1'
has "$WORK/plain/lr/install.log" '^==== launchroom installer, '
has "$WORK/plain/lr/install.log" '^### \[4/5\] Starting launchroom'
has "$WORK/plain/lr/install.log" '^ Container launchroom-postgres-1 Started$'
for key in APP_KEY DB_PASSWORD VALKEY_PASSWORD REVERB_APP_SECRET; do
	value="$(sed -n "s/^$key=//p" "$WORK/plain/lr/.env")"
	[ -n "$value" ] || fail "plain: no $key in .env"
	lacks "$WORK/plain/lr/install.log" "$value"
done
# A re-run appends to the log.
run plain --bundle "$BUNDLE_DIR"
[ "$(grep -c '^==== launchroom installer, ' "$WORK/plain/lr/install.log")" = 2 ] || fail "plain: the second run did not append to install.log"

# An error: the last lines of the failed command's output, then the error,
# last (an update supervisor reports the last lines of the output).
STUB_DB_FAIL=1 run db-fail --bundle "$BUNDLE_DIR"
refused db-fail 'the database did not start (see above)'
has "$WORK/db-fail.out" "^launchroom: the last lines of its output (full log: $WORK/db-fail/lr/install.log):\$"
has "$WORK/db-fail.out" '^    Error response from daemon: pull access denied for postgres$'
has "$WORK/db-fail.out" '^     Container launchroom-postgres-1 Started$'
tail -n 1 "$WORK/db-fail.out" | grep -q '^launchroom: error: the database did not start' || fail "db-fail: the error is not the last line: $(tail -n 3 "$WORK/db-fail.out")"
lacks "$WORK/db-fail.out" '^    launchroom: '
lacks "$WORK/db-fail.out" '### '

# --verbose streams the commands' output and the details.
STUB_DB_FAIL=1 run verbose --bundle "$BUNDLE_DIR" --verbose
has "$WORK/verbose.out" '^ Container launchroom-postgres-1 Started$'
has "$WORK/verbose.out" '^launchroom: starting postgres and valkey$'
has "$WORK/verbose/lr/install.log" 'pull access denied for postgres'

# A refusal before anything ran names no log and leaves none behind; no
# run leaves the progress view's state behind.
lacks "$WORK/port-nginx.out" 'full log'
[ -z "$(ls -d "${TMPDIR:-/tmp}"/launchroom-ui.* 2>/dev/null)" ] || fail "a run left its UI state behind"
[ -z "$(ls "${TMPDIR:-/tmp}"/launchroom-install.* 2>/dev/null)" ] || fail "a run left a temporary log behind: $(ls "${TMPDIR:-/tmp}"/launchroom-install.*)"

# --- the helper: ./launchroom doctor and status ---------------------------
helper() {
	name="$1"
	shift
	mkdir -p "$WORK/$name/lr/data"
	cp "$BUNDLE_DIR/control-plane/launchroom" "$WORK/$name/lr/launchroom"
	printf 'LR_DAEMON_IMAGE=ghcr.io/vantezzen/launchroomd@sha256:%s\nAPP_URL=https://dash.example.com\n' \
		0000000000000000000000000000000000000000000000000000000000000000 >"$WORK/$name/lr/.env"
	STATUS=0
	(cd "$WORK/$name" && PATH="$STUBS:/bin:/usr/bin" STUB_LOG="$WORK/$name/log" sh "$WORK/$name/lr/launchroom" "$@") \
		>"$WORK/$name.out" 2>&1 </dev/null || STATUS=$?
	touch "$WORK/$name/log"
}
STUB_INFO_FAIL=1 helper doctor-down doctor
refused doctor-down "Docker isn't running"
lacks "$WORK/doctor-down/log" 'doctor --dir'

STUB_IMAGE=1 helper doctor-run doctor --fix start:valkey
[ "$STATUS" = 0 ] || fail "doctor-run exited $STATUS: $(cat "$WORK/doctor-run.out")"
has "$WORK/doctor-run/log" "run --rm -i --label launchroom.managed=true --label launchroom.role=doctor --network host --pid host"
has "$WORK/doctor-run/log" "-v $WORK/doctor-run/lr:$WORK/doctor-run/lr -v /:/host:ro"
has "$WORK/doctor-run/log" "--entrypoint /usr/local/bin/launchroomd ghcr.io/vantezzen/launchroomd@sha256:0000000000000000000000000000000000000000000000000000000000000000 doctor --dir $WORK/doctor-run/lr --fix start:valkey"

STUB_IMAGE=1 STUB_DF_KB=500000 helper doctor-full doctor
has "$WORK/doctor-full.out" 'the disk is almost full'

# ./launchroom move continue: the installer of the bundle the move started
# with, in continue mode; move-takeover is the same command.
helper move-none move continue
refused move-none 'no move is in progress on this server'
mkdir -p "$WORK/fake-bundle/install"
cat >"$WORK/fake-bundle/install/install.sh" <<'EOF'
#!/bin/sh
# Stands in for an installer that knows --move-continue.
printf 'installer %s\n' "$*"
EOF
for cmd in "move continue" move-takeover; do
	name="move-cli-$(printf '%s' "$cmd" | tr ' ' -)"
	mkdir -p "$WORK/$name/lr"
	printf 'bundle=%s\n' "$WORK/fake-bundle" >"$WORK/$name/lr/.move"
	# shellcheck disable=SC2086 # the command's words
	helper "$name" $cmd
	[ "$STATUS" = 0 ] || fail "$name exited $STATUS: $(cat "$WORK/$name.out")"
	has "$WORK/$name.out" "installer --dir $WORK/$name/lr --bundle $WORK/fake-bundle --move-continue"
done
helper tinker tinker
has "$WORK/tinker/log" 'compose exec dashboard php artisan tinker'
has "$WORK/tinker.out" 'skip launchroom.s checks and the audit log'

STUB_PSQL_FAIL=1 helper status-db-down status
has "$WORK/status-db-down.out" "launchroomd: unknown (the database isn't answering"
helper status-ok status
has "$WORK/status-ok.out" 'launchroomd: srv_01 online'

# --- basic hardening (D164) ------------------------------------------------
UU_FILE=/etc/apt/apt.conf.d/52launchroom-security-updates
JAIL_FILE=/etc/fail2ban/jail.d/launchroom-sshd.local
BOTH_Q='Turn on both? Press c to choose each. \[Y/c/n\]'
hardened() {
	has "$WORK/$1/root$UU_FILE" '^APT::Periodic::Unattended-Upgrade "1";$'
	has "$WORK/$1/root$UU_FILE" '^#clear Unattended-Upgrade::Origins-Pattern;$'
	# shellcheck disable=SC2016 # unattended-upgrades' own variable, literally
	has "$WORK/$1/root$UU_FILE" 'origin=Debian,codename=${distro_codename}-security,label=Debian-Security'
	has "$WORK/$1/root$UU_FILE" '^Unattended-Upgrade::Automatic-Reboot "false";$'
	has "$WORK/$1/root$JAIL_FILE" '^\[sshd\]$'
	has "$WORK/$1/root$JAIL_FILE" '^backend = systemd$'
	has "$WORK/$1/log" '^apt-get .*install -y unattended-upgrades$'
	has "$WORK/$1/log" '^apt-get .*install -y fail2ban python3-systemd$'
	has "$WORK/$1/log" '^systemctl restart fail2ban$'
	has "$WORK/$1.out" 'turned on automatic security updates (security fixes only, no automatic restart)'
	has "$WORK/$1.out" 'turned on fail2ban for SSH'
	has "$WORK/$1.out" '\[2/6\] Basic hardening'
}
not_hardened() {
	[ ! -e "$WORK/$1/root$UU_FILE" ] || fail "$1 wrote $UU_FILE"
	[ ! -e "$WORK/$1/root$JAIL_FILE" ] || fail "$1 wrote $JAIL_FILE"
	lacks "$WORK/$1/log" 'apt-get .*install'
}

# Enter accepts both; one apt-get update for both packages.
STUB_OS=debian STUB_TTY='' run harden-enter --bundle /missing
checked harden-enter
asked harden-enter "$BOTH_Q"
has "$WORK/harden-enter.out" 'Automatic security updates install security fixes every day and never restart the server.'
has "$WORK/harden-enter.out" 'fail2ban blocks addresses that keep failing to log in over SSH.'
hardened harden-enter
[ "$(grep -c '^apt-get update' "$WORK/harden-enter/log")" = 1 ] || fail "harden-enter ran apt-get update more than once"

# n skips; c asks about each (the stub terminal answers c again: no to both).
STUB_OS=debian STUB_TTY=n run harden-no --bundle /missing
checked harden-no
not_hardened harden-no
has "$WORK/harden-no.out" 'skipped basic hardening. To add it later, see https://launchroom.vantezzen.io/docs/servers/basic-hardening'
STUB_OS=debian STUB_TTY=c run harden-choose --bundle /missing
checked harden-choose
asked harden-choose 'Turn on automatic security updates? \[Y/n\]'
asked harden-choose 'Turn on fail2ban for SSH? \[Y/n\]'
not_hardened harden-choose

# What is on already isn't asked about (Ubuntu ships unattended-upgrades on).
STUB_OS=ubuntu STUB_UU=1 STUB_TTY='' run harden-partial --bundle /missing
checked harden-partial
asked harden-partial 'Turn on fail2ban for SSH? \[Y/n\]'
lacks "$WORK/harden-partial/tty" 'Turn on both'
has "$WORK/harden-partial.out" 'automatic security updates are already on.'
lacks "$WORK/harden-partial/log" 'install -y unattended-upgrades'
has "$WORK/harden-partial/log" '^apt-get .*install -y fail2ban python3-systemd$'
STUB_OS=ubuntu STUB_UU=1 STUB_F2B=1 STUB_TTY='' run harden-on --bundle /missing
checked harden-on
not_asked harden-on
lacks "$WORK/harden-on/tty" 'Turn on'
lacks "$WORK/harden-on.out" 'Basic hardening'
has "$WORK/harden-on.out" 'basic hardening is already on: automatic security updates and fail2ban.'
not_hardened harden-on

# Without a terminal nothing changes; --harden / LR_HARDEN turn it on.
STUB_OS=debian run harden-no-tty --bundle /missing
checked harden-no-tty
not_hardened harden-no-tty
has "$WORK/harden-no-tty.out" "basic hardening isn't set up (automatic security updates, fail2ban for SSH). Run this again with --harden to add it"
lacks "$WORK/harden-no-tty.out" 'Basic hardening'
STUB_OS=debian run harden-flag --harden --bundle /missing
checked harden-flag
hardened harden-flag
STUB_OS=debian run harden-one --harden=fail2ban --bundle /missing
checked harden-one
[ ! -e "$WORK/harden-one/root$UU_FILE" ] || fail "harden-one turned on security updates"
has "$WORK/harden-one/root$JAIL_FILE" '^enabled = true$'
STUB_OS=debian LR_HARDEN=updates run harden-env --bundle /missing
checked harden-env
has "$WORK/harden-env/root$UU_FILE" 'Automatic-Reboot "false"'
[ ! -e "$WORK/harden-env/root$JAIL_FILE" ] || fail "harden-env turned on fail2ban"
# The flag wins over LR_HARDEN; --no-harden never asks.
STUB_OS=debian STUB_TTY='' LR_HARDEN=1 run harden-never --no-harden --bundle /missing
checked harden-never
not_asked harden-never
lacks "$WORK/harden-never/tty" 'Turn on'
lacks "$WORK/harden-never.out" 'hardening'
not_hardened harden-never
run harden-bad --harden=firewall --bundle /missing
refused harden-bad '--harden takes updates, fail2ban or both (--harden=updates,fail2ban), not "firewall"'

# Not offered elsewhere: one line, nothing asked.
STUB_OS=alpine STUB_TTY='' run harden-alpine --bundle /missing
checked harden-alpine
has "$WORK/harden-alpine.out" 'skipped basic hardening: it is offered on Debian and Ubuntu, and this server runs Alpine Linux v3.21.'
lacks "$WORK/harden-alpine/tty" 'Turn on'
STUB_OS=debian STUB_SYSTEMD=0 STUB_TTY='' run harden-no-systemd --bundle /missing
checked harden-no-systemd
has "$WORK/harden-no-systemd.out" "skipped basic hardening: it needs systemd and apt"
not_hardened harden-no-systemd

# A failed install warns and the install goes on.
STUB_OS=debian STUB_APT_FAIL=1 run harden-apt-fail --harden --bundle /missing
checked harden-apt-fail
has "$WORK/harden-apt-fail.out" "could not install unattended-upgrades (the log has apt's output); automatic security updates stay off."
has "$WORK/harden-apt-fail.out" "could not install fail2ban (the log has apt's output); it stays off."

# --- --recommended (D179) --------------------------------------------------
# Everything this server needs, without a question, listed before the first change.
cp "$STUBS/apt-get" "$STUBS/apt-config" "$STUBS/fail2ban-client" "$STUBS/systemctl" "$WORK/nodocker/"
STUB_NO_DOCKER=1 STUB_OS=debian STUB_USERNS=1 STUB_MEM_KB=2000000 STUB_INSTANCES=128 STUB_SLOWSTART=1 STUB_APT_BUSY=1 STUB_TTY=n run rec-full --recommended --bundle /missing
checked rec-full
not_asked rec-full
hardened rec-full
has "$WORK/rec-full/log" 'get.docker.com ran'
has "$WORK/rec-full/log" 'mkswap'
has "$WORK/rec-full/log" 'apparmor_parser -r'
[ -f "$WORK/rec-full/root$CONF" ] || fail "rec-full didn't raise the inotify limits"
has "$WORK/rec-full.out" "waiting for this server's own package updates to finish"
[ "$(grep -n -m1 'makes these changes outside' "$WORK/rec-full.out" | cut -d: -f1)" -lt "$(grep -n -m1 'installing Docker Engine' "$WORK/rec-full.out" | cut -d: -f1)" ] ||
	fail "rec-full lists its changes after the first one"
for line in 'install Docker with' 'raise the inotify limits' 'tune the network settings' "allow user namespaces for launchroom's build container" \
	'create a 2 GB swap file' 'turn on automatic security updates' 'turn on fail2ban for SSH'; do
	has "$WORK/rec-full.out" "^launchroom: - $line"
done
# A second run finds everything in place.
STUB_OS=debian STUB_USERNS=1 STUB_MEM_KB=2000000 STUB_SWAP_KB=2097148 LR_RECOMMENDED=1 run rec-full --bundle /missing
checked rec-full
has "$WORK/rec-full.out" '^launchroom: --recommended: this server needs no changes outside the install folder.$'
# Explicit refusals win.
STUB_OS=debian LR_HARDEN=0 run rec-no-harden --recommended --bundle /missing
checked rec-no-harden
not_hardened rec-no-harden
lacks "$WORK/rec-no-harden.out" 'turn on'
STUB_OS=debian run rec-updates --recommended --harden=updates --bundle /missing
checked rec-updates
has "$WORK/rec-updates.out" 'turn on automatic security updates'
lacks "$WORK/rec-updates.out" 'turn on fail2ban'
STUB_NO_DOCKER=1 run rec-no-docker --recommended --no-install-docker --bundle /missing
refused rec-no-docker 'Docker is not installed'
lacks "$WORK/rec-no-docker.out" 'install Docker with'

# --- the first boot (D179) -------------------------------------------------
NOTICE=/etc/profile.d/launchroom-setup.sh
# login NAME [UID]: what the next interactive login shows.
login() { PATH="$STUBS:$PATH" STUB_UID="${2:-0}" sh -i -c ". '$WORK/$1/root$NOTICE'" >"$WORK/$1.login" 2>/dev/null </dev/null || fail "$1: the login message fails a login"; }
# A stopped install: the next login says so, and how to go on.
STUB_CLOUD_INIT=1 run boot-stopped --recommended --bundle "/missing it's"
[ "$STATUS" != 0 ] || fail "boot-stopped should have failed"
login boot-stopped 1000
has "$WORK/boot-stopped.login" 'The launchroom install stopped before it was done.'
has "$WORK/boot-stopped.login" '    sudo grep launchroom /var/log/cloud-init-output.log'
has "$WORK/boot-stopped.login" "| sudo sh -s -- --dir $WORK/boot-stopped/lr --domain test.example.com --no-public-ip-detect --skip-port-check --recommended --bundle '/missing it'\\\\''s'\$"
[ "$(stat -c %a "$WORK/boot-stopped/root$NOTICE")" = 644 ] || fail "the login message isn't readable by everyone"
[ -z "$(PATH="$STUBS:$PATH" sh -c ". '$WORK/boot-stopped/root$NOTICE'")" ] || fail "the login message shows in a script"
# While it runs (this shell's process stands in for the installer's).
sed -i "s#/proc/[0-9][0-9]*#/proc/$$#" "$WORK/boot-stopped/root$NOTICE"
login boot-stopped
has "$WORK/boot-stopped.login" 'launchroom is being installed.'
has "$WORK/boot-stopped.login" '^    tail -f /var/log/cloud-init-output.log'
# Done: the command for the setup link, never the link itself.
for name in boot-done boot-flag; do
	flag=""
	[ "$name" = boot-done ] || flag=--first-boot
	STUB_BOOTSTRAP='{"serverId":"srv_1","cpKey":"ed25519:c3R1Yg=="}' STUB_CLOUD_INIT=$([ "$name" = boot-done ] && echo 1 || echo 0) run "$name" --recommended $flag --bundle "$BUNDLE_DIR"
	[ "$STATUS" = 0 ] || fail "$name: exit $STATUS: $(cat "$WORK/$name.out")"
	if grep -rq 'lr_setup_\|setup?token' "$WORK/$name.out" "$WORK/$name/lr/install.log" "$WORK/$name/root/etc"; then fail "$name wrote the setup link somewhere"; fi
	has "$WORK/$name.out" "The setup link isn't printed here, because this output is kept in a log."
	login "$name" 1000
	has "$WORK/$name.login" 'launchroom is running at https://'
	has "$WORK/$name.login" "^    sudo $WORK/$name/lr/launchroom setup-token\$"
done
# By hand afterwards: the link, and the message is gone.
rm "$WORK/boot-done/root/proc/self/cgroup"
STUB_BOOTSTRAP='{"serverId":"srv_1","cpKey":"ed25519:c3R1Yg=="}' run boot-done --bundle "$BUNDLE_DIR"
has "$WORK/boot-done.out" 'setup?token=lr_setup_STUB'
[ ! -e "$WORK/boot-done/root$NOTICE" ] || fail "the login message is still there after the setup link was shown"
# An image of a server that has its owner, booted as a new one: no message.
STUB_BOOTSTRAP='{"serverId":"srv_1","cpKey":"ed25519:c3R1Yg=="}' STUB_CLOUD_INIT=1 STUB_SETUP_DONE=1 run boot-owned --recommended --bundle "$BUNDLE_DIR"
has "$WORK/boot-owned.out" 'Setup is already complete'
[ ! -e "$WORK/boot-owned/root$NOTICE" ] || fail "boot-owned asks for an owner that exists"
# A move's token never lands in the message.
STUB_CLOUD_INIT=1 run boot-move --move lrmv1.secret --bundle /missing
[ ! -e "$WORK/boot-move/root$NOTICE" ] || fail "boot-move wrote a login message"
# Without cloud-init nothing is written.
run no-boot --bundle /missing
[ ! -e "$WORK/no-boot/root$NOTICE" ] || fail "a run by hand wrote a login message"
# Unattended runs without --dir go to root's home, not to cloud-init's /.
(
	export LR_TEST_ROOT="$WORK/boot-dir" STUB_LOG="$WORK/boot-dir.log" PATH="$STUBS:$PATH"
	unset HOME
	sh "$SCRIPT" --first-boot --skip-port-check --bundle /missing >"$WORK/boot-dir.out" 2>&1 || :
)
has "$WORK/boot-dir$NOTICE" '--dir /root/launchroom'
lacks "$WORK/boot-dir$NOTICE" '--first-boot'

# guard/trust.json comes from the installer's own release identity, never
# from data/…/trust.json, which launchroomd can write (docs/09 §6.4).
(
	DIR="$WORK/guardpin"
	mkdir -p "$DIR/data/daemon"
	printf '{"issuer":"https://evil.test","identity":"https://evil.test/","releaseBase":"https://evil.test"}\n' >"$DIR/data/daemon/trust.json"
	# shellcheck disable=SC2329 # called by release.sh on failure
	die() { exit 1; }
	# shellcheck source=/dev/null # the bundle's copy, built by the test
	. "$BUNDLE_DIR/install/lib/release.sh"
	write_guard_trust
	grep -q "\"identity\": \"$SIGNER_IDENTITY\"" "$DIR/guard/trust.json" && ! grep -q evil "$DIR/guard/trust.json"
) || fail "guard pin: guard/trust.json was not written from the installer's own identity"

rm -rf "$WORK"
if [ "$FAILED" != 0 ]; then
	exit 1
fi
printf 'install.sh host preparation tests passed\n'
