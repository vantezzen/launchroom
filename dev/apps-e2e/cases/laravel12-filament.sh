# Laravel 12 + Filament v4 panel + Horizon, with Postgres. The
# duplicate-route branch has two routes with one name, which `route:cache`
# refuses.
# shellcheck shell=sh disable=SC2034
GAPS="G60 G30 G64"
DATABASE=1
DB_STYLE=laravel

uncached_starts() { # the branch deploys green and serves its routes uncached
	deploy_branch duplicate-route && code_is 200 "$BRANCH_HOST" /about-us
}

check_main() {
	expect G60 "the image has intl and pcntl (deploy green) and /admin/login answers 200" code_is 200 "$APP" /admin/login
	todo G30 "Horizon runs as its own process" "needs a dev import with the suggested processes"
	todo G30 "a 20 s job survives a redeploy" "needs the Horizon process and a job endpoint (probe)"
	expect G64 "an app whose routes can't be cached still starts (uncached)" uncached_starts
}

check_preview() {
	expect G60 "/admin/login answers 200 in the preview" code_is 200 "$PREVIEW" /admin/login
}
