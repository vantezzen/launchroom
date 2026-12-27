#!/bin/sh
# Next.js hosting end to end (D171; `make test-next-features`). Needs `make up`
# with an enrolled server-1 running a current launchroomd (`make dev-daemon`).
#
# Project e2e-next-features from dev/fixtures/next-features at two replicas:
# version one goes live, then version two (branch `two`) while a loop keeps
# requesting a page's files. Checked from outside, through the dev edge: the
# real address in route handlers and proxy.js, streaming, image optimization,
# hashed files from the edge, and version one's files after version two is
# live. KEEP=1 keeps the project (otherwise it is deleted at the end).
# The single-quoted $ are PHP variables for tinker.
# shellcheck disable=SC2016
set -u
cd "$(dirname "$0")/.." || exit 1

COMPOSE="sh dev/bin/compose.sh"
PORT="$(sed -n 's/^LR_DEV_HTTPS_PORT=//p' dev/.env 2>/dev/null | tail -n 1)"
PORT="${PORT:-8443}"
TIMEOUT="${LR_E2E_TIMEOUT:-900}"
NAME=e2e-next-features
TMP="$(mktemp -d)"

art() { $COMPOSE exec -T dashboard php artisan "$@"; }
tinker() { art tinker --execute="$1" 2>/dev/null | sed -n 's/^LR://p'; }
cleanup() {
	rm -rf "$TMP"
	[ "${KEEP:-0}" = 1 ] || tinker '$p = App\Models\Project::query()->where("name", "'"$NAME"'")->first();
if ($p) { app(App\Actions\Projects\DeleteProject::class)->handle($p, null, App\Data\Audit\AuditActor::system()); }
echo "LR:deleted\n";' >/dev/null
}
fail() { echo "FAIL  $*"; cleanup; exit 1; }
pass() { echo "ok    $*"; }

get() { path="$1"; shift; curl -sk --max-time 30 --resolve "$HOST:$PORT:127.0.0.1" "$@" "https://$HOST:$PORT$path"; }
header() { get "$1" -o /dev/null -D - | tr -d '\r' | sed -n "s/^$2: //Ip"; }
status() { get "$1" -o /dev/null -w '%{http_code}'; }
chunks() { grep -oE '/_next/static/[^"\\ ]+\.js[^"\\ ]*' "$1" | sort -u; }

# wait_revision REVISION: until every deployment of the revision is active.
wait_revision() {
	deadline=$(($(date +%s) + TIMEOUT))
	while [ "$(date +%s)" -lt "$deadline" ]; do
		st="$(tinker '$s = App\Models\Deployment::query()->where("revision_id", '"$1"')->pluck("status")->map(fn ($x) => $x->value)->unique()->values()->all(); echo "LR:".implode(",", $s)."\n";')"
		case "$st" in
			active) return 0 ;;
			*failed* | *cancelled*) echo "deployments: $st"; return 1 ;;
		esac
		sleep 3
	done
	return 1
}

out="$(art launchroom:dev:deploy-app --name="$NAME" --fixture=next-features --without-database --replicas=2 --replace --json 2>&1 | tail -n 1)"
INSTANCE="$(printf '%s' "$out" | sed -n 's/.*"appInstance":"\([^"]*\)".*/\1/p')"
HOST="$(printf '%s' "$out" | sed -n 's/.*"hostnames":\["\([^"]*\)".*/\1/p')"
[ -n "$INSTANCE" ] && [ -n "$HOST" ] || fail "project created: $out"
REV="$(tinker '$i = App\Models\ServiceInstance::query()->where("public_id", "'"$INSTANCE"'")->sole(); echo "LR:".$i->environment->last_applied_revision_id."\n";')"
wait_revision "$REV" || fail "version one goes live"
pass "version one is live at two replicas ($HOST)"

ORIGIN="https://$HOST:$PORT"
get /api/origin | grep -qF "\"url\":\"$ORIGIN/api/origin\"" || fail "route handlers see the real address: $(get /api/origin)"
[ "$(header /api/redirect location)" = "$ORIGIN/cached" ] || fail "a redirect from request.url stays on the site: $(header /api/redirect location)"
get /proxy-origin | grep -qF "\"origin\":\"$ORIGIN\"" || fail "proxy.js sees the real address: $(get /proxy-origin)"
get /rewritten | grep -qF '"host"' || fail "a rewrite in proxy.js stays internal"
pass "the app sees its real address"

get /stream -o /dev/null -w '%{time_starttransfer} %{time_total}' | awk '{ exit !($1 < 0.8 && $2 > 2) }' || fail "the page streams"
pass "the shell arrives before the slow parts"

[ "$(header '/_next/image?url=%2Fphoto.png&w=640&q=75' content-type)" != "" ] && [ "$(status '/_next/image?url=%2Fphoto.png&w=640&q=75')" = 200 ] || fail "next/image optimizes"
pass "next/image works without settings"

get / -o "$TMP/one.html"
[ -n "$(chunks "$TMP/one.html")" ] || fail "the page names its files"
for c in $(chunks "$TMP/one.html"); do
	get "$c" -o /dev/null -D "$TMP/h" -w '%{http_code}' | grep -q 200 || fail "version one serves $c"
	grep -qi '^cache-control: public, max-age=31536000, immutable' "$TMP/h" || fail "$c is cached for a year"
done
# Served by the edge: Caddy's file server sends a quoted ETag and no Next.js Vary/Keep-Alive pair.
grep -qi '^x-content-type-options\|^etag: "' "$TMP/h" || fail "the edge serves the files: $(cat "$TMP/h")"
pass "the hashed files come with a year of caching"

# During the update: every page's own files must load, whichever replica answers.
(
	: >"$TMP/misses"
	while [ ! -e "$TMP/stop" ]; do
		get / -o "$TMP/live.html"
		for c in $(chunks "$TMP/live.html"); do
			s="$(status "$c")"
			[ "$s" = 200 ] || echo "$s $c" >>"$TMP/misses"
			echo x >>"$TMP/requests"
		done
		sleep 0.3
	done
) &
LOOP=$!
REV="$(tinker '$i = App\Models\ServiceInstance::query()->where("public_id", "'"$INSTANCE"'")->sole();
app(App\Actions\Services\UpdateServiceSettings::class)->handle($i, new App\Data\Services\UpdateServiceSettingsData(branchOverride: "two"));
$r = app(App\Actions\Deployments\DeployEnvironment::class)->handle($i->environment->refresh(), null, App\Data\Audit\AuditActor::system(), "e2e: version two");
echo "LR:".$r->revision->id."\n";')"
wait_revision "$REV"
live=$?
sleep 5
touch "$TMP/stop"
wait "$LOOP"
[ "$live" = 0 ] || fail "version two goes live"
get / | grep -q 'two' || fail "version two answers"
[ ! -s "$TMP/misses" ] || fail "files missing during the update: $(sort "$TMP/misses" | uniq -c | head -5)"
pass "version two is live; $(wc -l <"$TMP/requests" | tr -d ' ') file requests during the update, none failed"

gone=0
get / -o "$TMP/two.html"
for c in $(chunks "$TMP/one.html"); do
	[ "$(status "$c")" = 200 ] || fail "a page opened before the update still loads $c"
	chunks "$TMP/two.html" | grep -qxF "$c" || gone=$((gone + 1))
done
[ "$gone" -gt 0 ] || fail "version two has other files than version one"
[ "$(status /_next/static/chunks/nothing-here.js)" = 404 ] || fail "an unknown file is a 404"
pass "version one's files still load ($gone of them are only in version one)"

cleanup
echo "next-features e2e passed"
