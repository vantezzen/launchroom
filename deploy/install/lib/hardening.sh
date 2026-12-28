# Basic hardening (docs/11 §2.1f, D164): automatic security updates
# (unattended-upgrades, security fixes only, never an automatic restart) and
# fail2ban for SSH, on Debian and Ubuntu with systemd. A measure already in
# place is left alone and never asked about again. Not offered: SSH key-only
# login and a host firewall (both lock people out too easily).
#
# hardening_check runs inside "Checking this server" and decides what the
# "Basic hardening" step does (HARDEN_TODO); the step only shows when there
# is something to ask or turn on. Unsupported systems, measures already on
# and runs without a terminal get one line under "Checking this server".
#
# Without a terminal and without --harden nothing changes: installing
# packages and changing how the server updates itself is a change outside
# the install folder, and the installer asks before those (cloud-init and
# CI pass --harden). A re-run (an update) never asks; --harden still works.
#
# Undo, documented and printed on uninstall (both stay, like the inotify file):
#   rm /etc/apt/apt.conf.d/52launchroom-security-updates
#   rm /etc/fail2ban/jail.d/launchroom-sshd.local && systemctl restart fail2ban
#   (apt-get remove fail2ban / unattended-upgrades removes the packages too)
#
# Expects HARDEN ("" = ask, none, or "updates fail2ban" or one of them) and
# HOST_ROOT (test seam) from the including script.
HARDEN_UPDATES_FILE=/etc/apt/apt.conf.d/52launchroom-security-updates
HARDEN_JAIL_FILE=/etc/fail2ban/jail.d/launchroom-sshd.local
HARDEN_DOCS=https://launchroom.vantezzen.io/docs/servers/basic-hardening
HARDEN_TODO=""
HARDEN_ASK=0

# harden_option VALUE: --harden[=VALUE] or LR_HARDEN. 1/all: both measures,
# 0/none: neither (and no question), else a comma-separated list.
harden_option() {
	case "$1" in
	1 | all | yes | on) HARDEN="updates fail2ban" ;;
	0 | none | no | off) HARDEN=none ;;
	*)
		HARDEN=""
		for _ho_m in $(printf '%s' "$1" | tr ',' ' '); do
			case "$_ho_m" in
			updates | fail2ban) HARDEN="$HARDEN $_ho_m" ;;
			*) die "--harden takes updates, fail2ban or both (--harden=updates,fail2ban), not \"$_ho_m\"" ;;
			esac
		done
		HARDEN="${HARDEN# }"
		[ -n "$HARDEN" ] || die "--harden= needs updates, fail2ban or both (--harden=updates,fail2ban)"
		;;
	esac
}

# harden_os_field KEY: a value of /etc/os-release, without quotes.
harden_os_field() {
	sed -n "s/^$1=//p" "$HOST_ROOT/etc/os-release" 2>/dev/null | head -n 1 | tr -d "\"'"
}

# harden_updates_on: unattended-upgrades is installed and apt runs it daily.
harden_updates_on() {
	[ -x "$HOST_ROOT/usr/bin/unattended-upgrade" ] || return 1
	apt-config dump 2>/dev/null | grep -Eq '^APT::Periodic::Unattended-Upgrade "[1-9]'
}

# harden_fail2ban_on: fail2ban runs with its SSH jail.
harden_fail2ban_on() {
	command -v fail2ban-client >/dev/null 2>&1 || return 1
	fail2ban-client status sshd >/dev/null 2>&1
}

# harden_supported: Debian or Ubuntu with systemd and apt.
harden_supported() {
	case "$(harden_os_field ID)" in debian | ubuntu) ;; *) return 1 ;; esac
	[ -d "$HOST_ROOT/run/systemd/system" ] && command -v apt-get >/dev/null 2>&1
}

# harden_missing: prints the measures that are off, on a system that has them.
harden_missing() {
	harden_supported || return 0
	harden_updates_on || printf 'updates '
	harden_fail2ban_on || printf 'fail2ban '
}

# hardening_check FRESH: FRESH=1 on a new install (the only run that asks).
hardening_check() {
	HARDEN_TODO="" HARDEN_ASK=0
	[ "${LR_BUNDLE_VERIFIED:-}" != 1 ] && [ "${LR_INSTALL_SUPERVISED:-}" != 1 ] || return 0
	[ "$HARDEN" != none ] || return 0
	[ "$1" = 1 ] || [ -n "$HARDEN" ] || return 0
	_hc_id="$(harden_os_field ID)"
	case "$_hc_id" in
	debian | ubuntu) ;;
	*)
		_hc_name="$(harden_os_field PRETTY_NAME)"
		say "skipped basic hardening: it is offered on Debian and Ubuntu, and this server runs ${_hc_name:-${_hc_id:-another system}}."
		return 0
		;;
	esac
	if ! harden_supported; then
		say "skipped basic hardening: it needs systemd and apt, which this server doesn't run."
		return 0
	fi
	if [ "$(id -u)" != 0 ]; then
		say "skipped basic hardening: it needs root. To add it later, see $HARDEN_DOCS"
		return 0
	fi
	_hc_missing="$(harden_missing)"
	_hc_missing="${_hc_missing% }"
	if [ -z "$_hc_missing" ]; then
		say "basic hardening is already on: automatic security updates and fail2ban."
		return 0
	fi
	if [ -n "$HARDEN" ]; then
		for _hc_m in $_hc_missing; do
			case " $HARDEN " in *" $_hc_m "*) HARDEN_TODO="$HARDEN_TODO $_hc_m" ;; esac
		done
		HARDEN_TODO="${HARDEN_TODO# }"
		[ -n "$HARDEN_TODO" ] || say "basic hardening: what --harden names is already on."
		return 0
	fi
	if ! has_tty; then
		say "basic hardening isn't set up (automatic security updates, fail2ban for SSH). Run this again with --harden to add it, or see $HARDEN_DOCS"
		return 0
	fi
	HARDEN_TODO="$_hc_missing" HARDEN_ASK=1
}

# harden_name MEASURE / harden_what MEASURE: its name, and one line about it.
harden_name() {
	case "$1" in
	updates) printf 'automatic security updates' ;;
	fail2ban) printf 'fail2ban for SSH' ;;
	esac
}
harden_what() {
	case "$1" in
	updates) printf 'Automatic security updates install security fixes every day and never restart the server.' ;;
	fail2ban) printf 'fail2ban blocks addresses that keep failing to log in over SSH.' ;;
	esac
}

# harden_step: the "Basic hardening" step (only when HARDEN_TODO is set).
harden_step() {
	_hs_want="$HARDEN_TODO"
	if [ "$HARDEN_ASK" = 1 ]; then
		_hs_want=""
		case " $HARDEN_TODO " in *" updates "*) ;; *) say "automatic security updates are already on." ;; esac
		case " $HARDEN_TODO " in *" fail2ban "*) ;; *) say "fail2ban is already on." ;; esac
		for _hs_m in $HARDEN_TODO; do say "$(harden_what "$_hs_m")"; done
		if [ "$HARDEN_TODO" = "updates fail2ban" ]; then
			ask_choice "Turn on both? Press c to choose each."
			case "$UI_CHOICE" in
			yes) _hs_want="$HARDEN_TODO" ;;
			choose)
				for _hs_m in $HARDEN_TODO; do
					! ask "Turn on $(harden_name "$_hs_m")?" || _hs_want="$_hs_want $_hs_m"
				done
				;;
			esac
		elif ask "Turn on $(harden_name "$HARDEN_TODO")?"; then
			_hs_want="$HARDEN_TODO"
		fi
	fi
	if [ -z "${_hs_want# }" ]; then
		say "skipped basic hardening. To add it later, see $HARDEN_DOCS"
		step_skipped
		return 0
	fi
	_hs_done="" HARDEN_APT_UPDATED=0
	for _hs_m in $_hs_want; do
		case "$_hs_m" in
		updates) ! harden_updates || _hs_done="automatic security updates" ;;
		fail2ban) ! harden_fail2ban || _hs_done="${_hs_done:+$_hs_done and }fail2ban" ;;
		esac
	done
	if [ -n "$_hs_done" ]; then
		step_done "Turned on $_hs_done"
	else
		step_done "Basic hardening not set up"
	fi
}

# Expects lib/apt.sh.
# harden_apt PACKAGE…: installs packages without questions (apt-get update
# once per run first: a fresh server's package lists may be old or empty).
harden_apt() {
	if [ "$HARDEN_APT_UPDATED" = 0 ]; then
		apt_wait
		detail "apt-get update"
		run env DEBIAN_FRONTEND=noninteractive apt-get update || return 1
		HARDEN_APT_UPDATED=1
	fi
	detail "apt-get install $*"
	run env DEBIAN_FRONTEND=noninteractive apt-get -o DPkg::Lock::Timeout="$APT_LOCK_SECONDS" install -y "$@"
}

# harden_updates: unattended-upgrades with launchroom's settings file, which
# comes after Debian's and Ubuntu's own (50unattended-upgrades) and replaces
# their origins with the distribution's security archive only.
harden_updates() {
	harden_apt unattended-upgrades || {
		warn "could not install unattended-upgrades (the log has apt's output); automatic security updates stay off."
		return 1
	}
	_hu_file="$HOST_ROOT$HARDEN_UPDATES_FILE"
	# shellcheck disable=SC2016 # ${distro_codename} is unattended-upgrades' own variable
	(umask 022 && mkdir -p "${_hu_file%/*}" && {
		printf '// Written by the launchroom installer: security updates only, every day, no automatic restart.\n'
		printf '// Undo: delete this file (apt-get remove unattended-upgrades removes the package too).\n'
		printf '// %s\n' "$HARDEN_DOCS"
		printf 'APT::Periodic::Update-Package-Lists "1";\n'
		printf 'APT::Periodic::Unattended-Upgrade "1";\n'
		printf '#clear Unattended-Upgrade::Allowed-Origins;\n'
		printf '#clear Unattended-Upgrade::Origins-Pattern;\n'
		printf 'Unattended-Upgrade::Origins-Pattern {\n'
		printf '        "origin=Debian,codename=${distro_codename}-security,label=Debian-Security";\n'
		printf '        "origin=Debian,codename=${distro_codename},label=Debian-Security";\n'
		printf '        "origin=Ubuntu,archive=${distro_codename}-security";\n'
		printf '        "origin=UbuntuESM,archive=${distro_codename}-infra-security";\n'
		printf '        "origin=UbuntuESMApps,archive=${distro_codename}-apps-security";\n'
		printf '};\n'
		printf 'Unattended-Upgrade::Automatic-Reboot "false";\n'
	} >"$_hu_file") || {
		warn "could not write $HARDEN_UPDATES_FILE; automatic security updates stay off."
		return 1
	}
	harden_updates_on || {
		warn "unattended-upgrades is installed, but apt doesn't run it yet (the log has the details)."
		return 1
	}
	say_plain "turned on automatic security updates (security fixes only, no automatic restart)."
}

# harden_fail2ban: the SSH jail file first, so the package starts with it.
# The systemd backend reads sshd's log from the journal: Debian 12 and
# later have no /var/log/auth.log, where fail2ban looks by default.
harden_fail2ban() {
	_hf_file="$HOST_ROOT$HARDEN_JAIL_FILE"
	(umask 022 && mkdir -p "${_hf_file%/*}" && {
		printf '# Written by the launchroom installer: bans addresses that keep failing SSH logins.\n'
		printf '# Undo: delete this file and run systemctl restart fail2ban (or apt-get remove fail2ban).\n'
		printf '# %s\n' "$HARDEN_DOCS"
		printf '[sshd]\n'
		printf 'enabled = true\n'
		printf 'backend = systemd\n'
	} >"$_hf_file") || {
		warn "could not write $HARDEN_JAIL_FILE; fail2ban stays off."
		return 1
	}
	harden_apt fail2ban python3-systemd || {
		warn "could not install fail2ban (the log has apt's output); it stays off."
		return 1
	}
	run systemctl enable fail2ban || :
	run systemctl restart fail2ban || :
	# fail2ban takes a few seconds to open its socket.
	_hf_n=0
	until harden_fail2ban_on; do
		_hf_n=$((_hf_n + 1))
		if [ "$_hf_n" -ge 15 ]; then
			warn "fail2ban is installed but its SSH jail didn't start (the log has the details). Check it with: ${SUDO}fail2ban-client status sshd"
			return 1
		fi
		sleep 1
	done
	say_plain "turned on fail2ban for SSH."
}

# hardening_undo_lines: the undo commands for what this server has, for the
# last screen and the uninstall notes.
hardening_undo_lines() {
	[ ! -f "$HOST_ROOT$HARDEN_UPDATES_FILE" ] || printf 'automatic security updates: %srm %s\n' "$SUDO" "$HARDEN_UPDATES_FILE"
	[ ! -f "$HOST_ROOT$HARDEN_JAIL_FILE" ] || printf 'fail2ban: %srm %s && %ssystemctl restart fail2ban\n' "$SUDO" "$HARDEN_JAIL_FILE" "$SUDO"
}
