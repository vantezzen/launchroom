#!/bin/sh
# The dev NFS server (D170, docs/11 §6): launchroom-dev-nfs-1, reachable for
# the fake servers as host "nfs", port 2049, folder "/". Run from the repo root:
#   sh dev/bin/dev-nfs.sh up       (make dev-nfs)
#   sh dev/bin/dev-nfs.sh stop     (make down-dev-extras; the files stay)
#   sh dev/bin/dev-nfs.sh delete   (make dev-nfs-delete; with its files)
# It never goes away under a server that has it mounted: that would leave
# processes nobody can kill in the kernel all containers share.
set -eu
cd "$(dirname "$0")/../.."
compose="sh dev/bin/compose.sh --profile nfs"
export COMPOSE_IGNORE_ORPHANS=true

exists() { [ -n "$(docker ps -aq --filter label=launchroom.dev=true --filter name='^launchroom-dev-nfs-1$')" ]; }

unused() {
	for name in $(docker ps --filter label=launchroom.dev=true --filter label=com.docker.compose.project=launchroom-dev --format '{{.Names}}' | grep -- '-server-[0-9]*-1$'); do
		if docker exec "$name" grep -q ' nfs4 ' /proc/mounts; then
			echo "$name still has a network storage mounted, so the NFS server stays. Stop the services on it first." >&2
			exit 1
		fi
	done
}

case "${1:-}" in
up)
	$compose build -q nfs
	# A running one stays: replacing it would take the share away.
	$compose up -d --no-recreate --wait --wait-timeout 60 nfs
	echo 'address "nfs", port 2049, folder "/"'
	;;
stop)
	exists || exit 0
	unused
	$compose stop nfs
	;;
delete)
	unused
	exists && $compose rm --stop --force nfs
	docker volume ls -q --filter label=launchroom.dev=true --filter name='^launchroom-dev_nfs-data$' | xargs -r docker volume rm
	;;
*) echo "usage: dev-nfs.sh up|stop|delete" >&2; exit 2 ;;
esac
