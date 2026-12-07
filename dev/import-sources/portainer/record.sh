#!/bin/bash
# Records the Portainer API answers the importer reads into
# dashboard/tests/Fixtures/imports/portainer (make seed-import-sources SRC=portainer
# runs it after the seed): status, the token's user, environments, stacks and
# their files, and per environment the container list with one inspect per
# container and per image, through Portainer's Docker proxy (GET only).
set -euo pipefail
# shellcheck source=dev/import-sources/lib.sh
. /src/lib.sh

STATE="$STATE_DIR/portainer.env"
[ -f "$STATE" ] || die "not seeded yet (make seed-import-sources SRC=portainer)"
# shellcheck disable=SC1090
. "$STATE"
B=http://127.0.0.1:9000/api
get() { curl -fsS -H "X-API-Key: $PORTAINER_API_KEY" "$B$1"; }

rec_init portainer "X-API-Key: $PORTAINER_API_KEY" "$B"
rec system.status /system/status
rec users.me /users/me
rec endpoints /endpoints
rec stacks /stacks
for id in $(get /stacks | jq -r '.[].Id'); do
	name="$(get "/stacks/$id" | jq -r .Name)"
	rec "stack-file.$name" "/stacks/$id/file"
done
for eid in $(get /endpoints | jq -r '.[] | select(.Type == 1 or .Type == 2) | .Id'); do
	rec "containers.$eid" "/endpoints/$eid/docker/containers/json?all=1"
	# The containers outside Portainer's stacks (a stack's containers are read from its file).
	stacks="$(get /stacks | jq -c --argjson e "$eid" '[.[] | select(.EndpointId == $e) | .Name]')"
	for cid in $(get "/endpoints/$eid/docker/containers/json?all=1" | jq -r --argjson s "$stacks" '.[] | select((.Labels["io.portainer.server"] // "") == "" and ((.Labels["com.docker.compose.project"] // "") as $p | $s | index([$p]) | not)) | .Id'); do
		inspect="$(get "/endpoints/$eid/docker/containers/$cid/json")"
		cname="$(jq -r '.Name | ltrimstr("/")' <<<"$inspect")"
		rec "container.$cname" "/endpoints/$eid/docker/containers/$cid/json"
		iid="$(jq -r .Image <<<"$inspect")"
		[ -e "$REC_RAW/image.${iid#sha256:}.json" ] || rec "image.${iid#sha256:}" "/endpoints/$eid/docker/images/$iid/json"
	done
done
rec_finish "$PORTAINER_API_KEY"
