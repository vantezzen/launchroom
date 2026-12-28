# User namespaces for BuildKit (docs/11 §2.1b, D58). Ubuntu 23.10 and later
# set kernel.apparmor_restrict_unprivileged_userns=1: rootless BuildKit can
# then not create its user namespace and builds fail. Instead of turning the
# restriction off for the whole machine, the installer loads one AppArmor
# profile, launchroom-buildkit: unconfined plus `userns,` (how Ubuntu's own
# per-application profiles grant it), attached to no program by path, so
# only a container started with apparmor=launchroom-buildkit uses it.
# launchroomd starts its build container (lr-system-buildkit) with it when
# the restriction is on, and dockerd-guard allows it for that container only.
# Expects ALLOW_BUILDKIT_USERNS and HOST_ROOT from the including script.
APPARMOR_PROFILE=/etc/apparmor.d/launchroom-buildkit
APPARMOR_RULES='abi <abi/4.0>,
include <tunables/global>
profile launchroom-buildkit flags=(unconfined) {
  userns,
}'

# apparmor_restricts / apparmor_missing: AppArmor restricts user namespaces
# here / and launchroom's profile isn't there yet.
apparmor_restricts() {
	[ "$(cat "$HOST_ROOT/proc/sys/kernel/apparmor_restrict_unprivileged_userns" 2>/dev/null || true)" = 1 ] &&
		[ "$(cat "$HOST_ROOT/sys/module/apparmor/parameters/enabled" 2>/dev/null || true)" = Y ]
}
apparmor_missing() {
	apparmor_restricts || return 1
	[ ! -f "$HOST_ROOT$APPARMOR_PROFILE" ] || [ "$(grep -v '^#' "$HOST_ROOT$APPARMOR_PROFILE")" != "$APPARMOR_RULES" ]
}

# check_buildkit_apparmor: when AppArmor restricts user namespaces, writes
# and loads the profile after asking (or with --allow-buildkit-userns),
# else prints the commands. Never during an update (LR_BUNDLE_VERIFIED=1).
check_buildkit_apparmor() {
	[ "${LR_BUNDLE_VERIFIED:-}" != 1 ] || return 0
	apparmor_restricts || return 0
	file="$HOST_ROOT$APPARMOR_PROFILE"
	if ! apparmor_missing; then
		# Already allowed: make sure it is loaded (a no-op when it is).
		[ "$(id -u)" != 0 ] || apparmor_parser -r -W "$file" >/dev/null 2>&1 ||
			warn "could not load $APPARMOR_PROFILE; run: apparmor_parser -r -W $APPARMOR_PROFILE"
		return 0
	fi
	why="This server restricts user namespaces (Ubuntu 23.10 and later), and builds need one"
	if [ "$(id -u)" != 0 ]; then
		apparmor_manual "sudo " "$why. Allow it for launchroom's build container only, as root:"
		return 0
	fi
	if [ "$ALLOW_BUILDKIT_USERNS" != 1 ]; then
		if ! has_tty; then
			apparmor_manual "" "$why. Allow it for launchroom's build container only with these commands, or run this again with --allow-buildkit-userns:"
			return 0
		fi
		if ! ask "$why. Allow it for launchroom's build container only (AppArmor profile $APPARMOR_PROFILE)?"; then
			apparmor_manual "" "Builds on this server will fail until launchroom's build container may create a user namespace. To allow it later:"
			return 0
		fi
	fi
	command -v apparmor_parser >/dev/null 2>&1 || { apparmor_manual "" "apparmor_parser is missing (install the apparmor package), then run:"; return 0; }
	(umask 022 && mkdir -p "${file%/*}" && {
		printf '# Written by the launchroom installer: lets launchroom'"'"'s build container\n'
		printf '# (lr-system-buildkit, started with apparmor=launchroom-buildkit) create\n'
		printf '# the user namespace rootless BuildKit needs. Attached to no program.\n'
		printf '# Undo: apparmor_parser -R %s, then delete this file.\n' "$APPARMOR_PROFILE"
		printf '%s\n' "$APPARMOR_RULES"
	} >"$file") || { warn "could not write $APPARMOR_PROFILE"; apparmor_manual "" "Allow it by hand:"; return 0; }
	if ! run apparmor_parser -r -W "$file"; then
		warn "apparmor_parser could not load $APPARMOR_PROFILE (its output is in $UI_LOG_SHOWN); builds on this server need it."
		return 0
	fi
	say "allowed user namespaces for launchroom's build container ($APPARMOR_PROFILE)"
}

# apparmor_manual SUDO MESSAGE: the warning and the exact commands.
apparmor_manual() {
	warn "$2"
	rules="$(printf '%s' "$APPARMOR_RULES" | awk '{ printf "%s\\n", $0 }')"
	code "$(printf "    printf '%s' | %stee %s >/dev/null && %sapparmor_parser -r -W %s" "$rules" "$1" "$APPARMOR_PROFILE" "$1" "$APPARMOR_PROFILE")"
}
