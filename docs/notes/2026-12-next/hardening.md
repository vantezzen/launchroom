# Installer hardening: owner decisions (2026-12-13)

- The installer offers **automatic security updates** (unattended-upgrades on Debian/Ubuntu: security updates only, no automatic reboot) and **fail2ban for SSH**. Not offered: SSH key-only login, a host firewall (ufw).
- **One step**, "Basic hardening", listing the measures: Enter accepts all, [c] choose each, [n] skip. Measures already in place aren't asked again. Flags for unattended installs (`--harden`, `--no-harden`, or per measure). Undo commands documented; uninstall leaves them and says so (like inotify).
- launchroomd reports the hardening status (security updates on, fail2ban on) and the **server page shows it** with a docs link.
- Built after the current integration pass (it changes the installer that INT is testing).
