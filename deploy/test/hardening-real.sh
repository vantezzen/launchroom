#!/bin/sh
# Basic hardening on a real Debian or Ubuntu (docs/11 §2.1f, D164), part of
# `make test-install`: runs in a throwaway distribution container inside the
# e2e VPS, sources the installer's modules and takes the interactive path
# with Enter (both measures), with apt and the real packages. The container
# has no systemd, so /run/systemd/system is faked and systemctl is a shim
# that starts fail2ban's server directly (its systemd backend reads an empty
# journal). Then: the files, apt's settings, the origins unattended-upgrades
# would install from (security only), fail2ban's SSH jail, and a second
# check that finds both on and asks nothing.
set -eu

LIB="${1:-/opt/bundle/install/lib}"
fail() {
	printf 'FAIL: %s\n' "$*" >&2
	exit 1
}

mkdir -p /run/systemd/system /usr/local/bin
cat >/usr/local/bin/systemctl <<'SHIM'
#!/bin/sh
case "$*" in
"restart fail2ban")
	mkdir -p /run/fail2ban
	fail2ban-client stop >/dev/null 2>&1 || :
	fail2ban-client start
	;;
esac
exit 0
SHIM
chmod +x /usr/local/bin/systemctl

VERBOSE=0 HOST_ROOT="" HARDEN="" SUDO=""
TTY=/tmp/tty
printf '\n' >"$TTY"
# shellcheck source=deploy/install/lib/style.sh
. "$LIB/style.sh"
# shellcheck source=deploy/install/lib/ui.sh
. "$LIB/ui.sh"
# shellcheck source=deploy/install/lib/apt.sh
. "$LIB/apt.sh"
# shellcheck source=deploy/install/lib/hardening.sh
. "$LIB/hardening.sh"
step() { printf 'step: %s\n' "$*"; }
step_done() { printf 'done: %s\n' "$*"; }

hardening_check 1
[ "$HARDEN_TODO" = "updates fail2ban" ] || fail "expected both measures to do, got '$HARDEN_TODO'"
harden_step
grep -q 'Turn on both? Press c to choose each. \[Y/c/n\]' "$TTY" || fail "the question wasn't asked"

grep -q 'Automatic-Reboot "false"' "$HARDEN_UPDATES_FILE" || fail "no $HARDEN_UPDATES_FILE"
grep -q '^backend = systemd$' "$HARDEN_JAIL_FILE" || fail "no $HARDEN_JAIL_FILE"
apt-config dump | grep -q '^APT::Periodic::Unattended-Upgrade "1";' || fail "apt doesn't run unattended-upgrades daily"
apt-config dump | grep -q '^Unattended-Upgrade::Automatic-Reboot "false";' || fail "automatic restarts are on"
origins="$(unattended-upgrade --dry-run -d 2>&1 | sed -n 's/^Allowed origins are: //p')"
[ -n "$origins" ] || fail "unattended-upgrade printed no origins"
# One pattern per line ("origin=…,codename=…,label=…, origin=…").
printf '%s\n' "$origins" | sed 's/, /\n/g' | while IFS= read -r o; do
	case "$o" in *-security* | *Debian-Security*) ;; *) fail "unattended-upgrades would install from $o" ;; esac
done
fail2ban-client status sshd >/dev/null || fail "fail2ban's SSH jail doesn't run"

# Run again: both are on, nothing to ask.
hardening_check 1
[ -z "$HARDEN_TODO" ] || fail "a second check still wants '$HARDEN_TODO'"
printf 'hardening on %s: ok (%s)\n' "$(sed -n 's/^PRETTY_NAME=//p' /etc/os-release | tr -d '"')" "$origins"
