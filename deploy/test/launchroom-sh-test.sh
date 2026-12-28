#!/bin/sh
# Unit tests for control-plane/launchroom's `ps` and `console` (docs/11
# §2.3): what reaches docker for ordinary, missing, ambiguous and hostile
# names. Runs in a throwaway busybox container (make test-launchroom-sh);
# docker is a stub on PATH that records its arguments, one per line.
set -eu

SCRIPT="${1:-/mnt/control-plane/launchroom}"
WORK="$(mktemp -d)"
mkdir -p "$WORK/bin" "$WORK/install"
cp "$SCRIPT" "$WORK/install/launchroom"
export STUB_LOG="$WORK/log"
FAILED=0
CONTAINER=lr-wl_01j9z8x7w6v5t4s3r2q1p0n9m8

fail() {
	printf 'FAIL: %s\n' "$*" >&2
	FAILED=1
}

# docker: `compose exec -T dashboard php artisan …` answers like the
# dashboard ($STUB_FOUND, or a refusal on stderr); ps, stats and exec are
# canned.
cat >"$WORK/bin/docker" <<'STUB'
#!/bin/sh
{ printf -- '--call\n'; for a in "$@"; do printf '[%s]\n' "$a"; done; } >>"$STUB_LOG"
case "$1" in
compose)
	case "$*" in
	*"artisan list --raw"*) echo "launchroom:containers  Name the containers" ;;
	*"launchroom:containers --"*)
		[ -n "${STUB_FOUND:-}" ] || { echo "No running service or container is called that." >&2; exit 1; }
		printf '%b\n' "$STUB_FOUND"
		;;
	*launchroom:setup-token*) exit "${STUB_SETUP_FAIL:-0}" ;;
	*launchroom:containers*) sed 's/^/stdin: /' ;;
	esac
	;;
ps)
	case "$*" in
	*" -q "*) [ -n "${STUB_GONE:-}" ] || echo 0123456789ab ;;
	*) printf 'lr-system-caddy\t\t\nlr-wl_x\twl_X\t\n' ;;
	esac
	;;
stats) printf 'lr-system-caddy\t160.00%%\t240MiB / 8GiB\nlr-wl_x\t3.00%%\t90MiB / 512MiB\n' ;;
exec) case "$*" in *"/bin/bash -c :"*) exit "${STUB_NO_BASH:-0}" ;; *"/bin/ash"*) exit 1 ;; esac ;;
esac
STUB
chmod 0755 "$WORK/bin/docker"

# run EXPECTED_EXIT ARGS…
run() {
	want=$1
	shift
	: >"$STUB_LOG"
	code=0
	PATH="$WORK/bin:$PATH" sh "$WORK/install/launchroom" "$@" >"$WORK/out" 2>&1 </dev/null || code=$?
	[ "$code" -eq "$want" ] || { fail "launchroom $*: exit $code, expected $want"; cat "$WORK/out" >&2; }
}
said() { grep -qF -- "$1" "$WORK/out" || { fail "missing in the output: $1"; cat "$WORK/out" >&2; }; }
called() { grep -qxF -- "$1" "$STUB_LOG" || { fail "docker never got: $1"; cat "$STUB_LOG" >&2; }; }
never_exec() { ! grep -qx '\[exec\]' "$STUB_LOG" || ! grep -qx '\[0123456789ab\]' "$STUB_LOG" || fail "a shell was opened: $1"; }

# ps hands Docker's lines to the dashboard, which knows the names.
run 0 ps
tab="$(printf '\t')"
said "stdin: c${tab}lr-system-caddy"
said "stdin: s${tab}lr-wl_x${tab}3.00%"

# A shell: one container, by id, no shell string around the name.
export STUB_FOUND="$CONTAINER\tpostgres"
run 0 console umami-db
said "isn't recorded in the audit log"
called '[umami-db]'
called "[name=^/?$CONTAINER\$]"
called '[label=launchroom.managed=true]'
called '[/bin/bash]'
STUB_NO_BASH=1 run 0 console umami-db
called '[/bin/sh]'

# --db: the client reads its password inside the container.
run 0 console --db shop/umami-db
called '[sh]'
grep -q 'exec psql' "$STUB_LOG" || fail "psql wasn't started"
# shellcheck disable=SC2016
grep -qF 'PGPASSWORD="${POSTGRES_PASSWORD:-}"' "$STUB_LOG" || fail "the password isn't read in the container"
export STUB_FOUND="$CONTAINER\t-"
run 1 console web --db
said "--db works for managed databases"
never_exec "--db on an app"

# Hostile names stay one argument after --.
export STUB_FOUND="$CONTAINER\t-"
# shellcheck disable=SC2016
for name in 'my shop / web' '$(touch /tmp/pwned)' '; rm -rf /' "$(printf 'a\033[31mb')" '*'; do
	run 0 console "$name"
	called "[$name]"
	called '[--]'
done
[ ! -e /tmp/pwned ] || fail "a name ran as a command"
run 0 console -- --rf
called '[--rf]'
run 1 console --rf
said "usage:"
never_exec "an unknown option"
run 1 console
said "usage:"
run 1 console a b
said "usage:"

# None or several: the dashboard's answer is shown and nothing opens.
export STUB_FOUND=""
run 1 console nope
said "No running service or container is called that."
never_exec "no match"

# An answer that isn't a service's container name never reaches docker.
for bad in 'lr-system-caddy\t-' 'lr-wl_x;id\t-' 'launchroom-postgres-1\tpostgres'; do
	export STUB_FOUND="$bad"
	run 1 console web
	said "unexpected answer"
	never_exec "$bad"
done
export STUB_FOUND="$CONTAINER\t-"
STUB_GONE=1 run 1 console web
said "isn't running right now"

# setup-token: the login message of an unattended install goes once the
# link was printed, and stays when it could not be.
mkdir -p /etc/profile.d
: >/etc/profile.d/launchroom-setup.sh
STUB_SETUP_FAIL=1 run 1 setup-token
[ -e /etc/profile.d/launchroom-setup.sh ] || fail "a failed setup-token removed the login message"
run 0 setup-token
[ ! -e /etc/profile.d/launchroom-setup.sh ] || fail "setup-token kept the login message"

[ "$FAILED" -eq 0 ] || exit 1
echo "launchroom ps and console: all tests passed"
