# install.sh's last screen (docs/11 §2.1, step 8): the dashboard address,
# the one-time setup link, where the keys are and the helper. Everything it
# asks the dashboard comes first, while the last step still shows as
# running; then the progress view ends and the summary follows. The setup
# link is the only secret the installer prints, and it is never logged: on a
# first boot, whose output is a log, it isn't printed (lib/install/first-boot.sh).

finish() {
	url="$(dashboard_address)"
	helper="$SUDO$DIR/launchroom"
	if token="$(artisan launchroom:setup-token --plain 2>/dev/null)"; then has_token=1; else has_token=0; fi
	if [ "$FIRST_BOOT" = 1 ] && [ "$has_token" = 1 ]; then
		finish_first_boot "$url"
		return
	fi
	first_boot_clear
	if [ "$SIDE_BY_SIDE" = 1 ]; then
		finish_side_by_side
		return
	fi
	if [ "$MOVE" = 1 ]; then
		host="$(printf '%s' "$url" | sed -e 's#^[a-z]*://##' -e 's#[:/].*##')"
		ip="$(detect_public_ip 2>/dev/null || true)"
	fi
	ui_finish
	ui_heading "launchroom is running at $url"
	ui_blank
	if [ "$has_token" = 1 ]; then
		ui_text "Create your account with this link. It works once, for 60 minutes:"
		ui_blank
		ui_link "$url/setup?token=$token"
		ui_blank
		ui_hint "If the page shows a certificate warning, wait a minute and reload."
		ui_command "Link expired? Run:" "$helper setup-token"
	else
		ui_text "Setup is already complete: sign in at $url"
	fi
	if [ "$RESTORE" = 1 ]; then
		ui_text "Restored from a backup: sign in as an instance owner and follow the recovery checklist ($url/recovery) to replace the old server and restore your data."
	fi
	if [ "$MOVE" = 1 ]; then
		ui_text "launchroom moved here. Point $host${ip:+ (A/AAAA) to $ip} if it isn't yet, then sign in and open the checklist ($url/settings/move): DNS, images, the old server."
		# A domain only reaches this server once its record changed (an IP or sslip.io address works now).
		case "$host" in
		*.sslip.io) ;;
		*[!0-9.:]*)
			if [ -n "$ip" ]; then
				ui_text "Until $host points here, reach this dashboard through an SSH tunnel from your computer:"
				ui_link "ssh -L 8000:127.0.0.1:8000 root@$ip   then open http://localhost:8000"
			fi
			;;
		esac
	fi
	ui_blank
	ui_text "The keys that decrypt your secrets are in $DIR/.env and $DIR/data/keys/."
	ui_hint "Get started in the dashboard sets up an off-server backup that covers them."
	ui_blank
	ui_command "Manage this install:" "$helper status | doctor | logs | update | backup | uninstall"
}

# finish_side_by_side: the last screen of a side-by-side install (D141): the
# dashboard is reached through an SSH tunnel to its loopback port until the
# switch, then at its own address.
finish_side_by_side() {
	ip="$(env_get LR_PUBLIC_IPS | cut -d, -f1)"
	[ -n "$ip" ] || [ "$DETECT_IP" != 1 ] || ip="$(detect_public_ip 2>/dev/null || true)"
	[ -n "$ip" ] || ip="<this server's address>"
	user="${SUDO_USER:-root}"
	other="${PLATFORM_NAME:-the other platform}"
	port="$(env_get LR_DASHBOARD_PORT)"
	port="${port:-8000}"
	ui_finish
	ui_heading "launchroom runs beside $other"
	ui_text "Until you switch, its web server waits on this server's loopback and $other keeps serving ports 80 and 443."
	ui_blank
	ui_text "Open the dashboard through an SSH tunnel. On your computer, run:"
	ui_blank
	ui_link "ssh -L 8000:127.0.0.1:$port $user@$ip"
	ui_blank
	if [ "$has_token" = 1 ]; then
		ui_text "Keep it open, then create your account with this link. It works once, for 60 minutes:"
		ui_blank
		ui_link "http://localhost:8000/setup?token=$token"
		ui_blank
		ui_command "Link expired? Run:" "$helper setup-token"
	else
		ui_text "Keep it open, then sign in at http://localhost:8000"
	fi
	ui_blank
	ui_text "Get started asks for your DNS provider: launchroom gets certificates through it while $other holds ports 80 and 443. Once your apps run in launchroom, the server page shows how to stop $other's proxy and switch. After the switch the dashboard is at $url."
	ui_blank
	ui_text "The keys that decrypt your secrets are in $DIR/.env and $DIR/data/keys/."
	ui_blank
	ui_command "Manage this install:" "$helper status | doctor | logs | update | backup | uninstall"
}
