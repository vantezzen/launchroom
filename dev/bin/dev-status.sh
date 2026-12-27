#!/bin/sh
# What the dev setup runs and what it costs (`make dev-status`): CPU and
# memory of every launchroom-dev container, the optional parts that are
# running (they should be stopped after use: `make down-dev-extras`), the
# fake servers' nested Docker, test databases, the heavy lock and disk per
# image, volume and build cache. Read-only; only looks at launchroom-dev*
# objects (label launchroom.dev=true).
set -u

cd "$(dirname "$0")/../.." || exit 1

# The always-on stack of `make up`; anything else labelled ours is optional.
CORE="postgres valkey dashboard vite horizon reverb scheduler zot git-fixtures mailpit server-1"

ids=$(docker ps -q --filter label=launchroom.dev=true)
echo "== Running containers (CPU % of one core, memory / limit)"
if [ -n "$ids" ]; then
	# shellcheck disable=SC2086 # one argument per id
	docker stats --no-stream --format '{{.Name}}\t{{.CPUPerc}}\t{{.MemUsage}}' $ids | sort |
		awk -F'\t' '{printf "  %-42s %8s  %s\n", $1, $2, $3; gsub("%", "", $2); t += $2} END {printf "  %-42s %7.1f%%\n", "total", t}'
else
	echo "  (none: make up)"
fi

echo
echo "== Optional parts running (stop them after use: make down-dev-extras)"
optional=""
for name in $(docker ps --filter label=launchroom.dev=true --format '{{.Names}}'); do
	svc=$(docker inspect -f '{{index .Config.Labels "com.docker.compose.service"}}' "$name" 2>/dev/null)
	project=$(docker inspect -f '{{index .Config.Labels "com.docker.compose.project"}}' "$name" 2>/dev/null)
	if [ "$project" = "launchroom-dev" ] && printf ' %s ' "$CORE" | grep -q " $svc "; then
		continue
	fi
	optional="$optional $name"
	echo "  $name${project:+ (project $project)}"
done
[ -n "$optional" ] || echo "  none"
sh dev/bin/dev-disk.sh list 2>/dev/null | sed 's/^/  /'

echo
echo "== Fake servers (nested Docker)"
for name in $(docker ps --filter label=launchroom.dev=true --filter label=com.docker.compose.project=launchroom-dev --format '{{.Names}}' | grep -- '-server-[0-9]*-1$' | sort); do
	running=$(docker exec "$name" docker ps -q 2>/dev/null | wc -l | tr -d ' ')
	all=$(docker exec "$name" docker ps -aq 2>/dev/null | wc -l | tr -d ' ')
	echo "  $name: $running running / $all containers"
	docker exec "$name" docker system df 2>/dev/null | sed 's/^/    /'
done

echo
echo "== Test databases"
if docker ps -q --filter name=launchroom-dev-postgres-1 --filter status=running | grep -q .; then
	docker exec launchroom-dev-postgres-1 psql -U launchroom -d postgres -tAc \
		"SELECT count(*) || ' databases, ' || pg_size_pretty(coalesce(sum(pg_database_size(datname)), 0)) FROM pg_database WHERE datname LIKE 'launchroom\_test%'" |
		sed 's/^/  /'
	docker exec launchroom-dev-postgres-1 psql -U launchroom -d postgres -tAc \
		"SELECT '  dev database: ' || pg_size_pretty(pg_database_size('launchroom'))"
else
	echo "  (postgres is not running)"
fi

echo
echo "== Heavy lock (full suites, integration runs)"
if [ -d dev/.locks/heavy ]; then
	echo "  held by '$(cat dev/.locks/heavy/label 2>/dev/null)' (pid $(cat dev/.locks/heavy/pid 2>/dev/null))"
else
	echo "  free"
fi

echo
echo "== Disk (launchroom-dev only)"
docker image ls --filter label=launchroom.dev=true --format '{{.Size}}' | awk '
	function bytes(s,  b) { b = s + 0; if (s ~ /GB$/) b *= 1e9; else if (s ~ /MB$/) b *= 1e6; else if (s ~ /kB$/) b *= 1e3; return b }
	{ t += bytes($1); c++ } END { printf "  images:  %d, %.1f GB (shared layers counted per image)\n", c, t / 1e9 }'
docker system df -v 2>/dev/null | awk '
	function bytes(s,  b) { b = s + 0; if (s ~ /GB$/) b *= 1e9; else if (s ~ /MB$/) b *= 1e6; else if (s ~ /kB$/) b *= 1e3; return b }
	/^Local Volumes space usage/ { v = 1; next }
	/^Build cache usage/ { v = 0 }
	v && $1 ~ /^launchroom-dev/ { t += bytes($3); n++; if (bytes($3) >= 5e8) big = big sprintf("    %-48s %s%s\n", $1, $3, ($2 == "0" ? "  (unused)" : "")) }
	END { printf "  volumes: %d, %.1f GB\n%s", n, t / 1e9, big }'
docker system df | awk '/^Build Cache/ { print "  build cache: " $5 " (the Docker builder is shared with other projects; make dev-clean removes launchroom'"'"'s records)" }'
