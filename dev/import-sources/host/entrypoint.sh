#!/bin/sh
# Entrypoint of an import-source "old VPS" (dev only): start the nested dockerd
# and, with SRC_SSHD=1 (Coolify), an sshd for Coolify's own host connection.
#
# sshd listens only on the nested Docker bridge address (docker0), which is
# what host.docker.internal resolves to inside the nested containers. Root
# login by key only; the keys come from /data/coolify/ssh/keys/*.pub (written
# by coolify/install.sh).
set -eu

log() { printf '[%s] %s\n' "$(hostname)" "$*"; }

dockerd_pid=""
sshd_pid=""
shutdown() {
	log "shutting down"
	[ -n "$sshd_pid" ] && kill -TERM "$sshd_pid" 2>/dev/null || true
	[ -n "$dockerd_pid" ] && kill -TERM "$dockerd_pid" 2>/dev/null || true
	[ -n "$dockerd_pid" ] && wait "$dockerd_pid" 2>/dev/null || true
	exit 0
}
trap shutdown TERM INT

# Docker Hub images through Google's public mirror first (Docker Hub's
# anonymous pull limit is easy to hit when both platforms install and deploy).
# Coolify pulls every image by tag before it starts it; dockerd falls back to
# Docker Hub when the mirror does not have an image.
dockerd-entrypoint.sh dockerd --host=unix:///var/run/docker.sock --registry-mirror=https://mirror.gcr.io &
dockerd_pid=$!

i=0
until docker info >/dev/null 2>&1; do
	kill -0 "$dockerd_pid" 2>/dev/null || { log "dockerd exited during startup"; exit 1; }
	i=$((i + 1))
	[ "$i" -lt 90 ] || { log "dockerd not ready after 90s"; exit 1; }
	sleep 1
done
log "nested dockerd is ready ($(docker version --format '{{.Server.Version}}'))"

if [ "${SRC_SSHD:-0}" = 1 ]; then
	bridge="$(ip -o -4 addr show docker0 | awk '{print $4}' | cut -d/ -f1)"
	ssh-keygen -A >/dev/null
	mkdir -p /root/.ssh /data/coolify/ssh/keys
	chmod 700 /root/.ssh
	cat /data/coolify/ssh/keys/*.pub > /root/.ssh/authorized_keys 2>/dev/null || : > /root/.ssh/authorized_keys
	chmod 600 /root/.ssh/authorized_keys
	# Alpine locks root without a password; key login needs an unlocked account.
	sed -i 's/^root:!:/root:*:/' /etc/shadow
	/usr/sbin/sshd -D -e -o ListenAddress="$bridge" -o PermitRootLogin=prohibit-password \
		-o PasswordAuthentication=no -o AuthorizedKeysFile=/root/.ssh/authorized_keys &
	sshd_pid=$!
	log "sshd for Coolify on $bridge:22"
fi

while kill -0 "$dockerd_pid" 2>/dev/null; do
	sleep 5
done
log "dockerd exited; stopping"
shutdown
