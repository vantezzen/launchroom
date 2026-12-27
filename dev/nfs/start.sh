#!/bin/sh
# Serves /export with the kernel's NFS server; needs --privileged. The path
# to mount is "/" (fsid=0).
#   NFS_PORT      2049
#   NFS_OPTIONS   what the export allows (exports(5))
#   NFS_VERSIONS  "4" (4.1 and 4.2) or "3"
set -eu
port=${NFS_PORT:-2049}
options=${NFS_OPTIONS:-rw,no_root_squash}
mkdir -p /export /proc/fs/nfsd
mountpoint -q /proc/fs/nfsd || mount -t nfsd nfsd /proc/fs/nfsd
echo "/export *($options,no_subtree_check,insecure,sync,fsid=0)" >/etc/exports
rpcbind -w || true
case "${NFS_VERSIONS:-4}" in
4) set -- -N 3 -V 4.1 -V 4.2 ;;
3) set -- -N 4 -V 3 ;;
*) echo "NFS_VERSIONS is 4 or 3" >&2; exit 2 ;;
esac
exportfs -ra
# Short: after a start clients wait this long before they may go on.
echo 10 >/proc/fs/nfsd/nfsv4gracetime 2>/dev/null || true
echo 10 >/proc/fs/nfsd/nfsv4leasetime 2>/dev/null || true
rpc.nfsd "$@" -p "$port" 4
trap 'exportfs -ua; rpc.nfsd 0; exit 0' TERM INT
rpc.mountd -F &
wait
