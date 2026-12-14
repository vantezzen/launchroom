# `django-admin startproject` + gunicorn 23.0.0 in requirements.txt. gunicorn
# below 25 refuses to start on a CIDR in FORWARDED_ALLOW_IPS, so launchroom
# gives it the proxy's plain addresses (D154). The probe branch adds /probe/
# with gunicorn's wsgi.url_scheme.
# shellcheck shell=sh disable=SC2034
GAPS="D154"
PREVIEW_BRANCH=probe

check_main() {
	expect D154 "gunicorn 23 starts and /admin/login/ answers 200" code_is 200 "$APP" /admin/login/
	expect D154 "admin CSS is served" code_is 200 "$APP" /static/admin/css/base.css
}

check_preview() {
	expect D154 "gunicorn trusts the edge's address (wsgi.url_scheme is https)" json_value_is scheme https "$PREVIEW" /probe/
	expect D154 "a forged X-Forwarded-Proto from the visitor doesn't make it http" json_value_is scheme https "$PREVIEW" /probe/ -H 'X-Forwarded-Proto: http'
}
