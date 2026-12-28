#!/bin/sh
# End-to-end test of the dashboard-driven control-plane update (`make
# test-update`, docs/11 §4).
#
# Like `make test-install`, a privileged docker:dind container plays a fresh
# VPS (no host ports, nothing from the host mounted). Three releases are
# made from the locally built images:
#
#   1.0.0  the installed version (dashboard + launchroomd built with VERSION=1.0.0)
#   1.1.0  a good release (rebuilt with VERSION=1.1.0)
#   1.2.0  a broken release (its dashboard never becomes healthy)
#
# Each release has its own edge Caddy image (stock caddy with a version
# label, so a distinct digest), compiled into its launchroomd like a real
# release (CADDY_DIGEST): the update must move the edge to the new pin.
#
# The images are pushed to a registry inside the VPS (127.0.0.1:5050), so the
# bundles pin them by digest like a real release; the bundles come from
# deploy/release/build-bundle.sh, are signed with a throwaway key
# (daemon/test/releasesign, key-based trust: private builds and tests only)
# and served from a release base inside the VPS (127.0.0.1:8088). After
# installing 1.0.0, data/daemon/trust.json and guard/trust.json are pointed at that key and base.
#
# Then, as an owner would from Settings → Updates (the GitHub Releases API is
# faked in the tinker process that starts the update; everything after that
# runs for real in horizon, the scheduler, launchroomd and its supervisor):
#
#   - 1.0.0 → 1.1.0, first attempt (docs/11 §4.3, the v0.1.5-rc.1 incident):
#     the worker running the pre-upgrade backup is killed mid-backup. The
#     update shows no progress, `./launchroom doctor` offers to cancel it,
#     and the owner cancels it from the dashboard over HTTP (no shell);
#   - 1.0.0 → 1.1.0, "Try again" from the dashboard over HTTP, with a
#     pre-upgrade backup slower than the queue's old retry_after (90 s; its
#     pg_dump waits for a table lock): the backup succeeds, the
#     self_update task verifies and installs the bundle
#     (the real install.sh, re-run by the supervisor), migrations run, the
#     new dashboard and launchroomd come up, and the update is recorded as
#     succeeded by the new dashboard; data is kept. 1.0.0's compose files
#     predate static sites (D149): the update adds the lr-system-static
#     volume, and Caddy mounts it read-only (edgeStatic is announced). They
#     also predate storages (D170): dockerd-guard can't read the server's
#     mount table, so 1.0.0 says why it can't have any, and the update adds
#     the mount and the feature.
#   - 1.1.0 → 1.2.0: the installer fails, the supervisor restores files and
#     database, 1.1.0 comes back, and the update is recorded as rolled back.
#
# Everything on the host is named launchroom-dev-e2e* and labelled
# launchroom.dev=true; the VPS, the S3 target and their storage are removed at
# the end (KEEP=1 keeps them; SKIP_BUILD=1 reuses already built images). Run
# from the repo root.
set -eu

# shellcheck source=deploy/test/lib.sh
. deploy/test/lib.sh

VPS=launchroom-dev-e2e-update-vps
REGISTRY=127.0.0.1:5050
RELEASES=127.0.0.1:8088
IMG=launchroom-dev-e2e-update
DOMAIN=update.localhost
LR=/root/launchroom
S3=launchroom-dev-e2e-update-s3
S3_NET=launchroom-dev-e2e-update-net
S3_KEY=launchroom-e2e
S3_SECRET=launchroom-e2e-secret
S3_BUCKET=launchroom-e2e
COMPOSE="sh dev/bin/compose.sh"
# The dev stack may run with more services (make up-multi); the tool runs here are one-offs.
export COMPOSE_IGNORE_ORPHANS=true
WORK=dev/data/e2e-update

in_vps() { docker exec "$VPS" "$@"; }
in_lr() { docker exec -w "$LR" "$VPS" "$@"; }
psql() { in_lr docker compose exec -T postgres psql -U launchroom -d launchroom -tAc "$1"; }

cleanup() {
	status=$?
	if [ "${KEEP:-0}" = 1 ]; then
		echo "KEEP=1: leaving $VPS and $S3 running (remove: docker rm -f -v $VPS $S3 && docker network rm $S3_NET)"
	else
		docker rm -f -v "$VPS" "$S3" >/dev/null 2>&1 || true
		docker network rm "$S3_NET" >/dev/null 2>&1 || true
	fi
	rm -rf "$WORK"
	exit "$status"
}
trap cleanup EXIT INT TERM

if [ "${SKIP_BUILD:-0}" = 1 ]; then
	step "SKIP_BUILD=1: using the existing $IMG-dashboard and $IMG-caddy images"
else
	step "building the dashboard (production target) and the edge Caddy for 1.0.0 and 1.1.0"
	for v in 1.0.0 1.1.0; do
		docker build -q -f deploy/images/dashboard/Dockerfile --target production --build-arg VERSION=$v \
			--label launchroom.dev=true -t "$IMG-dashboard:$v" . >/dev/null
		printf 'FROM %s\nLABEL org.opencontainers.image.version=%s\n' "$LR_STOCK_CADDY_IMAGE" "$v" |
			docker build -q --label launchroom.dev=true -t "$IMG-caddy:$v" - >/dev/null
	done
	# 1.2.0: a dashboard that never becomes healthy (the web process exits).
	printf 'FROM %s\nENV LAUNCHROOM_VERSION=1.2.0\nCMD ["false"]\n' "$IMG-dashboard:1.1.0" |
		docker build -q --label launchroom.dev=true -t "$IMG-dashboard:1.2.0" - >/dev/null
	ok "built"
fi

step "starting a fresh VPS ($VPS) with a registry and a release base"
docker rm -f -v "$VPS" >/dev/null 2>&1 || true
docker run -d --name "$VPS" --hostname e2e-update-vps --privileged --label launchroom.dev=true \
	--mount type=volume,dst=/var/lib/docker,volume-label=launchroom.dev=true "$LR_DIND_IMAGE" >/dev/null
retry 60 in_vps docker info || fail "the VPS's Docker daemon did not start"
docker save "$IMG-dashboard:1.0.0" "$IMG-dashboard:1.1.0" "$IMG-dashboard:1.2.0" "$IMG-caddy:1.0.0" "$IMG-caddy:1.1.0" |
	docker exec -i "$VPS" docker load -q >/dev/null
in_vps docker run -d --name e2e-registry --network host -e REGISTRY_HTTP_ADDR=$REGISTRY "$LR_REGISTRY_IMAGE" >/dev/null
retry 60 in_vps wget -q -O /dev/null "http://$REGISTRY/v2/" || fail "the registry did not start"

# push NAME VERSION: pushes the image and prints its digest-pinned reference.
push() {
	ref="$REGISTRY/vantezzen/launchroom-$1:$2"
	in_vps docker tag "$IMG-$1:$2" "$ref"
	in_vps docker push -q "$ref" >/dev/null
	in_vps docker image inspect -f '{{range .RepoDigests}}{{println .}}{{end}}' "$ref" | grep "^$REGISTRY/" | head -n 1
}
d100="$(push dashboard 1.0.0)" && d110="$(push dashboard 1.1.0)" && d120="$(push dashboard 1.2.0)"
c100="$(push caddy 1.0.0)" && c110="$(push caddy 1.1.0)"
[ "${c100#*@}" != "${c110#*@}" ] || fail "the 1.0.0 and 1.1.0 edge Caddy images have the same digest"
# launchroomd of each release pins its own edge Caddy (as release.yml builds it).
for spec in "1.0.0 ${c100#*@}" "1.1.0 ${c110#*@}"; do
	# shellcheck disable=SC2086 # two words on purpose
	set -- $spec
	build_daemon "$IMG-daemon:$1" "$2" "$1"
done
docker save "$IMG-daemon:1.0.0" "$IMG-daemon:1.1.0" | docker exec -i "$VPS" docker load -q >/dev/null
a100="$(push daemon 1.0.0)" && a110="$(push daemon 1.1.0)"
for ref in "$d100" "$d110" "$d120" "$c100" "$c110" "$a100" "$a110"; do
	case "$ref" in *@sha256:*) ;; *) fail "no digest for $ref" ;; esac
done
ok "images pushed to $REGISTRY and pinned by digest"

step "release bundles 1.0.0, 1.1.0, 1.2.0 (build-bundle.sh) signed with a throwaway key"
rm -rf "$WORK" && mkdir -p "$WORK"
$COMPOSE build -q go
# 1.0.0 is an install from before static sites (D149): its compose files
# declare no lr-system-static volume and launchroomd mounts no /static, so
# its edge never announces edgeStatic. The update to 1.1.0 must add the
# volume, launchroomd's mount and Caddy's read-only mount.
cp -R deploy "$WORK/deploy-1.0.0"
for f in "$WORK/deploy-1.0.0/daemon/compose.yml" "$WORK/deploy-1.0.0/control-plane/compose.yml"; do
	# Drop the volume's block (its key and the deeper-indented lines under it) and the mounts.
	awk 'skip && /^    / { next } { skip = 0 } /^  static-sites:$/ { skip = 1; next } /- static-sites:\/static/ { next } /^ *#.*[Ss]tatic/ { next } { print }' "$f" >"$f.tmp" && mv "$f.tmp" "$f"
	! grep -qi 'static' "$f" || fail "$f still names the static volume"
done
# Nor does its dockerd-guard get the server's mount table (D170).
f="$WORK/deploy-1.0.0/daemon/compose.yml"
awk "/The server's mount table/ { skip = 1 } skip { if (/mountinfo/) skip = 0; next } { print }" "$f" >"$f.tmp" && mv "$f.tmp" "$f"
! grep -q mountinfo "$f" || fail "$f still mounts the mount table"
grep -q 'guard-socket:/run/launchroom' "$f" || fail "$f lost more than the mount table"
for spec in "1.0.0 $d100 $a100 $c100" "1.1.0 $d110 $a110 $c110" "1.2.0 $d120 $a110 $c110"; do
	# shellcheck disable=SC2086 # four words on purpose
	set -- $spec
	deploy=/src/deploy
	[ "$1" != 1.0.0 ] || deploy=/work/deploy-1.0.0
	$COMPOSE run --rm --no-deps -T -v "$PWD/$WORK:/work" -e SOURCE_DATE_EPOCH=0 go \
		sh "$deploy/release/build-bundle.sh" --version "$1" --dashboard-image "$2" --daemon-image "$3" --caddy-image "$4" --out "/work/v$1" >/dev/null
done
$COMPOSE run --rm --no-deps -T -v "$PWD/$WORK:/work" -e GOCACHE=/tmp/go-build go \
	go run ./test/releasesign /work/release.pub /work/v1.0.0/launchroom-deploy.tar.gz /work/v1.1.0/launchroom-deploy.tar.gz /work/v1.2.0/launchroom-deploy.tar.gz
in_vps mkdir -p /srv/releases/download /opt/bundle-1.0.0
for v in 1.0.0 1.1.0 1.2.0; do docker cp "$WORK/v$v" "$VPS:/srv/releases/download/v$v"; done
in_vps tar -xzf /srv/releases/download/v1.0.0/launchroom-deploy.tar.gz -C /opt/bundle-1.0.0
in_vps docker run -d --name e2e-releases --network host -v /srv:/srv:ro --entrypoint frankenphp "$d100" \
	file-server --listen "$RELEASES" --root /srv >/dev/null
retry 60 in_vps wget -q -O /dev/null "http://$RELEASES/releases/download/v1.1.0/launchroom-deploy.tar.gz.sha256" ||
	fail "the release base does not serve the bundles"
ok "bundles signed and served at http://$RELEASES/releases"

step "installing 1.0.0 (install.sh --bundle, digest-pinned images)"
docker exec -w /root "$VPS" sh /opt/bundle-1.0.0/install/install.sh --bundle /opt/bundle-1.0.0 \
	--domain "$DOMAIN" --no-public-ip-detect >"$WORK/install.log" 2>&1 || { cat "$WORK/install.log"; fail "install.sh failed"; }
retry 120 sh -c "docker exec -w $LR $VPS docker compose exec -T postgres psql -U launchroom -d launchroom -tAc \"SELECT status FROM servers WHERE is_control_plane\" | grep -qx online" ||
	fail "control-plane server is not online"
[ "$(in_lr docker compose exec -T dashboard php artisan tinker --execute='echo config("launchroom.version");')" = 1.0.0 ] || fail "the dashboard is not 1.0.0"
retry 60 sh -c "[ \"\$(docker exec -w $LR $VPS docker compose exec -T postgres psql -U launchroom -d launchroom -tAc 'SELECT daemon_version FROM servers WHERE is_control_plane')\" = 1.0.0 ]" ||
	fail "launchroomd is not 1.0.0"
# edge_caddy REF: the control-plane server's edge Caddy runs REF (the release's pin).
edge_caddy() { [ "$(docker exec "$VPS" docker inspect lr-system-caddy --format '{{.Config.Image}}' 2>/dev/null)" = "$1" ]; }
retry 120 edge_caddy "$c100" || fail "the edge Caddy does not run the 1.0.0 image $c100"
pub="$(sed 's/$/\\n/' "$WORK/release.pub" | tr -d '\n')"
in_vps sh -c "printf '%s\n' '{\"releaseBase\": \"http://$RELEASES/releases\", \"publicKey\": \"$pub\", \"allowInsecureReleaseBase\": true}' >$LR/data/daemon/trust.json"
# The guarded update supervisor re-verifies against its own copy outside
# launchroomd's data folder (docs/09 §6), so the test pin goes there too.
in_vps cp $LR/data/daemon/trust.json $LR/guard/trust.json
# static_mounted: Caddy mounts lr-system-static read-only at /srv/launchroom/static.
static_mounted() {
	[ "$(in_vps docker inspect lr-system-caddy --format '{{range .Mounts}}{{if eq .Destination "/srv/launchroom/static"}}{{.Name}} {{.RW}}{{end}}{{end}}' 2>/dev/null)" = "lr-system-static false" ]
}
edge_static() { psql "SELECT (daemon_features::jsonb ? 'edgeStatic')::text FROM servers WHERE is_control_plane" | grep -qx true; }
# storage_feature: the server can have storages; mount_table: its guard can read the mount table.
storage_feature() { psql "SELECT (daemon_features::jsonb ? 'storage')::text FROM servers WHERE is_control_plane" | grep -qx true; }
mount_table() {
	[ "$(in_vps docker inspect "$(in_vps docker ps -q --filter label=com.docker.compose.service=dockerd-guard)" \
		--format '{{range .Mounts}}{{if eq .Destination "/host/mountinfo"}}{{.Source}} {{.RW}}{{end}}{{end}}' 2>/dev/null)" = "/proc/1/mountinfo false" ]
}
! storage_feature || fail "1.0.0 (its guard has no mount table) says it can have storages"
! mount_table || fail "1.0.0's guard already has the mount table"
! edge_static || fail "1.0.0 (no static volume in its compose files) announces edgeStatic"
ok "1.0.0 installed and online, edge Caddy on the 1.0.0 pin, no static sites yet; data/daemon/trust.json and guard/trust.json pin the test key and release base"

step "owner, recovery passphrase and control-plane backup destination (S3 on $S3_NET)"
docker rm -f -v "$S3" >/dev/null 2>&1 || true
docker network rm "$S3_NET" >/dev/null 2>&1 || true
docker network create --label launchroom.dev=true "$S3_NET" >/dev/null
docker run -d --name "$S3" --label launchroom.dev=true --network "$S3_NET" \
	-e ROOT_ACCESS_KEY="$S3_KEY" -e ROOT_SECRET_KEY="$S3_SECRET" \
	--mount type=volume,dst=/data,volume-label=launchroom.dev=true "$LR_VERSITYGW_IMAGE" posix /data >/dev/null
docker network connect "$S3_NET" "$VPS"
s3_ip="$(docker inspect -f "{{(index .NetworkSettings.Networks \"$S3_NET\").IPAddress}}" "$S3")"
token="$(in_lr docker compose exec -T dashboard php artisan launchroom:setup-token --plain)"
# shellcheck disable=SC2016 # PHP code
in_lr docker compose exec -T -e E2E_SETUP_TOKEN="$token" -e E2E_S3_ENDPOINT="http://$s3_ip:7070" \
	-e E2E_S3_BUCKET="$S3_BUCKET" -e E2E_S3_KEY="$S3_KEY" -e E2E_S3_SECRET="$S3_SECRET" \
	dashboard php artisan tinker --no-interaction --execute='
		$actor = App\Data\Audit\AuditActor::system();
		$owner = app(App\Actions\Instance\CreateInstanceOwner::class)->handle(new App\Data\Instance\CreateOwnerData(getenv("E2E_SETUP_TOKEN"), "E2E Owner", "owner@e2e.test", "e2e-owner-password-1234"), $actor);
		app(App\Actions\Projects\CreateProject::class)->handle($owner->refresh()->currentTeam, new App\Data\Projects\CreateProjectData("update-e2e"), $actor);
		app(App\Actions\Backups\SetRecoveryPassphrase::class)->handle("e2e update passphrase ".time(), $actor);
		// The test storage has no certificate; an install refuses plain http (docs/14 §3).
		config(["launchroom.backups.insecure_hosts" => [parse_url(getenv("E2E_S3_ENDPOINT"), PHP_URL_HOST)]]);
		app(App\Actions\Backups\CreateBackupDestination::class)->handle(null, new App\Data\Backups\BackupDestinationInput(name: "e2e", endpoint: getenv("E2E_S3_ENDPOINT"), bucket: getenv("E2E_S3_BUCKET"), accessKeyId: getenv("E2E_S3_KEY"), secretAccessKey: getenv("E2E_S3_SECRET"), allowPrivateNetwork: true), $owner, $actor);
		echo "e2e-fixtures-created\n";' >"$WORK/tinker.log" 2>&1 || { cat "$WORK/tinker.log"; fail "could not create the fixtures"; }
grep -q e2e-fixtures-created "$WORK/tinker.log" || { cat "$WORK/tinker.log"; fail "the fixture script did not finish"; }
project="$(psql "SELECT public_id FROM projects WHERE name = 'update-e2e'")"
ok "owner, project $project and destination created"

# start_update VERSION DASHBOARD_IMAGE DAEMON_IMAGE: what "Update now" on
# Settings → Updates does, with GitHub's Releases API faked in this process
# only (the release, its images.env asset behind a redirect to the storage
# host whose signed query string must arrive intact, like the real one).
start_update() {
	# shellcheck disable=SC2016 # PHP code
	in_lr docker compose exec -T -e E2E_VERSION="$1" -e E2E_DASHBOARD="$2" -e E2E_DAEMON="$3" \
		dashboard php artisan tinker --no-interaction --execute='
			$v = getenv("E2E_VERSION");
			$api = "https://api.github.com/repos/vantezzen/launchroom/releases";
			app()->instance(App\Contracts\DnsResolver::class, new class implements App\Contracts\DnsResolver { public function resolve(string $hostname): array { return ["140.82.121.6"]; } });
			Illuminate\Support\Facades\Http::fake([
				"$api/tags/v$v" => Illuminate\Support\Facades\Http::response(["tag_name" => "v$v", "name" => "launchroom $v", "body" => "## Faster deploys\n- e2e", "html_url" => "https://github.com/vantezzen/launchroom/releases/tag/v$v", "published_at" => now()->toIso8601String(), "draft" => false, "prerelease" => false, "assets" => [["name" => "images.env", "url" => "$api/assets/1"]]]),
				"$api/assets/1" => Illuminate\Support\Facades\Http::response("", 302, ["Location" => "https://release-assets.githubusercontent.com/e2e/1?sp=r&sig=e2e"]),
				"https://release-assets.githubusercontent.com/e2e/1?sp=r&sig=e2e" => Illuminate\Support\Facades\Http::response("LR_DASHBOARD_IMAGE=".getenv("E2E_DASHBOARD")."\nLR_DAEMON_IMAGE=".getenv("E2E_DAEMON")."\n"),
				"https://release-assets.githubusercontent.com/*" => Illuminate\Support\Facades\Http::response("signature missing", 403),
			]);
			$owner = App\Models\User::query()->where("email", "owner@e2e.test")->sole();
			$u = app(App\Actions\Updates\StartControlPlaneUpdate::class)->handle($owner, new App\Data\Updates\StartControlPlaneUpdateInput($v), App\Data\Audit\AuditActor::system());
			echo "e2e-update-started ".$u->public_id."\n";' >"$WORK/start.log" 2>&1 || { cat "$WORK/start.log"; fail "could not start the update to $1"; }
	grep -q e2e-update-started "$WORK/start.log" || { cat "$WORK/start.log"; fail "the update to $1 did not start"; }
}

# wait_update VERSION: waits until the update to VERSION is finished and prints its status.
wait_update() {
	start=$(date +%s)
	while :; do
		s="$(psql "SELECT status FROM control_plane_updates WHERE to_version = '$1' ORDER BY id DESC LIMIT 1" 2>/dev/null || true)"
		case "$s" in succeeded | failed | rolled_back) printf '%s' "$s"; return ;; esac
		[ $(($(date +%s) - start)) -lt 1500 ] || { printf 'timeout(%s)' "$s"; return; }
		sleep 5
	done
}

healthy() {
	wait_healthy launchroomd in_lr
	in_lr docker compose ps --format '{{.Service}} {{.State}} {{.Health}}' | while read -r service state health; do
		[ "$state" = running ] || fail "$service is $state ($1)"
		case "$service:$health" in
		*:healthy | scheduler: | zot:) ;;
		*) fail "$service health is '$health' ($1)" ;;
		esac
	done
}

# The owner's browser, as curl in the VPS: a cookie session against the
# dashboard behind Caddy (CSRF token from the XSRF-TOKEN cookie).
in_vps mkdir -p /root/e2e-http
owner_curl() {
	docker exec "$VPS" docker run --rm --user 0:0 --network host -v /root/e2e-http:/c --entrypoint curl "$d100" \
		-sk -o /c/body -w '%{http_code}' -c /c/jar -b /c/jar --resolve "$DOMAIN:443:127.0.0.1" "$@"
}
# shellcheck disable=SC2016 # awk program
xsrf() { in_vps awk '$6 == "XSRF-TOKEN" { t = $7 } END { print t }' /root/e2e-http/jar | sed 's/%3D/=/g; s/%2F/\//g; s/%2B/+/g'; }
# owner_post PATH JSON: what a button on the Updates page sends; prints the HTTP status.
owner_post() {
	owner_curl -X POST -H "X-XSRF-TOKEN: $(xsrf)" -H 'Content-Type: application/json' -H 'Accept: text/html' \
		-H "Origin: https://$DOMAIN" -H "Referer: https://$DOMAIN/settings/updates" --data "$2" "https://$DOMAIN$1"
}
owner_login() {
	in_vps rm -f /root/e2e-http/jar
	owner_curl "https://$DOMAIN/login" >/dev/null
	code="$(owner_curl -X POST -H "X-XSRF-TOKEN: $(xsrf)" -H 'Content-Type: application/json' -H 'Accept: application/json' \
		-H "Origin: https://$DOMAIN" --data '{"email":"owner@e2e.test","password":"e2e-owner-password-1234"}' "https://$DOMAIN/login")"
	case "$code" in 200 | 204 | 302) ;; *) in_vps cat /root/e2e-http/body; fail "owner login answered $code" ;; esac
}
# hold_dump SECONDS: a session holds a table lock, so pg_dump (and with it
# the pre-upgrade backup) waits up to SECONDS. release_dump ends it early.
psql "CREATE TABLE IF NOT EXISTS e2e_slow (id int)" >/dev/null
dump_held() { [ "$(psql "SELECT count(*) FROM pg_locks l JOIN pg_class c ON c.oid = l.relation WHERE c.relname = 'e2e_slow' AND l.mode = 'AccessExclusiveLock' AND l.granted")" = 1 ]; }
hold_dump() {
	docker exec -d -w "$LR" "$VPS" docker compose exec -T postgres psql -U launchroom -d launchroom \
		-c "BEGIN; LOCK TABLE e2e_slow IN ACCESS EXCLUSIVE MODE; SELECT pg_sleep($1); COMMIT;"
	retry 30 dump_held || fail "could not lock e2e_slow"
}
release_dump() { psql "SELECT count(pg_terminate_backend(pid)) FROM pg_stat_activity WHERE query LIKE 'BEGIN; LOCK TABLE e2e_slow%'" >/dev/null; }
latest_update() { psql "SELECT $1 FROM control_plane_updates ORDER BY id DESC LIMIT 1"; }
latest_run() { psql "SELECT $1 FROM backup_runs WHERE subject = 'control_plane' ORDER BY id DESC LIMIT 1"; }
backup_running() { [ "$(psql "SELECT status FROM backup_runs WHERE subject = 'control_plane' AND reason = 'pre_upgrade' ORDER BY id DESC LIMIT 1")" = running ]; }

step "update 1.0.0 → 1.1.0, first attempt: the worker running the pre-upgrade backup dies"
hold_dump 600
start_update 1.1.0 "$d110" "$a110"
retry 120 backup_running || fail "the pre-upgrade backup did not start"
sleep 5
# A crash, not a graceful stop: the worker and its pg_dump | restic die at once.
in_lr docker compose kill horizon >/dev/null 2>&1
in_lr docker compose up -d horizon >/dev/null 2>&1
release_dump
dead_run="$(latest_run public_id)"
cancelled="$(latest_update public_id)"
ok "worker killed while $dead_run ran; nothing but the backup had started"
# No progress for the stall time (180 s): the page says so, the doctor offers the fix.
sleep 200
[ "$(latest_update status)" = backing_up ] || fail "the update is $(latest_update status), want backing_up"
in_lr docker compose exec -T dashboard php artisan launchroom:doctor --json >"$WORK/doctor.json" 2>/dev/null || true
if ! grep -q '"id":"update","title":"Update","status":"fail"' "$WORK/doctor.json" || ! grep -q '"fix":"cancel-update"' "$WORK/doctor.json"; then
	cat "$WORK/doctor.json"
	fail "the doctor does not offer to cancel the stalled update"
fi
ok "the update shows no progress and ./launchroom doctor offers --fix cancel-update"
owner_login
code="$(owner_post "/settings/updates/control-plane/$cancelled/cancel" '{}')"
[ "$code" = 302 ] || { in_vps cat /root/e2e-http/body; fail "Cancel update answered $code"; }
[ "$(latest_update status)" = cancelled ] || fail "the update is $(latest_update status) after Cancel, want cancelled"
[ "$(psql "SELECT status FROM backup_runs WHERE public_id = '$dead_run'")" = failed ] || fail "the dead backup run was not given up"
[ "$(psql "SELECT count(*) FROM daemon_tasks WHERE type = 'self_update'")" = 0 ] || fail "a self_update task exists after Cancel"
ok "cancelled from the dashboard; the dead backup was given up; nothing changed"

step "update 1.0.0 → 1.1.0, Try again from the dashboard with a backup slower than the old retry_after"
start=$(date +%s)
hold_dump 120
code="$(owner_post /settings/updates/control-plane "{\"version\":\"1.1.0\",\"retryOf\":\"$cancelled\"}")"
[ "$code" = 302 ] || { in_vps cat /root/e2e-http/body; fail "Try again answered $code"; }
[ "$(latest_update public_id)" != "$cancelled" ] || fail "Try again did not start a new update"
status="$(wait_update 1.1.0)"
[ "$status" = succeeded ] || {
	psql "SELECT status, error FROM control_plane_updates ORDER BY id"
	psql "SELECT status, error, progress FROM daemon_tasks WHERE type = 'self_update'"
	in_lr docker compose logs --tail 80 launchroomd
	fail "the update to 1.1.0 ended $status"
}
ok "succeeded in $(($(date +%s) - start)) s"
[ "$(psql "SELECT r.status || ' ' || r.reason FROM control_plane_updates u JOIN backup_runs r ON r.id = u.backup_run_id WHERE u.to_version = '1.1.0' AND u.status = 'succeeded'")" = "succeeded pre_upgrade" ] ||
	fail "no successful pre-upgrade backup recorded"
[ "$(psql "SELECT (extract(epoch FROM r.finished_at - r.started_at) > 90)::text FROM control_plane_updates u JOIN backup_runs r ON r.id = u.backup_run_id WHERE u.to_version = '1.1.0' AND u.status = 'succeeded'")" = true ] ||
	fail "the pre-upgrade backup was not slower than 90 s"
[ "$(psql "SELECT count(*) FROM failed_jobs WHERE payload LIKE '%RunControlPlaneUpdateJob%' OR payload LIKE '%RunControlPlaneBackupJob%'")" = 0 ] ||
	fail "an update or backup job failed (attempted too many times?)"
ok "pre-upgrade backup over 90 s succeeded before anything changed, no job failed"
healthy "after 1.1.0"
[ "$(in_lr docker compose exec -T dashboard php artisan tinker --execute='echo config("launchroom.version");')" = 1.1.0 ] || fail "the dashboard is not 1.1.0"
retry 120 sh -c "[ \"\$(docker exec -w $LR $VPS docker compose exec -T postgres psql -U launchroom -d launchroom -tAc 'SELECT daemon_version FROM servers WHERE is_control_plane')\" = 1.1.0 ]" ||
	fail "launchroomd does not report 1.1.0"
in_lr grep -qx "LR_DASHBOARD_IMAGE=$d110" .env || fail ".env does not pin the 1.1.0 dashboard"
[ "$(psql "SELECT public_id FROM projects WHERE name = 'update-e2e'")" = "$project" ] || fail "project $project is gone"
in_vps test ! -e "$LR/data/postgres/launchroom-pre-upgrade.dump" || fail "the pre-upgrade dump was left behind"
[ -z "$(in_vps docker ps -aq --filter label=launchroom.role=updater)" ] || fail "the update supervisor was left behind"
[ "$(psql "SELECT count(*) FROM audit_events WHERE action = 'instance.update_finished'")" -ge 1 ] || fail "the finished update was not audited"
retry 60 sh -c "docker exec $VPS docker run --rm --network host --entrypoint curl $d110 -fsk --resolve $DOMAIN:443:127.0.0.1 -o /dev/null https://$DOMAIN/up" ||
	fail "https://$DOMAIN/up is not served after the update"
retry 120 edge_caddy "$c110" || fail "the edge Caddy did not move to the 1.1.0 image $c110 (runs $(in_vps docker inspect lr-system-caddy --format '{{.Config.Image}}'))"
in_vps docker volume inspect lr-system-static >/dev/null 2>&1 || fail "the update did not create the lr-system-static volume"
retry 120 static_mounted || fail "the edge Caddy does not mount lr-system-static read-only after the update ($(in_vps docker inspect lr-system-caddy --format '{{json .Mounts}}'))"
retry 120 edge_static || fail "launchroomd 1.1.0 does not announce edgeStatic (its token isn't readable through Caddy's mount)"
in_lr grep -q '/proc/1/mountinfo:/host/mountinfo:ro' daemon-compose.yml || fail "the update did not bring the compose file with the mount table"
mount_table || fail "the guard does not mount the server's mount table read-only after the update"
retry 120 storage_feature || fail "launchroomd 1.1.0 does not say that the server can have storages"
ok "the server from before storages (D170) can have them now"
ok "dashboard and launchroomd run 1.1.0, edge Caddy on the 1.1.0 pin with the static volume mounted (edgeStatic), data kept, dump and supervisor cleaned up, audited, served through Caddy"

step "update 1.1.0 → 1.2.0 (broken release: rolled back)"
start=$(date +%s)
start_update 1.2.0 "$d120" "$a110"
status="$(wait_update 1.2.0)"
[ "$status" = rolled_back ] || {
	psql "SELECT status, error FROM control_plane_updates ORDER BY id"
	in_lr docker compose logs --tail 80 launchroomd
	fail "the broken update ended $status, want rolled_back"
}
ok "rolled back in $(($(date +%s) - start)) s: $(psql "SELECT error FROM control_plane_updates WHERE to_version = '1.2.0'")"
healthy "after the rollback"
[ "$(in_lr docker compose exec -T dashboard php artisan tinker --execute='echo config("launchroom.version");')" = 1.1.0 ] || fail "the dashboard is not back on 1.1.0"
in_lr grep -qx "LR_DASHBOARD_IMAGE=$d110" .env || fail ".env was not restored"
[ "$(psql "SELECT public_id FROM projects WHERE name = 'update-e2e'")" = "$project" ] || fail "project $project is gone after the rollback"
[ "$(psql "SELECT status FROM control_plane_updates WHERE to_version = '1.1.0' ORDER BY id DESC LIMIT 1")" = succeeded ] || fail "the database restore lost the earlier update"
retry 120 edge_caddy "$c110" || fail "the edge Caddy is not on the 1.1.0 image after the rollback"
ok "1.1.0 is back with its files, database and edge Caddy"

printf '\nPASS: stuck update cancelled and tried again from the dashboard; slow backup; control-plane update with backup, signed bundle and installer; broken release rolled back\n'
