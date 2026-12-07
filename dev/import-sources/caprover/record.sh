#!/bin/bash
# Records the CapRover API answers the importer reads into
# dashboard/tests/Fixtures/imports/caprover (make seed-import-sources SRC=caprover
# runs it after the seed): the sign-in, the system info, the projects and the
# app definitions, plus the answers to a wrong password and an ended session.
set -euo pipefail
# shellcheck source=dev/import-sources/lib.sh
. /src/lib.sh

STATE="$STATE_DIR/caprover.env"
[ -f "$STATE" ] || die "not seeded yet (make seed-import-sources SRC=caprover)"
# shellcheck disable=SC1090
. "$STATE"
B=http://127.0.0.1:3000/api/v2
token="$(curl -fsS -H 'x-namespace: captain' -H 'content-type: application/json' \
	-d "$(jq -n --arg p "$CAPROVER_PASSWORD" '{password:$p}')" "$B/login" | jq -r .data.token)"
[ -n "$token" ] || die "login failed"

REC_EXTRA=(-H 'x-namespace: captain')
rec_init caprover "x-captain-auth: $token" "$B"
rec_post login /login "$(jq -n --arg p "$CAPROVER_PASSWORD" '{password:$p}')"
rec system.info /user/system/info
rec projects /user/projects
rec appDefinitions /user/apps/appDefinitions
rec_finish "$token"

# The session token of the recorded sign-in differs from the one rec_finish
# scrubbed (each sign-in gets a new one): scrub it too.
out=/fixtures/caprover
login_token="$(jq -r .data.token "$out/login.json")"
case "$login_token" in scrubbed-*) ;; *) jq '.data.token = "scrubbed-session"' "$out/login.json" > "$out/login.json.tmp" && mv "$out/login.json.tmp" "$out/login.json" ;; esac
chown "${LR_DEV_UID:-0}:${LR_DEV_GID:-0}" "$out/login.json"
