#!/bin/sh
# Shared Next.js cache end to end (D155; `make test-next-cache`). Needs
# `make up` with an enrolled server-1 running a launchroomd that vendors
# adapter 0.3.0 or later (`make dev-daemon`).
#
# Project e2e-next-cache from dev/fixtures/next-cache, deployed at one
# replica; then two replicas staged through the settings action (as Settings
# -> Scaling does), which adds the cache node and its connection; applied;
# then from outside, through the dev edge: both replicas answer with the same
# cached values, and revalidateTag on one replica changes what the other
# serves. KEEP=1 keeps the project (otherwise it is deleted at the end).
set -u
cd "$(dirname "$0")/.." || exit 1

COMPOSE="sh dev/bin/compose.sh"
PORT="$(sed -n 's/^LR_DEV_HTTPS_PORT=//p' dev/.env 2>/dev/null | tail -n 1)"
PORT="${PORT:-8443}"
TIMEOUT="${LR_E2E_TIMEOUT:-900}"
NAME=e2e-next-cache

art() { $COMPOSE exec -T dashboard php artisan "$@"; }
tinker() { art tinker --execute="$1" 2>/dev/null | sed -n 's/^LR://p'; }
fail() { echo "FAIL  $*"; [ "${KEEP:-0}" = 1 ] || cleanup; exit 1; }
pass() { echo "ok    $*"; }
cleanup() {
	tinker '$p = App\Models\Project::query()->where("name", "'"$NAME"'")->first();
if ($p) { app(App\Actions\Projects\DeleteProject::class)->handle($p, null, App\Data\Audit\AuditActor::system()); }
echo "LR:deleted\n";' >/dev/null
}

# wait_revision REVISION: until every deployment of the revision is active.
wait_revision() {
	deadline=$(($(date +%s) + TIMEOUT))
	while [ "$(date +%s)" -lt "$deadline" ]; do
		st="$(tinker '$s = App\Models\Deployment::query()->where("revision_id", '"$1"')->pluck("status")->map(fn ($x) => $x->value)->unique()->values()->all(); echo "LR:".implode(",", $s)."\n";')"
		case "$st" in
			active) return 0 ;;
			*failed* | *cancelled*) echo "deployments: $st"; return 1 ;;
		esac
		sleep 10
	done
	return 1
}

state() { curl -sk --max-time 20 --resolve "$HOST:$PORT:127.0.0.1" "https://$HOST:$PORT/api/state"; }
field() { sed -n 's/.*"'"$1"'":{"value":"\([^"]*\)".*/\1/p'; }
host_of() { sed -n 's/.*"host":"\([^"]*\)".*/\1/p'; }

out="$(art launchroom:dev:deploy-app --name="$NAME" --fixture=next-cache --without-database --replace --json 2>&1 | tail -n 1)"
INSTANCE="$(printf '%s' "$out" | sed -n 's/.*"appInstance":"\([^"]*\)".*/\1/p')"
HOST="$(printf '%s' "$out" | sed -n 's/.*"hostnames":\["\([^"]*\)".*/\1/p')"
[ -n "$INSTANCE" ] && [ -n "$HOST" ] || fail "project created: $out"
REV="$(tinker '$i = App\Models\ServiceInstance::query()->where("public_id", "'"$INSTANCE"'")->sole(); echo "LR:".$i->environment->last_applied_revision_id."\n";')"
wait_revision "$REV" || fail "first deploy goes live"
pass "deployed at one replica ($HOST)"

staged="$(tinker '$i = App\Models\ServiceInstance::query()->where("public_id", "'"$INSTANCE"'")->sole();
app(App\Actions\Services\UpdateServiceSettings::class)->handle($i, new App\Data\Services\UpdateServiceSettingsData(scaling: App\Data\Services\ScalingSettings::from([...$i->scaling->toArray(), "replicas" => 2])));
foreach (app(App\Queries\StagedChangesView::class)->get($i->environment->refresh())->groups as $g) { echo "LR:".$g->effect->value."|".($g->note ?? "")."\n"; }')"
printf '%s\n' "$staged" | grep -q '^new|Added because' || fail "the cache node is staged with its reason: $staged"
printf '%s\n' "$staged" | grep -q '^rebuild|Builds once more' || fail "the app rebuilds for it: $staged"
pass "two replicas staged with the cache node and the reason"

REV="$(tinker '$i = App\Models\ServiceInstance::query()->where("public_id", "'"$INSTANCE"'")->sole();
$r = app(App\Actions\Deployments\DeployEnvironment::class)->handle($i->environment, null, App\Data\Audit\AuditActor::system(), "e2e: shared cache");
echo "LR:".$r->revision->id."\n";')"
wait_revision "$REV" || fail "applying goes live"
pass "applied"

hosts="" first=""
for _ in 1 2 3 4 5 6 7 8; do
	s="$(state)"
	v="$(printf '%s' "$s" | field useCache)"
	[ -n "$v" ] || fail "/api/state answers: $s"
	first="${first:-$v}"
	[ "$v" = "$first" ] || fail "every replica serves the same cached value ($v vs $first)"
	hosts="$hosts $(printf '%s' "$s" | host_of)"
done
[ "$(printf '%s\n' $hosts | sort -u | wc -l)" -ge 2 ] || fail "both replicas answered:$hosts"
pass "both replicas serve the same cached values"

by="$(curl -sk --max-time 20 --resolve "$HOST:$PORT:127.0.0.1" -X POST "https://$HOST:$PORT/api/revalidate" | host_of)"
seen_other=0
for _ in 1 2 3 4 5 6; do
	s="$(state)"
	v="$(printf '%s' "$s" | field useCache)"
	[ "$v" != "$first" ] || fail "revalidateTag on $by reached $(printf '%s' "$s" | host_of)"
	[ "$(printf '%s' "$s" | host_of)" = "$by" ] || seen_other=1
done
[ "$seen_other" = 1 ] || fail "the other replica answered after the revalidation"
pass "revalidateTag on $by reached the other replica"

[ "${KEEP:-0}" = 1 ] || cleanup
echo "next-cache e2e passed"
