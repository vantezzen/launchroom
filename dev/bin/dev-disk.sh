#!/bin/sh
# Disks for the fake servers (D170, docs/11 §6): sparse files of 2 to 5 GB
# attached as loop disks, in the server's own data volume
# (launchroom-dev_server-N-data). Run from the repo root:
#   sh dev/bin/dev-disk.sh add server-1 3 blank     (make dev-disk)
#   sh dev/bin/dev-disk.sh detach|attach|delete server-1 N
#   sh dev/bin/dev-disk.sh list | delete-all        (every running fake server)
set -eu
cd "$(dirname "$0")/../.."
compose="sh dev/bin/compose.sh -f dev/compose.multi.yml"
export COMPOSE_IGNORE_ORPHANS=true

running() {
	docker ps --filter label=launchroom.dev=true --filter label=com.docker.compose.project=launchroom-dev \
		--format '{{.Label "com.docker.compose.service"}}' | grep '^server-[0-9]*$' | sort
}

disks() {
	server=$1
	shift
	docker exec "launchroom-dev-$server-1" launchroom-dev-disks "$@"
}

known() {
	case "$1" in server-[0-9]) ;; *) echo "SERVER is server-1, server-2 or server-3" >&2; exit 2 ;; esac
	running | grep -qx "$1" || { echo "$1 isn't running (make up, or make up-multi)" >&2; exit 1; }
}

# ready: the server runs with disks on, else it is recreated once.
ready() {
	known "$1"
	if ! grep -q '^LR_DEV_SYSTEM_IMAGE_DIGESTS=.*storage=' dev/.env; then
		echo "first: make storage-tools-image storage-tools-image-pin" >&2
		exit 1
	fi
	if ! grep -q '^LR_DEV_STORAGE_LOOP_DISKS=.' dev/.env; then
		{ grep -v '^LR_DEV_STORAGE_LOOP_DISKS=' dev/.env; echo "LR_DEV_STORAGE_LOOP_DISKS=/data/dev-disks"; } >dev/.env.tmp
		mv dev/.env.tmp dev/.env
	fi
	# shellcheck disable=SC2016 # expands inside the server
	docker exec "launchroom-dev-$1-1" sh -c '[ -n "${LR_STORAGE_LOOP_DISKS:-}" ] && case "$LR_SYSTEM_IMAGE_DIGESTS" in *storage=*) ;; *) false ;; esac' 2>/dev/null || {
		echo "restarting $1 with disks on"
		$compose build -q "$1"
		$compose up -d --no-deps --wait --wait-timeout 180 "$1"
	}
}

case "${1:-}" in
add) ready "$2"; disks "$2" add "$3" "$4" ;;
detach | attach | delete) known "$2"; disks "$2" "$1" "${3:-}" ;;
list | delete-all)
	for s in $(running); do
		docker exec "launchroom-dev-$s-1" sh -c 'command -v launchroom-dev-disks' >/dev/null 2>&1 || continue
		if [ "$1" = list ]; then disks "$s" list | sed "s/^/$s: /"; else disks "$s" delete all; fi
	done
	;;
*) echo "usage: dev-disk.sh add|detach|attach|delete SERVER ... | list | delete-all" >&2; exit 2 ;;
esac
