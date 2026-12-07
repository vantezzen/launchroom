#!/bin/sh
# Removes what end-to-end work leaves behind (`make dev-clean`, run by the
# Makefile after `make down-dev-extras`). Only launchroom-dev objects; the
# owner's own dev projects stay.
#
#   1. The dev dashboard: e2e projects, import runs and sources, e2e API
#      tokens (`launchroom:dev:clean`, launchroom's own delete paths, so the
#      fake servers remove the workloads and volumes). PROJECTS="slug ..."
#      adds projects by name or slug.
#   2. Test databases other than the default one (launchroom_test and its
#      parallel workers); a database in use is kept.
#   3. Inside the running fake servers: unused images and BuildKit's cache.
#   4. Host Docker: dangling launchroom-dev images, leftover `compose run`
#      containers, the caches of finished ITEST=<name> integration projects,
#      and launchroom's records in the shared BuildKit cache (records carry
#      no labels: they are picked by the build steps only launchroom's
#      Dockerfiles have).
set -u

cd "$(dirname "$0")/../.." || exit 1

COMPOSE="sh dev/bin/compose.sh"

running() { docker ps -q --filter "name=^$1\$" --filter status=running | grep -q .; }

echo "== Dev dashboard: e2e projects, imports, e2e tokens"
if running launchroom-dev-dashboard-1; then
	set --
	for p in ${PROJECTS:-}; do set -- "$@" "--project=$p"; done
	$COMPOSE exec -T dashboard php artisan launchroom:dev:clean "$@" || echo "  (some projects are still being deleted: run make dev-clean again later)"
else
	echo "  skipped (the dashboard is not running: make up)"
fi

echo
echo "== Test databases"
if running launchroom-dev-postgres-1; then
	for db in $(docker exec launchroom-dev-postgres-1 psql -U launchroom -d postgres -tAc \
		"SELECT datname FROM pg_database WHERE datname LIKE 'launchroom\_test\_%' AND datname !~ '^launchroom_test_test_[0-9]+\$'"); do
		case "$db" in launchroom_test_*) ;; *) continue ;; esac
		if docker exec launchroom-dev-postgres-1 psql -U launchroom -d postgres -qc "DROP DATABASE \"$db\"" >/dev/null 2>&1; then
			echo "  dropped $db"
		else
			echo "  kept $db (in use)"
		fi
	done
else
	echo "  skipped (postgres is not running)"
fi

echo
echo "== Fake servers: unused images and BuildKit cache"
for s in $(docker ps --filter label=launchroom.dev=true --filter label=com.docker.compose.project=launchroom-dev --format '{{.Names}}' | grep -- '-server-[0-9]*-1$'); do
	echo "  $s: $(docker exec "$s" docker image prune -af 2>/dev/null | tail -n 1)"
	if docker exec "$s" docker ps -q --filter name=^lr-system-buildkit\$ | grep -q .; then
		docker exec "$s" docker exec lr-system-buildkit buildctl prune >/dev/null 2>&1 && echo "  $s: BuildKit cache pruned"
	fi
done

echo
echo "== Host Docker (launchroom-dev only)"
for id in $(docker ps -aq --filter label=launchroom.dev=true --filter label=com.docker.compose.oneoff=True --filter status=exited); do
	docker rm "$id" >/dev/null && echo "  removed leftover run container $id"
done
for id in $(docker images -q --filter dangling=true --filter label=launchroom.dev=true | sort -u); do
	docker image rm "$id" >/dev/null 2>&1 && echo "  removed dangling image $id"
done
# ITEST=<name> runs remove their project afterwards; one that was killed leaves its caches.
for v in $(docker volume ls -q --filter label=launchroom.dev=true | grep '^launchroom-dev-itest-'); do
	project=${v%%_*}
	if ! docker ps -aq --filter "label=com.docker.compose.project=$project" | grep -q .; then
		docker volume rm "$v" >/dev/null && echo "  removed $v"
	fi
done
before=$(docker system df | awk '/^Build Cache/ { print $5 }')
docker buildx du --verbose 2>/dev/null |
	awk '/^ID:/ { id = $2 } /^Description:/ { sub(/^Description:[ \t]*/, ""); print id "\t" $0 }' |
	grep -E '	(\[(production|vendor|assets|build-php|dev) |.*(xcaddy build|chown -R launchroom|COPY dashboard/|launchroom|caddy list-modules|git-fixtu|build\.sh /out|frankenphp|mkdir -p storage/framework))' |
	cut -f1 | while read -r id; do docker builder prune -f --filter "id=$id" >/dev/null 2>&1; done
echo "  launchroom build cache records pruned (build cache $before -> $(docker system df | awk '/^Build Cache/ { print $5 }'))"

echo
echo "Done. make dev-status shows what is left."
