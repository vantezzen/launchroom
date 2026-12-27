#!/bin/sh
# End-to-end test of importing a plain Docker host on the same server
# (`make test-install-docker-host`, D141, D142, D143; docs/25 §2.6, §4.6).
#
# A privileged docker:dind container plays a VPS that already runs apps with
# plain `docker compose`: a Compose project "shop" with an app container, a
# Postgres with known rows, a Redis with known keys and a named volume with
# known files, plus a stand-in proxy container holding ports 80 and 443.
# Then:
#   1. install.sh --side-by-side: launchroom installs beside the proxy, with
#      dockerd-guard, in standby.
#   2. ./launchroom host-inspection on --volumes: the host switch;
#      launchroomd announces hostInspection, importRelay, foreignVolumeCopy.
#   3. The import through the dashboard's Actions (the web flow's own
#      Actions; docker hosts have no public API yet): connect the server as
#      a Docker host, the host_inspection task reads it, choose "shop",
#      answer the questions (the Redis keys copied, the volume copied from
#      the server with its name typed), stop the foreign app, start.
#   4. Postgres through the relay: row counts equal. Redis through the
#      relay: the keys arrive. The volume as a stopped-source copy:
#      checksums equal, the foreign volume unchanged and unlabelled.
#   5. The side-by-side switch at the end: the proxy stops, Switch now, the
#      signed check passes, the server is public.
#
# Same images and rules as e2e-install.sh: everything on the host is named
# launchroom-dev-e2e-dh* and labelled launchroom.dev=true, no host ports, the
# VPS is removed at the end (KEEP=1 keeps it; SKIP_BUILD=1 reuses the
# dashboard and caddy images). Run from the repo root.
set -eu

# shellcheck source=deploy/test/lib.sh
. deploy/test/lib.sh

VPS=launchroom-dev-e2e-dh-vps
DASHBOARD_IMAGE=launchroom-dev-e2e-dashboard:test
DAEMON_IMAGE=launchroom-dev-e2e-daemon:test
CADDY_IMAGE=launchroom-dev-e2e-caddy:test
DOMAIN=test.localhost
LR=/root/launchroom
SHOP=/srv/shop
OLD=old-proxy
OWNER_EMAIL=owner@e2e.test
OWNER_PASSWORD="e2e-owner-password-1234"

in_vps() { docker exec "$VPS" "$@"; }
in_lr() { docker exec -w "$LR" "$VPS" "$@"; }
psql() { in_lr docker compose exec -T postgres psql -U launchroom -d launchroom -tAc "$1"; }
# tinker PHP: runs PHP in the dashboard with $owner, $server (the control-plane server), $team and $actor.
tinker() {
	# shellcheck disable=SC2016 # PHP code: its $variables are PHP's
	in_lr docker compose exec -T dashboard php artisan tinker --no-interaction --execute='
		$owner = App\Models\User::query()->where("email", "'"$OWNER_EMAIL"'")->firstOrFail();
		$server = App\Models\Server::query()->where("is_control_plane", true)->sole();
		$team = App\Models\Team::query()->findOrFail($server->team_id);
		$actor = App\Data\Audit\AuditActor::user($owner);
		'"$1"
}
vps_curl() { in_vps docker run --rm --network host --entrypoint curl "$DASHBOARD_IMAGE" "$@"; }
listening() { in_vps cat /proc/net/tcp /proc/net/tcp6 | awk -v p="$(printf ':%04X' "$1")" '$4 == "0A" && substr($2, length($2) - 4) == p { print $2 }'; }
run_status() { psql "SELECT status FROM import_runs WHERE public_id = '$RUN'"; }
items() { psql "SELECT kind || ' ' || key || ' ' || coalesce(step, '') || ' ' || status || ': ' || coalesce(message, '') FROM import_run_items WHERE import_run_id = (SELECT id FROM import_runs WHERE public_id = '$RUN') ORDER BY id"; }
# files VOLUME: every file's checksum, owner and mode in a volume, read-only.
# shellcheck disable=SC2016 # expanded inside the container
files() { in_vps docker run --rm -v "$1:/v:ro" "$LR_BUSYBOX_IMAGE" sh -c 'cd /v && find . -type f | sort | while read -r f; do printf "%s %s\n" "$(sha256sum "$f" | cut -d" " -f1)" "$(stat -c "%u:%g %a %n" "$f")"; done'; }
# container SERVICE: the running launchroom container of the imported service
# that was the Compose service SERVICE (imported services keep the container's
# name, shop-SERVICE-1).
container() {
	id="$(psql "SELECT public_id FROM services WHERE name = 'shop-$1-1' ORDER BY id DESC LIMIT 1")"
	in_vps docker ps -q --filter "label=launchroom.service=$id" --filter label=launchroom.managed=true | head -n 1
}

TMP="$(mktemp -d)"
cleanup() {
	status=$?
	rm -rf "$TMP"
	if [ "${KEEP:-0}" = 1 ]; then
		echo "KEEP=1: leaving $VPS running (remove: docker rm -f -v $VPS)"
	else
		docker rm -f -v "$VPS" >/dev/null 2>&1 || true
	fi
	exit "$status"
}
trap cleanup EXIT INT TERM

build_images "$DASHBOARD_IMAGE" "$CADDY_IMAGE"

step "starting a VPS with apps under plain docker compose ($VPS)"
docker rm -f -v "$VPS" >/dev/null 2>&1 || true
docker run -d --name "$VPS" --hostname e2e-dh-vps --privileged \
	--label launchroom.dev=true \
	--mount type=volume,dst=/var/lib/docker,volume-label=launchroom.dev=true \
	"$LR_DIND_IMAGE" >/dev/null
retry 60 in_vps docker info || fail "the VPS's Docker daemon did not start"
for image in "$LR_BUSYBOX_IMAGE" "$LR_SRC_POSTGRES_IMAGE" "$LR_SRC_REDIS_IMAGE"; do
	in_vps docker pull -q "$image" >/dev/null || fail "could not pull $image in the VPS"
done
# shellcheck disable=SC2016 # expanded inside the container
in_vps docker run -d --name "$OLD" --restart always -p 80:80 -p 443:443 "$LR_BUSYBOX_IMAGE" \
	sh -c 'mkdir -p /www && echo old-proxy >/www/index.html && { httpd -f -p 443 -h /www & httpd -f -p 80 -h /www; }' >/dev/null
in_vps mkdir -p "$SHOP"
docker exec -i "$VPS" sh -c "cat >$SHOP/compose.yml" <<EOF
name: shop
services:
  app:
    image: $LR_BUSYBOX_IMAGE
    command: ["sh", "-c", "while sleep 3600; do :; done"]
    environment:
      DATABASE_URL: postgres://shop:shop-pw-e2e@db:5432/shop
      REDIS_URL: redis://cache:6379
    volumes:
      - uploads:/data
    depends_on: [db, cache]
  db:
    image: $LR_SRC_POSTGRES_IMAGE
    environment:
      POSTGRES_USER: shop
      POSTGRES_PASSWORD: shop-pw-e2e
      POSTGRES_DB: shop
    volumes:
      - pgdata:/var/lib/postgresql/data
  cache:
    image: $LR_SRC_REDIS_IMAGE
volumes:
  uploads:
  pgdata:
EOF
in_vps docker compose -f "$SHOP/compose.yml" up -d --quiet-pull >/dev/null 2>&1 || fail "the foreign stack did not start"
retry 60 in_vps docker exec shop-db-1 pg_isready -U shop -d shop || fail "the foreign Postgres did not start"
in_vps docker exec shop-db-1 psql -q -U shop -d shop -c "
	CREATE TABLE customers (id serial PRIMARY KEY, name text NOT NULL);
	CREATE TABLE orders (id serial PRIMARY KEY, customer_id int REFERENCES customers, total numeric(10,2));
	INSERT INTO customers (name) SELECT 'customer ' || g FROM generate_series(1, 25) g;
	INSERT INTO orders (customer_id, total) SELECT 1 + g % 25, g * 1.5 FROM generate_series(1, 120) g;" ||
	fail "could not seed the foreign Postgres"
retry 30 in_vps docker exec shop-cache-1 redis-cli ping || fail "the foreign Redis did not start"
for i in 1 2 3 4 5 6 7 8 9 10 11 12; do in_vps docker exec shop-cache-1 redis-cli set "cart:$i" "items-$i" >/dev/null; done
# shellcheck disable=SC2016 # expanded inside the container
in_vps docker run --rm -v shop_uploads:/data "$LR_BUSYBOX_IMAGE" sh -c '
	mkdir -p /data/img /data/docs && echo hello >/data/hello.txt && head -c 300000 /dev/urandom >/data/img/blob.bin &&
	echo "private notes" >/data/docs/notes.txt && chown 1000:1000 /data/hello.txt && chmod 640 /data/docs/notes.txt'
files shop_uploads >"$TMP/foreign-before"
[ "$(wc -l <"$TMP/foreign-before" | tr -d ' ')" = 3 ] || fail "the foreign volume has these files: $(cat "$TMP/foreign-before")"
retry 30 sh -c "docker exec $VPS wget -qO- http://127.0.0.1/ | grep -qx old-proxy" || fail "the stand-in proxy does not answer"
ok "shop: app, Postgres (25 customers, 120 orders), Redis (12 keys), volume shop_uploads (3 files); $OLD on 80/443"

step "loading launchroom-caddy, building launchroomd with its digest (as a release does)"
docker save "$CADDY_IMAGE" | docker exec -i "$VPS" docker load -q
caddy_digest="$(digest_in "$VPS" "$CADDY_IMAGE")"
CADDY_REF="docker.io/library/${CADDY_IMAGE%%:*}@$caddy_digest"
load_storage_tools "$VPS"
STORAGE_DIGEST="$(digest_in "$VPS" "$STORAGE_TOOLS_NAME:test")"
build_daemon "$DAEMON_IMAGE" "$caddy_digest"
docker save "$DASHBOARD_IMAGE" "$DAEMON_IMAGE" | docker exec -i "$VPS" docker load -q
docker cp deploy "$VPS:/opt/bundle"
ok "images loaded, bundle copied to /opt/bundle"

step "install.sh --side-by-side --domain $DOMAIN (with dockerd-guard)"
docker exec -w /root -e LR_DASHBOARD_IMAGE="$DASHBOARD_IMAGE" -e LR_DAEMON_IMAGE="$DAEMON_IMAGE" -e LR_CADDY_IMAGE="$CADDY_REF" "$VPS" \
	sh /opt/bundle/install/install.sh --dir "$LR" --bundle /opt/bundle --domain "$DOMAIN" --no-public-ip-detect --side-by-side >"$TMP/install.log" 2>&1 ||
	{ cat "$TMP/install.log"; fail "install.sh --side-by-side failed"; }
wait_healthy launchroomd in_lr
retry 120 sh -c "docker exec -w $LR $VPS docker compose exec -T postgres psql -U launchroom -d launchroom -tAc \"SELECT status FROM servers WHERE is_control_plane\" | grep -qx online" ||
	fail "the server is not online: $(psql 'SELECT status FROM servers')"
in_lr docker compose ps --format '{{.Service}}' | grep -qx dockerd-guard || fail "dockerd-guard is not part of the install"
retry 60 sh -c "docker exec -w $LR $VPS docker compose logs launchroomd 2>&1 | grep -q 'firewall rules applied'" || fail "launchroomd did not apply its firewall"
ok "installed beside $OLD, launchroomd online behind dockerd-guard, firewall applied"

step "the owner"
token="$(in_lr docker compose exec -T dashboard php artisan launchroom:setup-token --plain)"
# shellcheck disable=SC2016 # PHP code: its $variables are PHP's
in_lr docker compose exec -T -e E2E_SETUP_TOKEN="$token" dashboard php artisan tinker --no-interaction --execute='
	app(App\Actions\Instance\CreateInstanceOwner::class)->handle(new App\Data\Instance\CreateOwnerData(getenv("E2E_SETUP_TOKEN"), "E2E Owner", "'"$OWNER_EMAIL"'", "'"$OWNER_PASSWORD"'"), App\Data\Audit\AuditActor::system());
	echo "owner-created\n";' | grep -q owner-created || fail "could not create the owner"
ok "created"

step "./launchroom host-inspection on --volumes: launchroomd announces reading, the relay and volume copies"
# shellcheck disable=SC2016 # PHP code: its $variables are PHP's
out="$(tinker 'try { app(App\Actions\Imports\ConnectDockerHost::class)->handle($team, new App\Data\Imports\Inputs\ConnectDockerHostData($server->public_id), $owner, $actor); echo "connected\n"; } catch (Throwable $e) { echo "refused: ", $e->getMessage(), "\n"; }')"
case "$out" in *refused:*"host-inspection on"*) ;; *) fail "connecting without the switch was not refused with the command: $out" ;; esac
in_lr ./launchroom host-inspection on --volumes >"$TMP/switch.log" 2>&1 || { cat "$TMP/switch.log"; fail "host-inspection on failed"; }
features() { psql "SELECT daemon_features::text FROM servers WHERE is_control_plane"; }
retry 240 sh -c "docker exec -w $LR $VPS docker compose exec -T postgres psql -U launchroom -d launchroom -tAc \"SELECT daemon_features::text FROM servers WHERE is_control_plane\" | grep -q foreignVolumeCopy" ||
	fail "launchroomd does not announce foreignVolumeCopy: $(features)"
for f in hostInspection importRelay foreignVolumeCopy; do features | grep -q "\"$f\"" || fail "launchroomd does not announce $f: $(features)"; done
ok "hostInspection, importRelay and foreignVolumeCopy announced"

step "import the server as a Docker host: the host_inspection task reads it"
# shellcheck disable=SC2016 # PHP code: its $variables are PHP's
RUN="$(tinker '$run = app(App\Actions\Imports\ConnectDockerHost::class)->handle($team, new App\Data\Imports\Inputs\ConnectDockerHostData($server->public_id), $owner, $actor); echo "run=", $run->public_id, "\n";' | sed -n 's/^run=//p')"
[ -n "$RUN" ] || fail "no import run"
retry 300 sh -c "[ \"\$(docker exec -w $LR $VPS docker compose exec -T postgres psql -U launchroom -d launchroom -tAc \"SELECT status FROM import_runs WHERE public_id = '$RUN'\")\" != discovering ]" ||
	fail "the reading did not finish: $(run_status)"
[ "$(run_status)" = planning ] || fail "the run is $(run_status) after reading: $(psql "SELECT error FROM import_runs WHERE public_id = '$RUN'" 2>/dev/null)"
# shellcheck disable=SC2016 # PHP code: its $variables are PHP's
tinker '
	$run = App\Models\Imports\ImportRun::query()->where("public_id", "'"$RUN"'")->sole();
	$inventory = app(App\Services\Imports\ImportVault::class)->inventory($run);
	foreach ($inventory->projects as $p) { echo "project=", $p->ref, " ", $p->name, "\n"; }' >"$TMP/projects"
cat "$TMP/projects"
shop_ref="$(sed -n 's/^project=\([^ ]*\) shop$/\1/p' "$TMP/projects")"
[ -n "$shop_ref" ] || fail "the Compose project shop was not found"
grep -q 'launchroom' "$TMP/projects" && fail "launchroom's own containers were read"
ok "read: $(grep -c '^project=' "$TMP/projects") projects, shop is $shop_ref"

step "choose shop, answer: copy the Redis keys, copy the volume from the server (name typed)"
# shellcheck disable=SC2016 # PHP code: its $variables are PHP's
tinker '
	$run = App\Models\Imports\ImportRun::query()->where("public_id", "'"$RUN"'")->sole();
	$run = app(App\Actions\Imports\SaveImportChoices::class)->handle($run, new App\Data\Imports\Inputs\SaveImportChoicesData(everything: false, projects: ["'"$shop_ref"'"]));
	foreach ($run->plan->questions as $q) {
		$answer = match ($q->type) {
			App\Enums\Imports\NeedsYouType::RedisData, App\Enums\Imports\NeedsYouType::PersistentRedis => new App\Data\Imports\Inputs\AnswerImportQuestionData($q->id, App\Enums\Imports\NeedsYouChoice::Copy),
			App\Enums\Imports\NeedsYouType::VolumeData => new App\Data\Imports\Inputs\AnswerImportQuestionData($q->id, App\Enums\Imports\NeedsYouChoice::CopyFromServer, text: $q->volume),
			App\Enums\Imports\NeedsYouType::ValueUnknown => new App\Data\Imports\Inputs\AnswerImportQuestionData($q->id, App\Enums\Imports\NeedsYouChoice::LeaveEmpty),
			App\Enums\Imports\NeedsYouType::ChooseServer => new App\Data\Imports\Inputs\AnswerImportQuestionData($q->id, App\Enums\Imports\NeedsYouChoice::UseServer, serverId: $server->public_id),
			default => null,
		};
		echo "question=", $q->id, " ", $q->type->value, " ", $q->volume ?? "-", " ", $answer?->choice->value ?? "unanswered", "\n";
		if ($answer !== null) { $run = app(App\Actions\Imports\AnswerImportQuestion::class)->handle($run, $answer); }
	}
	foreach ($run->refresh()->plan->data as $d) { echo "data=", $d->service, " ", $d->dumpEngine, " ", $d->path->value, "\n"; }
	foreach ($run->plan->volumes as $v) { echo "volume=", $v->mountPath, " ", $v->foreignVolume ?? "-", "\n"; }
	echo "canStart=", $run->plan->canStart() ? "yes" : "no", "\n";' >"$TMP/plan"
cat "$TMP/plan"
grep -q '^question=.* volume_data shop_uploads copy_from_server$' "$TMP/plan" || fail "no volume question offering the copy of shop_uploads"
grep -q '^question=.* redis_data - copy$' "$TMP/plan" || fail "no redis_data question answered with copy"
grep -q '^data=.* postgres same_host$' "$TMP/plan" || fail "Postgres is not copied through the relay"
grep -q '^data=.* redis same_host$' "$TMP/plan" || fail "Redis is not copied through the relay"
grep -q '^volume=/data shop_uploads$' "$TMP/plan" || fail "the volume is not copied from the server"
grep -q '^canStart=yes$' "$TMP/plan" || fail "the plan can't start"
ok "relay for Postgres and Redis, stopped-source copy for shop_uploads"

step "stop the foreign app (it uses the volume), then start the import"
in_vps docker compose -f "$SHOP/compose.yml" stop app >/dev/null 2>&1 || fail "could not stop the foreign app"
# shellcheck disable=SC2016 # PHP code: its $variables are PHP's
tinker '
	$run = App\Models\Imports\ImportRun::query()->where("public_id", "'"$RUN"'")->sole();
	app(App\Actions\Imports\StartImportRun::class)->handle($run, $owner, $actor); echo "started\n";' | grep -q started || fail "the import did not start"
since=$(date +%s)
while :; do
	s="$(run_status)"
	case "$s" in finished) break ;; finished_with_issues | cancelled | needs_you) items; fail "the import ended $s" ;; esac
	if [ $(($(date +%s) - since)) -gt 1200 ]; then items; fail "the import did not finish in 20 minutes ($s)"; fi
	sleep 10
done
items | sed 's/^/    /'
ok "finished in $(($(date +%s) - since)) s"

step "the data arrived: Postgres row counts, Redis keys, the volume's files"
db="$(container db)"
[ -n "$db" ] || fail "no running container of the imported db"
# The copy lands in the service's database, or in one named like the source's (several logical databases).
count() { in_vps docker exec "$db" sh -c "psql -U \"\$POSTGRES_USER\" -d \"\$POSTGRES_DB\" -tAc 'SELECT count(*) FROM $1' 2>/dev/null || psql -U \"\$POSTGRES_USER\" -d shop -tAc 'SELECT count(*) FROM $1'"; }
[ "$(count customers)" = 25 ] && [ "$(count orders)" = 120 ] || fail "row counts: customers $(count customers), orders $(count orders)"
[ "$(in_vps docker exec shop-db-1 psql -U shop -d shop -tAc 'SELECT count(*) FROM orders')" = 120 ] || fail "the source changed"
cache="$(container cache)"
[ -n "$cache" ] || fail "no running container of the imported cache"
keys="$(in_vps docker exec "$cache" sh -c 'command -v valkey-cli >/dev/null && valkey-cli dbsize || redis-cli dbsize')"
[ "$keys" = 12 ] || fail "the cache holds $keys keys, want 12"
[ "$(in_vps docker exec "$cache" sh -c 'command -v valkey-cli >/dev/null && valkey-cli get cart:7 || redis-cli get cart:7')" = items-7 ] || fail "cart:7 has another value"
app="$(container app)"
[ -n "$app" ] || fail "no running container of the imported app"
vol="$(in_vps docker inspect -f '{{range .Mounts}}{{if eq .Destination "/data"}}{{.Name}}{{end}}{{end}}' "$app")"
[ -n "$vol" ] && [ "$vol" != shop_uploads ] || fail "the imported app mounts '$vol'"
files "$vol" >"$TMP/copy"
diff "$TMP/foreign-before" "$TMP/copy" || fail "the copied files differ from the source"
files shop_uploads >"$TMP/foreign-after"
diff "$TMP/foreign-before" "$TMP/foreign-after" || fail "the foreign volume changed"
in_vps docker volume inspect -f '{{json .Labels}}' shop_uploads | grep -q 'launchroom' && fail "launchroom labelled the foreign volume"
[ -z "$(in_vps docker ps -aq --filter label=launchroom.helper=foreign-read)" ] || fail "a foreign-read helper was left"
in_vps docker compose -f "$SHOP/compose.yml" ps --status running --format '{{.Service}}' | sort | tr '\n' ' ' | grep -qx 'cache db ' || fail "the foreign db or cache stopped"
ok "customers 25, orders 120 (relay); 12 keys (relay); 3 files equal (stopped-source copy); shop_uploads unchanged and unlabelled"

step "the side-by-side switch: the old proxy stops, Switch now"
in_vps docker update --restart=no "$OLD" >/dev/null
in_vps docker stop "$OLD" >/dev/null
retry 180 sh -c "[ \"\$(docker exec -w $LR $VPS docker compose exec -T postgres psql -U launchroom -d launchroom -tAc \"SELECT bool_and((p->>'free')::bool) FROM servers, jsonb_array_elements(ingress_status->'standbyPorts') p WHERE is_control_plane\")\" = t ]" ||
	fail "launchroomd does not report 80 and 443 free"
# shellcheck disable=SC2016 # PHP code: its $variables are PHP's
tinker 'app(App\Actions\Servers\Ingress\SwitchServerIngress::class)->handle($server, $actor); echo "switching\n";' | grep -q switching || fail "Switch now failed"
retry 180 sh -c "[ \"\$(docker exec -w $LR $VPS docker compose exec -T postgres psql -U launchroom -d launchroom -tAc \"SELECT status FROM server_ingress_switches\")\" != switching ]" ||
	fail "the switch did not finish"
[ "$(psql "SELECT status FROM server_ingress_switches")" = public ] || fail "the switch was blocked: $(psql "SELECT last_error FROM server_ingress_switches")"
[ -n "$(listening 443)" ] || fail "nothing listens on 443 after the switch"
[ "$(vps_curl -sk --resolve "$DOMAIN:443:127.0.0.1" -o /dev/null -w '%{http_code}' "https://$DOMAIN/up")" = 200 ] || fail "https://$DOMAIN/up is not served on 443"
ok "public: launchroom serves 80/443"

printf '\nPASS: Docker host import on the same server (relay for Postgres and Redis, stopped-source volume copy), then the side-by-side switch\n'
