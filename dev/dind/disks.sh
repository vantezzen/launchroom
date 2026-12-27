#!/bin/sh
# Loop disks of a fake server (dev only, D170). Called by dev/bin/dev-disk.sh
# inside the server; each disk is a sparse file /data/dev-disks/<server>/<n>.img.
#
#   launchroom-dev-disks start             attach the disks after a (re)start
#   launchroom-dev-disks watch             device nodes and /dev/disk/by-uuid, like udev
#   launchroom-dev-disks add SIZE_GB FS    a new disk (FS: blank, ext4, xfs, btrfs)
#   launchroom-dev-disks detach N          pull the disk (its file stays)
#   launchroom-dev-disks attach N          put it back
#   launchroom-dev-disks delete N|all      detach and delete
#   launchroom-dev-disks list
#
# Loop devices belong to the kernel all fake servers share, so a disk is found
# by its file, never by the number of its device.
set -eu

NAME="${LR_DEV_SERVER_NAME:-$(hostname)}"
case "$NAME" in server-[0-9]) ;; *) echo "unexpected server name $NAME" >&2; exit 2 ;; esac
DIR="/data/dev-disks/$NAME"
LINKS=/dev/disk/by-uuid

# loops: "loopN <n>" for each of this server's attached disks.
loops() {
	for f in /sys/block/loop*/loop/backing_file; do
		[ -r "$f" ] || continue
		file="$(cat "$f" 2>/dev/null)" || continue
		case "$file" in
			"$DIR"/*.img)
				n="${file##*/}"
				d="${f#/sys/block/}"
				echo "${d%%/*} ${n%.img}"
				;;
		esac
	done
}
loop_of() { loops | awk -v n="$1" '$2 == n { print $1; exit }'; }

node() {
	[ -b "/dev/$1" ] || mknod -m 0600 "/dev/$1" b 7 "${1#loop}" 2>/dev/null || true
}

links() {
	mkdir -p "$LINKS"
	want=""
	for d in $(loops | awk '{ print $1 }'); do
		node "$d"
		# -p reads the disk itself, never a cache.
		uuid="$(blkid -p -s UUID -o value "/dev/$d" 2>/dev/null || true)"
		[ -n "$uuid" ] || continue
		want="$want $uuid"
		[ "$(readlink "$LINKS/$uuid" 2>/dev/null)" = "../../$d" ] || ln -sfn "../../$d" "$LINKS/$uuid"
	done
	for l in "$LINKS"/*; do
		[ -L "$l" ] || continue
		case " $want " in *" ${l##*/} "*) ;; *) unlink "$l" ;; esac
	done
}

# stale: loop devices of this server's previous container. They outlive it,
# and show the file's path without the volume's mount point.
stale() {
	for f in /sys/block/loop*/loop/backing_file; do
		[ -r "$f" ] || continue
		case "$(cat "$f" 2>/dev/null)" in
			"/dev-disks/$NAME"/*.img) d="${f#/sys/block/}"; echo "${d%%/*}" ;;
		esac
	done
}

number() {
	case "$1" in '' | *[!0-9]*) echo "DISK is a number (make dev-disks)" >&2; exit 2 ;; esac
	[ -f "$DIR/$1.img" ] || { echo "$NAME has no disk $1" >&2; exit 1; }
}

attach() {
	[ -z "$(loop_of "$1")" ] || return 0
	i=0
	while [ "$i" -lt 256 ]; do # losetup -f finds a device, and its node may not exist here
		node "loop$i"
		if [ ! -e "/sys/block/loop$i/loop/backing_file" ] && losetup "/dev/loop$i" "$DIR/$1.img" 2>/dev/null; then
			[ ! -e "$DIR/$1.pulled" ] || unlink "$DIR/$1.pulled"
			links
			return 0
		fi
		i=$((i + 1))
	done
	echo "no free loop device" >&2
	exit 1
}

detach() {
	d="$(loop_of "$1")"
	[ -n "$d" ] || return 0
	node "$d"
	losetup -d "/dev/$d"
	links
	# While a container has it mounted, the kernel keeps it until the unmount.
	: >"$DIR/$1.pulled" # stays out after a restart
	[ -z "$(loop_of "$1")" ] || echo "disk $1 is still mounted: it goes when the last container on it stops"
}

# delete N: one image file, by its checked number.
delete() {
	number "$1"
	detach "$1"
	unlink "$DIR/$1.img"
	[ ! -e "$DIR/$1.pulled" ] || unlink "$DIR/$1.pulled"
}

case "${1:-}" in
start)
	for d in $(stale); do
		node "$d"
		losetup -d "/dev/$d" || true
	done
	for f in "$DIR"/*.img; do
		[ -f "$f" ] || continue
		n="${f##*/}" n="${n%.img}"
		[ -e "$DIR/$n.pulled" ] || attach "$n"
	done
	;;
watch)
	# Like udev, a new filesystem counts only once the server's own device node
	# is closed after writing. Looking at the disks every second would also see
	# what was written through a container's copy of the node, which no real
	# server does (D173).
	watched="" before=""
	while :; do
		now="$(loops)"
		for d in $(echo "$now" | awk '{ print $1 }'); do
			case " $watched " in *" $d "*) continue ;; esac
			node "$d"
			inotifyd "$0" "/dev/$d:w" &
			watched="$watched $d"
		done
		[ "$now" = "$before" ] || links || true
		before="$now"
		sleep 1
	done
	;;
w) links ;; # called by inotifyd above
add)
	size="${2:-}" fs="${3:-}"
	case "$size" in [2-5]) ;; *) echo "SIZE is 2 to 5 (GB)" >&2; exit 2 ;; esac
	case "$fs" in blank | ext4 | xfs | btrfs) ;; *) echo "FS is blank, ext4, xfs or btrfs" >&2; exit 2 ;; esac
	mkdir -p "$DIR"
	n=1
	while [ -e "$DIR/$n.img" ]; do n=$((n + 1)); done
	truncate -s "${size}G" "$DIR/$n.img"
	case "$fs" in
		ext4) mkfs.ext4 -q "$DIR/$n.img" ;;
		xfs) mkfs.xfs -q "$DIR/$n.img" ;;
		btrfs) mkfs.btrfs -q "$DIR/$n.img" ;;
	esac
	attach "$n"
	echo "$NAME: disk $n, $size GB, $fs, /dev/$(loop_of "$n")"
	;;
detach) number "${2:-}"; detach "$2" ;;
attach) number "${2:-}"; attach "$2" ;;
delete)
	if [ "${2:-}" = all ]; then
		for f in "$DIR"/*.img; do
			[ -f "$f" ] || continue
			n="${f##*/}"
			delete "${n%.img}"
		done
	else
		delete "${2:-}"
	fi
	;;
list)
	for f in "$DIR"/*.img; do
		[ -f "$f" ] || continue
		n="${f##*/}" n="${n%.img}"
		d="$(loop_of "$n")"
		fs="$(blkid -p -s TYPE -o value "$f" 2>/dev/null || true)"
		echo "disk $n: $(($(stat -c %s "$f") / 1073741824)) GB, $(du -m "$f" | cut -f1) MB used, ${fs:-blank}, ${d:-detached}"
	done
	;;
*) echo "usage: launchroom-dev-disks start|watch|add|detach|attach|delete|list" >&2; exit 2 ;;
esac
