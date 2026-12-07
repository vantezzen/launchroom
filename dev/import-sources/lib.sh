#!/bin/bash
# Shared helpers of the import-source scripts. They run INSIDE an import-source
# container (docker exec), against its nested Docker, never the host's.

log() { printf '[%s] %s\n' "${SRC_KIND:-src}" "$*"; }
die() { log "error: $*" >&2; exit 1; }

# preload REF: pull a pinned image (tag@sha256:digest) and tag it with its tag,
# so a platform that references the tag finds the pinned image locally. When
# Docker Hub refuses (its anonymous pull limit), the same digest comes from a
# mirror: mirror.gcr.io for Docker Hub images, ghcr.io for Coolify's.
preload() {
	local ref=$1 name digest mirror
	case "$ref" in *@sha256:*) ;; *) die "not pinned by digest: $ref" ;; esac
	if docker image inspect "$ref" >/dev/null 2>&1 || docker pull -q "$ref" >/dev/null 2>&1; then
		docker tag "$ref" "${ref%@*}"
		return
	fi
	name="${ref%%@*}" digest="${ref#*@}"
	name="${name%:*}"
	case "$name" in
		coollabsio/*) mirror="ghcr.io/$name" ;;
		*/*/*) die "pull failed: $ref" ;;
		*/*) mirror="mirror.gcr.io/$name" ;;
		*) mirror="mirror.gcr.io/library/$name" ;;
	esac
	log "Docker Hub refused $ref; pulling the same digest from $mirror"
	docker pull -q "$mirror@$digest" >/dev/null || die "pull failed: $ref (and $mirror@$digest)"
	docker tag "$mirror@$digest" "${ref%@*}"
}

# wait_for TIMEOUT_SECONDS DESCRIPTION COMMAND...: retry COMMAND every 2 s.
wait_for() {
	local timeout=$1 what=$2
	shift 2
	local start=$SECONDS
	until "$@" >/dev/null 2>&1; do
		[ $((SECONDS - start)) -lt "$timeout" ] || die "timed out after ${timeout}s waiting for $what"
		sleep 2
	done
}

# The git-ignored state of the seeds (API tokens, generated ids).
STATE_DIR=/src/.state
mkdir -p "$STATE_DIR"
chmod 700 "$STATE_DIR"

# --- Fixture recording (record.sh) -----------------------------------------
# rec_init KIND AUTH_HEADER BASE_URL; rec NAME PATH; rec_finish TOKEN.
# Raw responses go to a temp dir; rec_finish scrubs them into
# /fixtures/KIND (dashboard/tests/Fixtures/imports/KIND) with manifest.json,
# the request -> file index the reader contract tests replay.
# REC_EXTRA (an array, optional) adds curl arguments to every request
# (CapRover's x-namespace header).
rec_init() {
	REC_KIND=$1 REC_AUTH=$2 REC_BASE=$3
	[ -n "${REC_EXTRA+x}" ] || REC_EXTRA=()
	REC_RAW="$(mktemp -d)"
	: > "$REC_RAW/.manifest"
}

# rec NAME PATH: GET PATH (with query) and keep the body as NAME.json, or as
# NAME.txt when it is not JSON (Coolify's /version answers plain text).
rec() {
	local name=$1 path=$2 code file
	code="$(curl -sS -o "$REC_RAW/$name.json" -w '%{http_code}' -H "$REC_AUTH" -H 'accept: application/json' "${REC_EXTRA[@]}" "$REC_BASE$path")"
	[ "$code" = 200 ] || die "GET $path answered $code: $(head -c 300 "$REC_RAW/$name.json")"
	file="$name.json"
	if ! jq -e . "$REC_RAW/$file" >/dev/null 2>&1; then
		file="$name.txt"
		mv "$REC_RAW/$name.json" "$REC_RAW/$file"
	fi
	jq -cn --arg p "$path" --arg f "$file" '{method:"GET",path:$p,file:$f}' >> "$REC_RAW/.manifest"
}

# rec_post NAME PATH JSON: POST JSON to PATH without the auth header (a
# sign-in) and keep the answer as NAME.json, recorded as a POST.
rec_post() {
	local name=$1 path=$2 body=$3 code
	code="$(curl -sS -o "$REC_RAW/$name.json" -w '%{http_code}' -H 'content-type: application/json' -H 'accept: application/json' "${REC_EXTRA[@]}" -d "$body" "$REC_BASE$path")"
	[ "$code" = 200 ] || die "POST $path answered $code"
	jq -cn --arg p "$path" --arg f "$name.json" '{method:"POST",path:$p,file:$f}' >> "$REC_RAW/.manifest"
}

# The fake values the seeds set (topology.sh, the dev S3 keys) stay as they
# are, so link inference by matching credentials stays testable. Everything
# else that looks secret becomes "scrubbed-<n>", the same <n> for the same
# value in every file.
rec_finish() {
	local token=$1 out="/fixtures/$REC_KIND" keep secrets
	keep="$(sed -n 's/^[A-Z_]*=//p' /src/topology.sh | jq -Rn '[inputs] + ["launchroom-dev","launchroom-dev-secret"]')"
	secrets="$(jq -n --arg token "$token" --argjson keep "$keep" '
		def secretkey: test("(token|secret|password|passwd|private_?key|api_?key|webhook)"; "i") and (test("^(is_|has_|use_|show_|enable)"; "i") | not);
		def secretname: test("(PASS|SECRET|TOKEN|PRIVATE|_KEY$|^KEY$|APIKEY)"; "i");
		[inputs | .. | objects |
			(to_entries[] | select((.key | secretkey) and (.value | type) == "string") | .value),
			(select((.key | type) == "string" and (.key | secretname)) | (.value, .real_value) | select(type == "string")),
			(select((.key | type) == "string" and (.key | test("^[A-Za-z0-9_]+$") | not) and (.key | length) >= 16) | .key)
		] + [$token]
		| map(select(length >= 8 and (. as $v | $keep | index([$v]) | not)))
		# References (${VAR}, {{project.VAR}}) are not values.
		| map(select(test("^\\$\\{?[A-Za-z0-9_]+\\}?$") or test("\\{\\{") | not))
		| unique | to_entries | map({from: .value, to: "scrubbed-\(.key + 1)"})
	' "$REC_RAW"/*.json)"
	# Public IPv4 addresses (the platforms look up the host's own) become
	# documentation addresses (RFC 5737); private ones stay.
	secrets="$(jq -n --argjson s "$secrets" '
		[inputs | .. | strings | scan("(?<![0-9.])[0-9]{1,3}(?:\\.[0-9]{1,3}){3}(?![0-9.])")]
		| map(select(test("^(10|127|0)\\.|^192\\.168\\.|^169\\.254\\.|^172\\.(1[6-9]|2[0-9]|3[01])\\.|^203\\.0\\.113\\.") | not))
		| unique | to_entries | $s + map({from: .value, to: "203.0.113.\(.key + 10)"})
	' "$REC_RAW"/*.json)"
	mkdir -p "$out"
	find "$out" -maxdepth 1 \( -name "*.json" -o -name "*.txt" \) -delete # README.md stays
	for f in "$REC_RAW"/*.json; do
		jq --argjson s "$secrets" '
			walk(if type == "string" then (reduce $s[] as $p (.; split($p.from) | join($p.to))) else . end)
		' "$f" > "$out/$(basename "$f")"
	done
	for f in "$REC_RAW"/*.txt; do if [ -e "$f" ]; then cp "$f" "$out/"; fi; done
	jq -s --argjson s "$secrets" 'map(.path |= (reduce $s[] as $p (.; split($p.from) | join($p.to))))' "$REC_RAW/.manifest" > "$out/manifest.json"
	if grep -rqF -- "$token" "$out"; then die "the API token is still in $out"; fi
	chown -R "${LR_DEV_UID:-0}:${LR_DEV_GID:-0}" "$out"
	rm -rf "$REC_RAW"
	log "recorded $(jq length "$out/manifest.json") responses into dashboard/tests/Fixtures/imports/$REC_KIND ($(jq length <<<"$secrets") values scrubbed)"
}
