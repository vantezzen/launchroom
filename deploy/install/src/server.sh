#!/bin/sh
# launchroomd installer: joins this server to an existing control plane
# (docs/11 §3, docs/03 §3).
#
#   curl -fsSL https://dash.example.com/install/server.sh | sudo env LR_JOIN_TOKEN=lr_jt_… sh
#   … | env LR_JOIN_TOKEN=lr_jt_… sh -s -- --rootless   (rootless Docker as your user, docs/11 §3.2)
#   … | env LR_JOIN_TOKEN=lr_jt_… sh                    (on a Mac, as your user)
#
# On Linux it runs as root (D116): it sets up Docker and the host. Started
# without root it stops before changing anything and prints the command
# with sudo; with rootless Docker (--rootless) it runs as the user that
# owns that Docker.
#
# On a Mac (docs/11 §3.3, D53) the same command, without sudo, installs
# into ~/launchroom and runs launchroomd inside the Linux VM of OrbStack,
# Docker Desktop or Colima. A Mac builds (and, with OrbStack or Colima,
# runs apps); it never serves public traffic.
#
# --verbose    plain output with what happens inside each step and the full
#              output of the commands it runs
#
# In a terminal the installer shows its steps with a progress bar and, under
# the running step, the last line of the command it runs; elsewhere one plain
# line per step and message. The commands' output goes to install.log in the
# install folder. NO_COLOR=1 turns colours off.
#
# --rootless   this server runs rootless Docker (as your user). launchroomd
#              then runs in RootlessKit's network namespace: dockerd-guard
#              exposes 80/443 through RootlessKit's port API (needs
#              net.ipv4.ip_unprivileged_port_start <= 80 on the host), and
#              the capability matrix on the server page shows what is
#              degraded (client addresses, firewall scope, mesh).
#
# The dashboard serves this file with its URL, its signing key and the
# launchroomd image filled in (and the launchroomd compose file embedded). Environment variables
# override those defaults:
#
#   LR_INSTALL_DOCKER      1 = when Docker is missing (Linux), install it with
#                          Docker's official script (get.docker.com) without
#                          asking; also --install-docker. Without it the script
#                          asks, and stops when there is no terminal to ask on.
#   LR_NO_INSTALL_DOCKER   1 = never install Docker, stop with instructions;
#                          also --no-install-docker
#   LR_RAISE_INOTIFY       1 = raise low inotify limits (Linux) without asking;
#                          also --raise-inotify
#   LR_TUNE_NETWORK        1 = set the kernel's network settings for serving
#                          (Linux) without asking; also --tune-network
#   LR_BUILDKIT_APPARMOR   1 = on hosts that restrict user namespaces (Ubuntu
#                          23.10+), load launchroom's AppArmor profile for its
#                          build container without asking; also
#                          --allow-buildkit-userns
#   LR_CREATE_SWAP         1 = with less than 4 GB of memory and no swap (Linux),
#                          create a 2 GB swap file without asking; also
#                          --create-swap
#   LR_HARDEN              1 = turn on basic hardening (Debian and Ubuntu:
#                          automatic security updates and fail2ban for SSH)
#                          without asking; also --harden. updates or fail2ban
#                          turns on one (--harden=updates), 0 never offers it
#                          (--no-harden). Without a terminal and without it
#                          nothing changes and the script says how to add it.
#   LR_RECOMMENDED         1 = the recommended choice for all of the above without
#                          asking, each only where this server needs it, listed
#                          before the first change; also --recommended.
#                          LR_NO_INSTALL_DOCKER and LR_HARDEN win
#   LR_JOIN_TOKEN          single-use join token from "Add server" (required;
#                          from the environment or typed at the prompt, never
#                          as an argument, so it does not show up in `ps`)
#   LR_CONTROL_PLANE_URL   dashboard URL
#   LR_CP_KEY              pinned control-plane signing key (ed25519:<base64>)
#   LR_DAEMON_IMAGE        launchroomd image (digest-pinned)
#   LAUNCHROOM_DAEMON_DIR  install folder (default ./launchroomd, on macOS
#                          ~/launchroom; an existing ./launchroom-agent from
#                          before D27 is moved there)
#   LR_RELEASE_VERSION     release whose signed bundle is verified and used
#                          (default: the dashboard's version)
#   LR_BUNDLE_DIR          use an unpacked release bundle (<bundle>/daemon/compose.yml)
#                          instead of downloading one; NOT signature-verified
#                          (launchroomd's self-update passes the bundle it verified)
#   LR_ALLOW_UNSIGNED=1    development builds without a signed release: use the
#                          compose file embedded by the dashboard, unverified
#   LAUNCHROOM_RELEASE_BASE  release download base (mirrors), default GitHub
#   LR_PUBLIC_IP_DETECT    off = launchroomd never asks IP echo services for this
#                          server's public IP (recorded in .env)
#   LR_PUBLIC_IPS          this server's public IPs, comma-separated (recorded
#                          in .env; for DNS instructions without detection)
#   LR_HIBERNATION         off = never hibernate services on this server
#                          (recorded in .env, docs/24 §9)
#   LR_HOST_INSPECTION     on (or on,volumes) = let an import read the
#                          containers, volumes and networks other platforms run
#                          here, for LR_HOST_INSPECTION_DAYS days (default 7,
#                          at most 30); off = stop now. Recorded in .env with
#                          its expiry; only dockerd-guard reads it (D143)
#
# Nothing is written outside the install folder (on macOS too: no launchd
# jobs; containers restart with the engine, which starts at login), with these
# exceptions on Linux that the script asks about first (or a flag allows):
# Docker itself when it is missing,
# /etc/sysctl.d/60-launchroom-inotify.conf when the kernel's inotify limits
# are below what launchroom needs (max_user_watches >= 65536,
# max_user_instances >= 256; raised to 524288 and 512, never lowered; undo:
# delete the file and reboot), /etc/sysctl.d/60-launchroom-network.conf
# (net.ipv4.tcp_slow_start_after_idle = 0 and UDP buffers of up to 7.5 MB for
# HTTP/3, so sites load faster for visitors far away; undo: delete the file
# and reboot), and /etc/apparmor.d/launchroom-buildkit when
# AppArmor restricts unprivileged user namespaces (Ubuntu 23.10+): it lets
# only launchroom's build container create the user namespace BuildKit
# needs (undo: apparmor_parser -R the file, then delete it), and
# /swapfile-launchroom (2 GB, in /etc/fstab, plus vm.swappiness = 10 in
# /etc/sysctl.d/60-launchroom-swap.conf) when the server has less than 4 GB
# of memory and no swap (undo: swapoff and delete the file, its fstab line
# and the sysctl file), and basic hardening on a new server (Debian and
# Ubuntu, one question: Enter turns on both, c chooses each, n skips;
# measures already on are not asked about): unattended-upgrades with
# /etc/apt/apt.conf.d/52launchroom-security-updates (security updates only,
# no automatic restart) and fail2ban with
# /etc/fail2ban/jail.d/launchroom-sshd.local (the SSH jail); they stay
# after an uninstall (undo: delete the file and restart fail2ban; apt-get
# remove removes the packages). Docker objects carry the label
# launchroom.managed=true. Re-running it with a new token re-enrolls only
# when launchroomd has not enrolled yet.
set -eu

LR_CONTROL_PLANE_URL="${LR_CONTROL_PLANE_URL:-__LAUNCHROOM_URL__}"
LR_CP_KEY="${LR_CP_KEY:-__LAUNCHROOM_CP_KEY__}"
LR_DAEMON_IMAGE="${LR_DAEMON_IMAGE:-__LAUNCHROOM_DAEMON_IMAGE__}"
LR_RELEASE_VERSION="${LR_RELEASE_VERSION:-__LAUNCHROOM_VERSION__}"
OS="$(uname -s)"
if [ -n "${LAUNCHROOM_DAEMON_DIR:-}" ]; then
	DIR="$LAUNCHROOM_DAEMON_DIR"
elif [ "$OS" = Darwin ]; then
	# Under the home folder: every macOS engine shares it with its VM by
	# default (Colima shares nothing else), and it needs no sudo.
	DIR="${HOME:?HOME is not set}/launchroom"
else
	DIR="./launchroomd"
fi
ROOTLESS=0
VERBOSE="${LR_VERBOSE:-0}"
# Docker when it is missing: ask (default), or 1 = install without asking.
# NO_INSTALL_DOCKER=1 never installs and wins over both.
INSTALL_DOCKER="${LR_INSTALL_DOCKER:-0}"
NO_INSTALL_DOCKER="${LR_NO_INSTALL_DOCKER:-0}"
RAISE_INOTIFY="${LR_RAISE_INOTIFY:-0}"
TUNE_NETWORK="${LR_TUNE_NETWORK:-0}"
ALLOW_BUILDKIT_USERNS="${LR_BUILDKIT_APPARMOR:-0}"
CREATE_SWAP="${LR_CREATE_SWAP:-0}"
# The recommended answer to every question about this server (D179).
RECOMMENDED="${LR_RECOMMENDED:-0}"
# Basic hardening (D164): "" = ask on a new server, none = never, or the
# measures to turn on without asking; --harden or LR_HARDEN.
HARDEN=""
# Test seams (deploy/test/server-sh-test.sh): the terminal prompts are read
# from, and a folder standing in for / (for /proc/sys, /proc/meminfo,
# /sys/module, /etc/sysctl.d, /etc/apparmor.d, /etc/fstab and the swap file).
TTY="${LR_TEST_TTY:-/dev/tty}"
HOST_ROOT="${LR_TEST_ROOT:-}"
# macOS engine (docker-desktop, orbstack, colima), set by check_macos.
MAC_ENGINE=""

# The modules, in deploy/install/lib (docs/11 §2.1e): `make gen-installers`
# copies each one in place of its #include line.
#include lib/style.sh
#include lib/ui.sh
#include lib/release.sh
#include lib/host.sh
#include lib/ports.sh
#include lib/apt.sh
#include lib/docker.sh
#include lib/inotify.sh
#include lib/network.sh
#include lib/apparmor.sh
#include lib/swap.sh
#include lib/hardening.sh
#include lib/recommended.sh
#include lib/health.sh
#include lib/server/args.sh
#include lib/server/checks.sh
#include lib/server/macos.sh
#include lib/server/rootless.sh
#include lib/server/existing.sh
#include lib/server/bundle.sh
#include lib/server/env.sh
#include lib/server/connect.sh
#include lib/server/finish.sh

main() {
	parse_args "$@"
	ui_init "launchroom server setup"
	check_root
	ui_start
	ui_plan "Checking this server" "Downloading launchroom" "Connecting this server"
	step "Checking this server"
	check_prerequisites
	[ "$OS" != Linux ] || check_inotify
	[ "$OS" != Linux ] || check_network
	[ "$OS" != Linux ] || check_buildkit_apparmor
	[ "$OS" != Linux ] || check_swap
	[ "$OS" != Linux ] || check_host_health "$DIR"
	unfilled "$LR_CONTROL_PLANE_URL" && die "set LR_CONTROL_PLANE_URL (the dashboard URL)."
	unfilled "$LR_CP_KEY" && die "set LR_CP_KEY (shown next to the join command in the dashboard)."
	unfilled "$LR_DAEMON_IMAGE" && die "set LR_DAEMON_IMAGE."
	case "$LR_CP_KEY" in ed25519:*) ;; *) die "LR_CP_KEY must look like ed25519:<base64>." ;; esac

	migrate_legacy_dir
	check_existing
	if [ "$OS" = Linux ]; then
		if [ "$ENROLLED" = 1 ]; then hardening_check 0; else hardening_check 1; fi
		[ -z "$HARDEN_TODO" ] || ui_plan "Basic hardening" "Downloading launchroom" "Connecting this server"
	fi
	umask 077
	mkdir -p "$DIR/data"
	ui_log_to "$DIR/install.log" "${DIR%/}/install.log"
	step_done "Checked this server"
	if [ -n "$HARDEN_TODO" ]; then
		step "Basic hardening"
		harden_step
	fi
	step "Downloading launchroom"
	fetch_bundle
	write_trust "$DIR/data/trust.json"
	write_guard_trust
	write_compose
	rm -rf "$DIR/.tmp"
	set_env LR_DAEMON_IMAGE "$LR_DAEMON_IMAGE"
	set_env LR_CONTROL_PLANE_URL "$LR_CONTROL_PLANE_URL"
	set_env LR_CP_KEY "$LR_CP_KEY"
	# Kept when unknown: the self-update runs this script in a container
	# that cannot see the host's zone.
	tz="$(host_timezone)"
	[ -z "$tz" ] || set_env LR_HOST_TIMEZONE "$tz"
	record_public_ip_settings
	if [ "$OS" = Darwin ]; then
		setup_macos
	else
		setup_rootless
	fi

	if [ "$ENROLLED" = 1 ]; then
		step "Updating launchroom on this server"
		update_enrolled
		step_done "Updated launchroom on this server"
		ui_finish
		ui_end
		exit 0
	fi

	step "Connecting to $LR_CONTROL_PLANE_URL"
	connect
	step_done "Connected to $LR_CONTROL_PLANE_URL"
	finish
}

main "$@"
