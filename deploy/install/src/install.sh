#!/bin/sh
# launchroom control-plane installer (docs/11 §2).
#
#   curl -fsSL https://launchroom.vantezzen.io/install | sudo sh
#   curl -fsSL https://launchroom.vantezzen.io/install | sudo sh -s -- --domain dash.example.com
#   curl -fsSL https://launchroom.vantezzen.io/install | sudo sh -s -- --unstable
#
# Runs as root (D116): it sets up Docker and the host. Started without root
# it stops before changing anything and prints the command with sudo.
#
# Options:
#   --dir DIR              install folder (default: $LAUNCHROOM_DIR or ./launchroom)
#   --domain HOST          dashboard host name (default: <public-ip>.sslip.io)
#   --version V            release to install (default: latest)
#   --unstable             install the newest release including pre-releases, and
#                          offer pre-releases in Settings → Updates (beta channel)
#   --bundle DIR           use an unpacked bundle (the repo's deploy/ folder) instead
#                          of downloading one. Not signature-verified: for testing,
#                          air-gapped installs and development.
#   --no-public-ip-detect  never contact IP echo services (needs --domain); also
#                          sets LR_PUBLIC_IP_DETECT=off in .env, so launchroomd
#                          does not either. LR_PUBLIC_IPS=<ip,ip> in .env then
#                          names the server's public addresses.
#   --no-hibernation       never hibernate services on this server (sets
#                          LR_HIBERNATION=off in .env; kept on re-runs)
#   --install-docker       when Docker is missing, install it with Docker's official
#                          script (get.docker.com) without asking (also
#                          LR_INSTALL_DOCKER=1). Without it the installer asks,
#                          and stops when there is no terminal to ask on.
#   --no-install-docker    never install Docker: stop with instructions instead
#                          (also LR_NO_INSTALL_DOCKER=1)
#   --raise-inotify        raise low inotify limits without asking (also
#                          LR_RAISE_INOTIFY=1), see below
#   --tune-network         set the kernel's network settings for serving without
#                          asking (also LR_TUNE_NETWORK=1), see below
#   --allow-buildkit-userns  on hosts that restrict user namespaces (Ubuntu
#                          23.10+), load launchroom's AppArmor profile for its
#                          build container without asking (also
#                          LR_BUILDKIT_APPARMOR=1), see below
#   --create-swap          on servers with less than 4 GB of memory and no swap,
#                          create a 2 GB swap file without asking (also
#                          LR_CREATE_SWAP=1), see below
#   --harden               turn on basic hardening without asking (also
#                          LR_HARDEN=1): automatic security updates and
#                          fail2ban for SSH on Debian and Ubuntu, see below.
#                          --harden=updates or --harden=fail2ban turns on one.
#                          Without a terminal and without this flag the
#                          installer changes nothing and says how to add it.
#   --no-harden            never offer basic hardening (also LR_HARDEN=0)
#   --recommended          answer every question about this server with the
#                          recommended choice (also LR_RECOMMENDED=1): sets
#                          --install-docker, --raise-inotify, --tune-network,
#                          --allow-buildkit-userns, --create-swap and --harden,
#                          each only where this server needs it, and lists the
#                          changes before the first one. --no-install-docker,
#                          --no-harden and --harden=… win. SSH logins stay as
#                          they are.
#   --first-boot           the installer runs unattended while the server starts
#                          (also LR_FIRST_BOOT=1; detected under cloud-init):
#                          installs into /root/launchroom unless --dir says
#                          otherwise, doesn't print the setup link into the
#                          boot log, and leaves a message for the next login
#   --skip-port-check      install even though 80/443 are taken (the dashboard is
#                          then only reachable on 127.0.0.1:8000)
#   --side-by-side         install beside another platform whose proxy holds 80
#                          and 443 (Dokploy, Coolify, CapRover, Easypanel; D141):
#                          launchroom's web server waits on 127.0.0.1:18080 and
#                          :18443, you open the dashboard through an SSH tunnel,
#                          and you switch on the server page once you stopped the
#                          old proxy. Needs --domain: certificates come through
#                          your DNS provider until the switch. Asked when the
#                          installer finds a known platform's proxy on 80/443.
#   --allow-unsigned       accept a downloaded bundle without a cosign signature
#                          (development builds only; a signature that is present
#                          but does not verify is always refused)
#   --restore              disaster recovery from a control-plane backup (docs/14 §5.2);
#                          secrets from LR_RESTORE_* / LR_RECOVERY_PASSPHRASE or prompts
#   --recovery-kit FILE    recovery kit for --restore (implies --restore)
#   --restore-allow-http   accept a plain-http backup endpoint for --restore (LAN
#                          or test S3 only; implies --restore)
#   --move TOKEN           move launchroom here from another server (docs/14 §13.4):
#                          the one-time token from Settings → Move launchroom there.
#                          Continue an interrupted move with ./launchroom move continue
#                          in the install folder (or run the same command again).
#   --move-url URL         reach the old dashboard at this address instead of the
#                          one in the token (for example over a private network)
#   --move-continue        continue the move in --dir from wherever it stopped (what
#                          `./launchroom move continue` runs; the token and the
#                          options come from the move's state there)
#   --verbose              plain output with what happens inside each step
#                          (container names, keys, the private network) and the
#                          full output of the commands it runs (also LR_VERBOSE=1)
#   -h, --help
#
# In a terminal the installer shows its steps with a progress bar and, under
# the running step, the last line of the command it runs. Elsewhere (CI,
# cloud-init, a pipe) it prints one plain line per step and message. The
# commands' output goes to install.log in the install folder; on an error the
# installer shows its last lines. NO_COLOR=1 turns colours off.
#
# Environment overrides for image pins (testing / mirrors): LR_DASHBOARD_IMAGE,
# LR_DAEMON_IMAGE, LR_CADDY_IMAGE, LR_POSTGRES_IMAGE, LR_VALKEY_IMAGE, LR_ZOT_IMAGE.
#
# Re-running is safe: .env (secrets) and data/ are kept, compose.yml (with
# daemon-compose.yml), the helper script and image pins are replaced, the
# stack is brought up to date, and the local launchroomd is only enrolled if
# it is not already. On an existing install the update runs through
# launchroomd's update supervisor (docs/11 §4.4): it backs up the managed
# files and the database first and goes back to them if anything fails.
#
# Nothing is written outside the install folder, with five exceptions the
# installer asks about first (or that a flag allows), and on a first boot
# /etc/profile.d/launchroom-setup.sh, the message at login, which goes away
# when the setup link is created:
#   - Docker itself, when it is missing (Docker's official script).
#   - /etc/sysctl.d/60-launchroom-inotify.conf, when the kernel's inotify limits
#     are below what launchroom needs (fs.inotify.max_user_watches >= 65536,
#     fs.inotify.max_user_instances >= 256). It raises them to 524288 and 512,
#     never lowers a value, and needs root. Undo: delete the file and reboot.
#   - /etc/sysctl.d/60-launchroom-network.conf: kept connections keep their
#     sending window after a pause (net.ipv4.tcp_slow_start_after_idle = 0) and
#     HTTP/3 gets UDP buffers of up to 7.5 MB (net.core.rmem_max, wmem_max;
#     never lowered), so sites load faster for visitors far away. Undo: delete
#     the file and reboot.
#   - /etc/apparmor.d/launchroom-buildkit, when AppArmor restricts unprivileged
#     user namespaces (kernel.apparmor_restrict_unprivileged_userns=1, Ubuntu
#     23.10 and later): a profile that lets only launchroom's build container
#     create the user namespace rootless BuildKit needs; the restriction stays
#     on for everything else. Needs root. Undo: apparmor_parser -R the file,
#     then delete it.
#   - /swapfile-launchroom, when the server has less than 4 GB of memory and no
#     swap: a 2 GB swap file (mode 600) with its line in /etc/fstab, and
#     /etc/sysctl.d/60-launchroom-swap.conf with vm.swappiness = 10. Needs
#     root. Undo: swapoff /swapfile-launchroom && rm /swapfile-launchroom,
#     then delete its /etc/fstab line and the sysctl file.
#   - Basic hardening on a new install on Debian or Ubuntu (one question:
#     Enter turns on both, c chooses each, n skips; measures already on are
#     not asked about): the unattended-upgrades package with
#     /etc/apt/apt.conf.d/52launchroom-security-updates (security updates
#     only, daily, no automatic restart), and the fail2ban package with
#     /etc/fail2ban/jail.d/launchroom-sshd.local (the SSH jail). They stay
#     after an uninstall. Undo: delete the file (and restart fail2ban);
#     apt-get remove removes the packages too.
# Outside it, launchroom only creates Docker objects (containers, networks,
# images, volumes) labelled launchroom.managed=true.
set -eu

# Release list for --unstable (newest first, pre-releases included, no drafts).
RELEASES_API="${LAUNCHROOM_RELEASES_API:-https://api.github.com/repos/vantezzen/launchroom/releases?per_page=20}"
# UID of the dashboard image's runtime user (owns data/keys).
DASHBOARD_UID=1000

DIR="${LAUNCHROOM_DIR:-./launchroom}"
DOMAIN=""
VERSION="latest"
BUNDLE=""
DETECT_IP=1
NO_HIBERNATION=0
PORT_CHECK=1
# Side-by-side install (D141): 1 = another platform's proxy keeps 80/443 and
# launchroom's edge waits on loopback; PLATFORM names it for the switch steps.
SIDE_BY_SIDE=0
PLATFORM=""
PLATFORM_NAME=""
ALLOW_UNSIGNED=0
RESTORE=0
RESTORE_HTTP=0
KIT=""
MOVE=0
MOVE_URL=""
MOVE_CONTINUE=0
UNSTABLE=0
VERBOSE="${LR_VERBOSE:-0}"
# The options as given, for the command printed when root is missing.
ARGS=""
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
# Basic hardening (D164): "" = ask on a new install, none = never, or the
# measures to turn on without asking ("updates fail2ban"); --harden or LR_HARDEN.
HARDEN=""
# Run by cloud-init on the first boot (detected; --first-boot forces it).
FIRST_BOOT="${LR_FIRST_BOOT:-0}"

# Test seams (deploy/test/install-sh-test.sh): the terminal prompts are read
# from, and a folder standing in for / (for /proc/sys, /proc/meminfo,
# /sys/module, /etc/sysctl.d, /etc/apparmor.d, /etc/fstab, the swap file,
# /etc/os-release, /run/systemd and the hardening files).
TTY="${LR_TEST_TTY:-/dev/tty}"
HOST_ROOT="${LR_TEST_ROOT:-}"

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
#include lib/install/args.sh
#include lib/install/checks.sh
#include lib/install/side-by-side.sh
#include lib/install/existing.sh
#include lib/install/bundle.sh
#include lib/install/folder.sh
#include lib/install/stack.sh
#include lib/install/enroll.sh
#include lib/install/restore.sh
#include lib/install/move.sh
#include lib/install/update.sh
#include lib/install/first-boot.sh
#include lib/install/finish.sh

# plan_steps [TITLE…]: the steps after the current one, TITLEs first (an
# update through launchroomd's supervisor has 3, a move 6, a restore 7;
# "Basic hardening" joins them when hardening_check found work).
plan_steps() {
	if [ "$MOVE" = 1 ]; then
		ui_plan "$@" "Downloading launchroom" "Preparing the install folder" \
			"Starting the database" "Moving launchroom here" "Connecting this server"
	elif [ "$RESTORE" = 1 ]; then
		ui_plan "$@" "Downloading launchroom" "Preparing the install folder" \
			"Starting the database" "Restoring from your backup" "Starting launchroom" "Connecting this server"
	elif [ "${LR_BUNDLE_VERIFIED:-}" != 1 ] && [ "${LR_INSTALL_SUPERVISED:-}" != 1 ] && is_update; then
		ui_plan "$@" "Downloading launchroom" "Updating launchroom"
	else
		ui_plan "$@" "Downloading launchroom" "Preparing the install folder" \
			"Starting launchroom" "Connecting this server"
	fi
}

main() {
	parse_args "$@"
	first_boot_init
	umask 077
	ui_init "launchroom installer"
	check_root
	ui_start
	first_boot_started
	plan_steps "Checking this server"
	step "Checking this server"
	check_prerequisites
	check_existing_server
	check_inotify
	check_network
	check_buildkit_apparmor
	check_swap
	if is_update; then hardening_check 0; else hardening_check 1; fi
	[ -z "$HARDEN_TODO" ] || plan_steps "Basic hardening"
	check_host_health "$DIR"
	dir_shown="${DIR%/}"
	mkdir -p "$DIR"
	DIR="$(cd "$DIR" && pwd)"
	ui_log_to "$DIR/install.log" "$dir_shown/install.log"
	[ "$MOVE" = 0 ] || check_move_target
	step_done "Checked this server"
	if [ -n "$HARDEN_TODO" ]; then
		step "Basic hardening"
		harden_step
	fi
	step "Downloading launchroom"
	fetch_bundle
	[ "$MOVE" = 0 ] || move_record
	if supervised_update; then
		rm -rf "$DIR/.tmp"
		finish
		ui_end
		return 0
	fi
	# An older launchroomd couldn't take the update: the installer goes on by itself.
	[ "$((UI_STEPS - UI_STEP))" != 1 ] || ui_plan "Preparing the install folder" "Starting launchroom" "Connecting this server"
	step "Preparing the install folder"
	prepare_folder
	step_done "Prepared the install folder"
	if [ "$MOVE" = 1 ]; then
		step "Starting the database"
		start_databases
		step_done "Started the database"
		step "Moving launchroom here"
		move_control_plane
	elif [ "$RESTORE" = 1 ]; then
		step "Starting the database"
		start_databases
		step_done "Started the database"
		step "Restoring from your backup"
		restore_control_plane
		step_done "Restored from your backup"
		step "Starting launchroom (2 to 5 minutes)"
		start_stack
		step_done "Started launchroom"
		step "Connecting this server"
		enroll_local_daemon
		step_done "Connected this server"
	else
		step "Starting launchroom (2 to 5 minutes the first time)"
		start_databases
		start_stack
		step_done "Started launchroom"
		step "Connecting this server"
		enroll_local_daemon
		step_done "Connected this server"
	fi
	rm -rf "$DIR/.tmp"
	# Handed over by this installer (supervised_update): the installer on
	# the host prints the summary once the supervisor is done (a second
	# setup link here would already be replaced by then).
	[ "${LR_INSTALL_SUPERVISED:-}" = 1 ] || finish
	ui_finish
	ui_end
}

main "$@"
