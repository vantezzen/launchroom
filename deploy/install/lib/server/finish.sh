# server.sh's last screen: connected, where the files are and how to undo
# what the installer changed outside its folder.

finish() {
	ui_finish
	ui_heading "this server is connected. It shows up in the dashboard under Servers."
	if [ "$OS" = Darwin ]; then
		ui_blank
		macos_notes
	fi
	ui_blank
	ui_text "Files: $DIR. To uninstall, remove the server in the dashboard first, then run:"
	ui_link "(cd $DIR && ${SUDO}docker compose down && ${SUDO}docker compose run --rm launchroomd firewall remove)"
	ui_text "Then remove the containers launchroom started (${SUDO}docker ps -aq --filter label=launchroom.managed=true) and delete the folder."
	if [ -f "$HOST_ROOT$INOTIFY_FILE" ]; then
		ui_hint "the raised inotify limits stay after an uninstall; to undo them, delete $INOTIFY_FILE and reboot."
	fi
	if [ -f "$HOST_ROOT$NETWORK_FILE" ]; then
		ui_hint "the network settings stay after an uninstall; to undo them, delete $NETWORK_FILE and reboot."
	fi
	if [ -f "$HOST_ROOT$APPARMOR_PROFILE" ]; then
		ui_hint "the AppArmor profile $APPARMOR_PROFILE stays after an uninstall (it applies to nothing else); to remove it: apparmor_parser -R $APPARMOR_PROFILE && rm $APPARMOR_PROFILE"
	fi
	if [ -n "$(hardening_undo_lines)" ]; then
		ui_hint "basic hardening stays after an uninstall. To undo it:"
		hardening_undo_lines | while IFS= read -r _f_line; do ui_link "$_f_line"; done
	fi
	if [ -f "$HOST_ROOT$SWAP_FILE" ]; then
		ui_hint "the swap file $SWAP_FILE stays after an uninstall; to remove it: swapoff $SWAP_FILE && rm $SWAP_FILE, then delete its line in /etc/fstab and $SWAP_SYSCTL"
	fi
	ui_end
}
