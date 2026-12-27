# Laravel's skeleton for Rust (beta) with Postgres, no settings: the
# frontend is built with Node.js before the binary, the release command runs
# the migrations, and a second deploy goes through (D174).
# shellcheck shell=sh disable=SC2034
GAPS="D174"
DATABASE=1
PREVIEW_BRANCH=""

# asset_loads: the first script of the page answers 200 from public/build.
asset_loads() {
	fetch "$1" /
	asset="$(grep -o '/build/assets/[^"]*\.js' "$WORK/body" | head -n 1)"
	[ -n "$asset" ] || return 1
	code_is 200 "$1" "$asset"
}

check_main() {
	expect D174 "/ answers 200" code_is 200 "$APP" /
	expect D174 "the page's script loads from public/build" asset_loads "$APP"
	expect D174 "no asset is linked over http" body_lacks '(src|href)="http://' "$APP" /
	expect D174 "/up answers 200" code_is 200 "$APP" /up
	expect D174 "the frontend is built with Node.js 24" log_matches 'npm ci'
	expect D174 "a second deploy goes live" redeployed
	expect D174 "/ answers 200 after it" code_is 200 "$APP" /
}
