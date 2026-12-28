# install.sh on a server's first boot, run by cloud-init from the provider's
# user data (docs/11 §2.1g, D179). Nobody is watching: its output lands in
# /var/log/cloud-init-output.log and often on the serial console, which
# providers keep and show to others. So the setup link is never printed
# there, and a message at the next login says how far the install is and
# which command creates the link. The message holds no secret.
FIRST_BOOT_NOTICE=/etc/profile.d/launchroom-setup.sh
FIRST_BOOT_LOG=/var/log/cloud-init-output.log

# first_boot_init: detects cloud-init (its last stage runs the user data) and
# settles what an interactive shell would have given the installer.
first_boot_init() {
	if grep -q '/cloud-final\.service' "$HOST_ROOT/proc/self/cgroup" 2>/dev/null; then FIRST_BOOT=1; fi
	[ "$FIRST_BOOT" = 1 ] || return 0
	[ -n "${HOME:-}" ] || export HOME=/root
	# cloud-init's working directory is /.
	[ "$DIR" != ./launchroom ] || DIR=/root/launchroom
}

# first_boot_write: stdin becomes the login message. A profile.d file works on
# every distribution, on SSH and on the provider's console. It runs in a
# subshell, only in interactive shells, and never fails a login.
first_boot_write() {
	_fb_file="$HOST_ROOT$FIRST_BOOT_NOTICE"
	(umask 022 && mkdir -p "${_fb_file%/*}" && {
		printf '# Written by the launchroom installer. Removed once the setup link was created.\n'
		# shellcheck disable=SC2016 # expanded at login
		printf 'case $- in *i*) (\ns=""; [ "$(id -u)" = 0 ] || s="sudo "\n'
		cat
		printf ') || : ;; esac\n'
	} >"$_fb_file") || warn "could not write $FIRST_BOOT_NOTICE (the message at login)."
}

# first_boot_started: the message while the installer runs. When its process
# is gone (or the server restarted) without first_boot_ready, it stopped.
# grep, not tail: cloud-init prints the SSH host keys after the error.
first_boot_started() {
	[ "$FIRST_BOOT" = 1 ] && [ "$MOVE" = 0 ] && [ "$RESTORE" = 0 ] || return 0
	# By hand, the installer may print the link.
	_fb_args="$(printf '%s' "$ARGS" | sed 's/ --first-boot//g')"
	case "$ARGS " in *" --dir "*) ;; *) _fb_args="$_fb_args --dir $(shell_word "$DIR")" ;; esac
	first_boot_write <<EOT
if [ "\$(cat /proc/sys/kernel/random/boot_id 2>/dev/null)" = "$(cat /proc/sys/kernel/random/boot_id 2>/dev/null || :)" ] && [ -d /proc/$$ ]; then
	printf '\nlaunchroom is being installed. This takes a few minutes.\nWatch it:\n    %stail -f $FIRST_BOOT_LOG\nThen log in again to create your account.\n\n' "\$s"
else
	printf '\nThe launchroom install stopped before it was done.\nSee why:\n    %sgrep launchroom $FIRST_BOOT_LOG\nRun it again (this is safe):\n    curl -fsSL https://launchroom.vantezzen.io/install | %ssh -s --%s\n\n' "\$s" "\$s" $(shell_quote "$_fb_args")
fi
EOT
}

# first_boot_ready URL: the message once launchroom runs and waits for its owner.
first_boot_ready() {
	first_boot_write <<EOT
printf '\nlaunchroom is running at %s\nCreate your account: run this command and open the link it prints.\n    %s%s setup-token\n\n' $(shell_quote "$1") "\$s" $(shell_quote "$(shell_word "$DIR/launchroom")")
EOT
}

# first_boot_clear: an owner exists, or the setup link was shown.
first_boot_clear() { rm -f "$HOST_ROOT$FIRST_BOOT_NOTICE" 2>/dev/null || :; }

# finish_first_boot URL: the last lines in cloud-init's log, without the link.
finish_first_boot() {
	first_boot_ready "$1"
	ui_finish
	ui_heading "launchroom is running at $1"
	ui_text "The setup link isn't printed here, because this output is kept in a log."
	ui_command "Log in to this server and create it with:" "sudo $DIR/launchroom setup-token"
}
