# Laravel 10 skeleton: no /up route. It defaults to MySQL (Laravel 11+
# default to SQLite), so it gets a database like an import suggests one;
# its composer.json asks for ^8.1, which builds on the newest supported PHP
# (D163).
# shellcheck shell=sh disable=SC2034
GAPS="G61 G65"
DATABASE=1
DB_STYLE=laravel

check_main() {
	expect G61 "/ answers 200 (health falls back to /)" code_is 200 "$APP" /
	todo G65 "scaling to 2 replicas warns about file sessions" "needs the scaling dialog's plan (dashboard only)"
}

check_preview() {
	expect G61 "/ answers 200 in the preview" code_is 200 "$PREVIEW" /
}
