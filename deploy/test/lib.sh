# Shared by the end-to-end tests deploy/test/e2e-{install,move,update}.sh,
# sourced from the repo root: the tool pins (deploy/pins.env), progress
# output, polling and building images the way a release does.

# shellcheck source=deploy/pins.env
. deploy/pins.env

step() { printf '\n==> %s\n' "$*"; }
fail() { printf '\nFAIL: %s\n' "$*" >&2; exit 1; }
ok() { printf '    ok: %s\n' "$*"; }
# wait_healthy SERVICE CMD...: waits until the compose service's healthcheck
# passes; CMD... runs `docker compose` inside the install folder (launchroomd's
# healthcheck needs up to its 120 s start period plus one 30 s interval).
wait_healthy() {
	svc=$1
	shift
	since=$(date +%s)
	while :; do
		h="$("$@" docker compose ps --format '{{.Health}}' "$svc" 2>/dev/null || true)"
		[ "$h" = healthy ] && return 0
		[ $(($(date +%s) - since)) -lt 240 ] || fail "$svc health is '$h' after 240 s"
		sleep 5
	done
}

# retry SECONDS COMMAND...: run until it succeeds or the time is up.
retry() {
	limit=$1
	shift
	start=$(date +%s)
	until "$@" >/dev/null 2>&1; do
		[ $(($(date +%s) - start)) -lt "$limit" ] || return 1
		sleep 3
	done
}

# build_images DASHBOARD CADDY: the dashboard's production target and
# launchroom-caddy (deploy/images/caddy). SKIP_BUILD=1 reuses existing ones.
build_images() {
	if [ "${SKIP_BUILD:-0}" = 1 ]; then
		step "SKIP_BUILD=1: using the existing $1 and $2"
		return
	fi
	step "building images (dashboard production target, launchroom-caddy)"
	docker build -q -f deploy/images/dashboard/Dockerfile --target production \
		--label launchroom.dev=true -t "$1" . >/dev/null
	docker build -q --label launchroom.dev=true -t "$2" deploy/images/caddy >/dev/null
	ok "built $1 and $2"
}

# digest_in VPS IMAGE: IMAGE's index digest in VPS's Docker after a load.
digest_in() {
	d="$(docker exec "$1" docker image inspect "$2" --format '{{index .RepoDigests 0}}' | sed 's/.*@//')"
	printf '%s' "$d" | grep -Eq '^sha256:[0-9a-f]{64}$' || fail "no digest for $2 in $1 ($d)"
	printf '%s' "$d"
}

STORAGE_TOOLS_IMAGE=launchroom-dev-e2e-storage-tools:test
# launchroomd asks for the storage helpers' image by its published name.
STORAGE_TOOLS_NAME=ghcr.io/vantezzen/launchroom-storage-tools

# load_storage_tools VPS: the storage helpers' image (D170) built and loaded
# into VPS under its published name. Volume copies between servers are checked
# with it, so launchroomd needs its digest (STORAGE_DIGEST for build_daemon).
load_storage_tools() {
	docker build -q --label launchroom.dev=true -t "$STORAGE_TOOLS_IMAGE" -f deploy/images/storage-tools/Dockerfile daemon >/dev/null
	docker save "$STORAGE_TOOLS_IMAGE" | docker exec -i "$1" docker load -q >/dev/null
	docker exec "$1" docker tag "$STORAGE_TOOLS_IMAGE" "$STORAGE_TOOLS_NAME:test"
}

# build_daemon IMAGE CADDY_DIGEST [VERSION]: launchroomd's image built like a
# release, with that edge Caddy's digest and, if set, STORAGE_DIGEST compiled
# in (daemon/build.sh).
build_daemon() {
	docker build -q ${3:+--build-arg VERSION="$3"} --build-arg CADDY_DIGEST="$2" --build-arg STORAGE_DIGEST="${STORAGE_DIGEST:-}" \
		--label launchroom.dev=true -t "$1" daemon >/dev/null
}
