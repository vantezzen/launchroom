# apt on a fresh server (docs/11 §2.1g): its own daily jobs often run right
# after the first boot and hold apt's locks, and apt-get then fails at once.
APT_LOCK_SECONDS=600

# apt_wait: waits (up to 10 minutes) while the system's own apt jobs run.
apt_wait() {
	command -v systemctl >/dev/null 2>&1 || return 0
	_aw_n=0
	while [ "$_aw_n" -lt $((APT_LOCK_SECONDS / 5)) ]; do
		case "$(systemctl is-active apt-daily.service apt-daily-upgrade.service 2>/dev/null || :)" in
		*activating*) ;;
		*) return 0 ;;
		esac
		[ "$_aw_n" != 0 ] || say "waiting for this server's own package updates to finish"
		_aw_n=$((_aw_n + 1))
		sleep 5
	done
}
