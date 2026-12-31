#!/bin/sh
# Entrypoint of the production dashboard image.
#
# One image runs every control-plane PHP process; only the command differs:
#   web        frankenphp run --config /etc/frankenphp/Caddyfile   (default CMD)
#   horizon    php artisan horizon
#   reverb     php artisan reverb:start
#   scheduler  php artisan schedule:work
#
# Steps: wait for the database → run migrations (web only, by default) →
# warm the config/route/view/event caches → exec the command.
#
# A failed migration prints one line the update supervisor and
# `./launchroom doctor` look for, then exits 1:
#   [launchroom] migration-failed <migration> (<exception class>)
# Horizon, Reverb and the scheduler wait until no migration is pending, so
# they never run new code on the old schema.
#
# Env:
#   LR_DB_WAIT_TIMEOUT         seconds to wait for the database (default 60)
#   LR_RUN_MIGRATIONS          auto (default: only when the command is frankenphp) | true | false
#   LR_QUEUE_WORKERS           queue workers a lane may grow to (default: 2, from 3 cores on 2 per core, at most 10)
#   DB_PERSISTENT              keep database connections between web requests (default: up to 8 cores)
#   LR_MIGRATION_WAIT_TIMEOUT  seconds the other roles wait for the migrations (default 600)
set -eu

log() { printf '[launchroom] %s\n' "$*"; }

cd /var/www/html

# Horizon, Reverb and the scheduler also wait for the web container's
# migrations, then start anyway with a warning. One-off commands (keys,
# restore) never wait for them.
migrations_timeout=0
if [ "${1:-} ${2:-}" = "php artisan" ]; then
	case "${3:-}" in horizon | reverb:start | schedule:work) migrations_timeout="${LR_MIGRATION_WAIT_TIMEOUT:-600}" ;; esac
fi
run_migrations="${LR_RUN_MIGRATIONS:-auto}"
if [ "$run_migrations" = "auto" ]; then
	if [ "${1:-}" = "frankenphp" ]; then run_migrations=true; else run_migrations=false; fi
fi
[ "$run_migrations" = false ] || migrations_timeout=0

# One-off commands don't wait for Valkey either (a restore runs without it).
wait_for=
[ "$migrations_timeout" = 0 ] || wait_for=cache
[ "$run_migrations" = false ] || wait_for="cache pending"
waited=0
# shellcheck disable=SC2086 # two words
php /usr/local/lib/launchroom/wait-for-db.php "${LR_DB_WAIT_TIMEOUT:-60}" "$migrations_timeout" $wait_for || waited=$?
case "$waited" in
0) ;;
10) run_migrations=false ;; # none is pending
*) exit "$waited" ;;
esac

if [ "$run_migrations" = "true" ]; then
	# --isolated takes a cache lock, so concurrent starts (e.g. scaled web
	# containers) never run migrations twice.
	log "running migrations"
	out="$(mktemp)"
	if ! php artisan migrate --force --isolated --no-interaction >"$out" 2>&1; then
		cat "$out"
		# The last migration named in the output is the one that failed.
		name="$(grep -Eo '[0-9]{4}_[0-9]{2}_[0-9]{2}_[0-9]{6}_[A-Za-z0-9_]+' "$out" | tail -n 1)"
		class="$(grep -Eo '[A-Za-z]+(\\[A-Za-z]+)*(Exception|Error)' "$out" | head -n 1)"
		rm -f "$out"
		log "migration-failed ${name:-unknown migration}${class:+ ($class)}"
		exit 1
	fi
	cat "$out"
	rm -f "$out"
fi

# Two queue workers, from 3 cores on two per core, at most 10 (config/horizon.php).
if [ -z "${LR_QUEUE_WORKERS:-}" ]; then
	LR_QUEUE_WORKERS=$(($(nproc) * 2))
	[ "$LR_QUEUE_WORKERS" -gt 4 ] || LR_QUEUE_WORKERS=2
	[ "$LR_QUEUE_WORKERS" -le 10 ] || LR_QUEUE_WORKERS=10
	export LR_QUEUE_WORKERS
fi

# The web server keeps its database connections (config/database.php). Not on
# servers with many cores: every PHP thread holds one, and Postgres takes 100.
if [ "${1:-}" = frankenphp ] && [ -z "${DB_PERSISTENT:-}" ] && [ "$(nproc)" -le 8 ]; then
	export DB_PERSISTENT=true
fi

# PHP threads that always run (Caddyfile).
if [ -z "${LR_PHP_THREADS:-}" ]; then
	LR_PHP_THREADS=$(($(nproc) * 2))
	[ "$LR_PHP_THREADS" -ge 4 ] || LR_PHP_THREADS=4
	export LR_PHP_THREADS
fi

# Caches live in the container filesystem (bootstrap/cache), so each container
# builds its own from its own environment. The Data classes' structures come
# with the image (Dockerfile).
# They stay when the container restarts (a reboot): its environment can't have
# changed, and the checksums catch files a power failure left unwritten.
caches=/tmp/launchroom-caches
if [ ! -s "$caches" ] || ! sha256sum -c --status "$caches" 2>/dev/null; then
	log "warming caches"
	php artisan optimize --except=laravel-data --no-interaction
	find bootstrap/cache storage/framework/views -type f -name '*.php' -exec sha256sum {} + >"$caches" || rm -f "$caches"
fi

# A scheduler that starts now is alive (its healthcheck); its own first beat
# comes with the next full minute.
[ "${3:-}" != schedule:work ] || php artisan launchroom:scheduler:alive --starting --no-interaction || true

log "starting: $*"
exec "$@"
