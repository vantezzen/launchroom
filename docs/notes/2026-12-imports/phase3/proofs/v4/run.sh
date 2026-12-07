#!/bin/sh
# Proof V4 (p3h-design §7): launchroom's edge Caddy in standby on loopback
# issues certificates by DNS-01 and makes no HTTP-01 or TLS-ALPN-01 attempt;
# switching the listeners with one /load moves Caddy to :80/:443 without a
# restart, is refused while another program holds the port (the standby
# config keeps serving), reuses the standby certificate, and goes back.
#
# Everything runs on the host Docker, named launchroom-dev-v4-* and labelled
# launchroom.dev=true, on its own network; removed at the end (KEEP=1 keeps it).
# Pebble is the ACME CA; fakecf stands in for api.cloudflare.com (the real
# cloudflare module of launchroom-caddy talks to it; Caddy trusts its CA
# through SSL_CERT_FILE) and for the zone's DNS (Pebble validates against it;
# Caddy's propagation check is off because the stub has no NS records). Run from the repo root.
set -eu

CADDY_IMAGE="${CADDY_IMAGE:-launchroom-dev-e2e-caddy:test}"
PEBBLE=ghcr.io/letsencrypt/pebble@sha256:ddf230642b1a584f519f32e347de1b05a6e4c1f6c35c1863b33effeab5f78199
GO=golang:1.27
P=launchroom-dev-v4
NET=$P-net
VOL=$P-shared
HERE=docs/notes/2026-12-imports/phase3/proofs/v4
L="--label launchroom.dev=true"
COVERED=shop.v4.test
UNCOVERED=other.v4example.test
RL="$(mktemp)"

step() { printf '\n==> %s\n' "$*"; }
ok() { printf '    ok: %s\n' "$*"; }
fail() { printf '\nFAIL: %s\n' "$*" >&2; exit 1; }
retry() { n=$1; shift; i=0; until "$@" >/dev/null 2>&1; do i=$((i + 1)); [ "$i" -lt "$n" ] || return 1; sleep 2; done; }

cleanup() {
	s=$?
	if [ "${KEEP:-0}" != 1 ]; then
		docker rm -f -v $P-oldproxy $P-caddy $P-fakecf $P-pebble >/dev/null 2>&1 || true
		docker volume rm $VOL >/dev/null 2>&1 || true
		docker network rm $NET >/dev/null 2>&1 || true
	fi
	exit "$s"
}
trap cleanup EXIT INT TERM

docker network create $L $NET >/dev/null
docker volume create $L $VOL >/dev/null

step "Pebble and fakecf (api.cloudflare.com and the test zones' DNS)"
docker run -d $L --name $P-fakecf --network $NET --network-alias api.cloudflare.com \
	-e GOTOOLCHAIN=local -e GOFLAGS=-buildvcs=false -e CA_OUT=/shared/cf-ca.pem \
	-v "$PWD/$HERE/fakecf:/src:ro" -v $VOL:/shared -w /src "$GO" go run main.go >/dev/null
dns_ip="$(docker inspect -f "{{(index .NetworkSettings.Networks \"$NET\").IPAddress}}" $P-fakecf)"
docker run -d $L --name $P-pebble --network $NET --network-alias pebble -e PEBBLE_VA_NOSLEEP=1 -e PEBBLE_AUTHZREUSE=0 \
	"$PEBBLE" -dnsserver "$dns_ip:53" >/dev/null
retry 60 docker exec $P-fakecf test -s /shared/cf-ca.pem || { docker logs $P-fakecf; fail "fakecf did not start"; }
docker cp $P-pebble:/test/certs/pebble.minica.pem - | docker exec -i $P-fakecf tar -x -C /shared
ok "pebble, fakecf (api.cloudflare.com, DNS at $dns_ip) up"

# render MODE: the config launchroomd would render (standby: loopback ports,
# certificate automation only for the DNS-covered host, by DNS-01 only).
render() {
	if [ "$1" = standby ]; then
		hp=18080 sp=18443 lh=127.0.0.1:18080 ls=127.0.0.1:18443
		auto='"automatic_https": {"disable_redirects": true, "disable_certificates": true},'
		tls='"certificates": {"automate": ["'$COVERED'"]},
		"automation": {"policies": [{"subjects": ["'$COVERED'"], "issuers": [{"module": "acme", "ca": "https://pebble:14000/dir",
			"trusted_roots_pem_files": ["/shared/pebble.minica.pem"],
			"challenges": {"http": {"disabled": true}, "tls-alpn": {"disabled": true},
				"dns": {"provider": {"name": "cloudflare", "api_token": "v4ProofToken0123456789abcdefghijKLMNOPQRS"}, "resolvers": ["'$dns_ip':53"], "propagation_timeout": -1}}}]}]}'
	else
		hp=80 sp=443 lh=:80 ls=:443
		auto='"automatic_https": {"disable_redirects": true},'
		tls='"automation": {"policies": [{"subjects": ["'$COVERED'"], "issuers": [{"module": "acme", "ca": "https://pebble:14000/dir",
			"trusted_roots_pem_files": ["/shared/pebble.minica.pem"]}]}]}'
	fi
	cat <<EOF
{"admin": {"listen": "127.0.0.1:2019"},
 "apps": {
  "http": {"http_port": $hp, "https_port": $sp, "servers": {
   "lr-https": {"listen": ["$ls"], $auto
     "routes": [{"match": [{"host": ["$COVERED", "$UNCOVERED"]}], "handle": [{"handler": "static_response", "body": "launchroom"}], "terminal": true}]},
   "lr-http": {"listen": ["$lh"],
     "routes": [{"handle": [{"handler": "static_response", "status_code": 308, "headers": {"Location": ["https://{http.request.host}{http.request.uri}"]}}]}]}}},
  "tls": {$tls}}}
EOF
}

step "Caddy (launchroom-caddy) in standby, a stand-in old proxy on :80 and :443"
render standby | docker exec -i $P-fakecf sh -c 'cat > /shared/standby.json'
docker run -d $L --name $P-caddy --network $NET -e SSL_CERT_FILE=/shared/cf-ca.pem -v $VOL:/shared \
	"$CADDY_IMAGE" caddy run --config /shared/standby.json >/dev/null
docker run -d $L --name $P-oldproxy --network container:$P-caddy busybox:1.37 \
	sh -c 'httpd -f -p 80 -h /tmp & httpd -f -p 443 -h /tmp & wait' >/dev/null
started="$(docker inspect -f '{{.State.StartedAt}}' $P-caddy)"
# listening PORT: a socket in LISTEN on PORT in Caddy's network namespace, with its address.
listening() { docker exec $P-caddy cat /proc/net/tcp /proc/net/tcp6 | awk -v p="$(printf ':%04X' "$1")" '$4 == "0A" && substr($2, length($2) - 4) == p { print $2 }'; }
retry 30 sh -c "docker exec $P-caddy cat /proc/net/tcp | grep -q ':480B '" || { docker logs $P-caddy; fail "Caddy is not listening on 18443"; }
[ "$(listening 18443)" = "0100007F:480B" ] || fail "18443 is not loopback-only: $(listening 18443)"
[ "$(listening 18080)" = "0100007F:46A0" ] || fail "18080 is not loopback-only: $(listening 18080)"
ok "Caddy listens on 127.0.0.1:18080 and 127.0.0.1:18443 only; the old proxy holds :80 and :443"

curl_in() { docker run --rm --network container:$P-caddy -v $VOL:/shared:ro --entrypoint curl launchroom-dev-e2e-dashboard:test "$@"; }
step "DNS-01 certificate in standby"
retry 60 sh -c "docker logs $P-caddy 2>&1 | grep -q 'certificate obtained successfully'" || { docker logs $P-caddy 2>&1 | tail -n 30; docker logs $P-fakecf; fail "no certificate in standby"; }
docker logs $P-caddy 2>&1 | grep -q '"challenge_type":"dns-01"' || fail "no dns-01 challenge in Caddy's log"
if docker logs $P-caddy 2>&1 | grep -Eq '"challenge_type":"(http-01|tls-alpn-01)"'; then fail "Caddy tried http-01 or tls-alpn-01 in standby"; fi
if docker logs $P-pebble 2>&1 | grep -Eiq 'http-01|tls-alpn-01'; then docker logs $P-pebble | grep -Ei 'http-01|tls-alpn-01'; fail "Pebble saw an http-01 or tls-alpn-01 attempt"; fi
if docker logs $P-caddy 2>&1 | grep -q "$UNCOVERED.*obtain\|obtain.*$UNCOVERED"; then fail "Caddy tried a certificate for the uncovered host"; fi
docker logs $P-fakecf 2>&1 | grep -q "POST dns_records type=TXT name=_acme-challenge.$COVERED" || { docker logs $P-fakecf; fail "the TXT record did not go through the cloudflare module"; }
issuer="$(curl_in -s --cacert /shared/pebble.minica.pem -o /dev/null -w '%{http_code}' --resolve $COVERED:18443:127.0.0.1 https://$COVERED:18443/ -k -v 2>&1 | sed -n 's/.*issuer: \(.*\)/\1/p' | head -n 1)"
case "$issuer" in *Pebble*) ;; *) fail "the standby edge does not serve the Pebble certificate (issuer: $issuer)" ;; esac
body="$(curl_in -sk --resolve $COVERED:18443:127.0.0.1 https://$COVERED:18443/)"
[ "$body" = launchroom ] || fail "the standby edge answered '$body'"
orders_before="$(docker logs $P-pebble 2>&1 | grep -c 'POST /order-plz\|/new-order\|NewOrder' || true)"
[ "$orders_before" -ge 1 ] || fail "Pebble's log shows no order (the order count below would prove nothing)"
ok "certificate for $COVERED by DNS-01 (issuer $issuer), served on 127.0.0.1:18443; no http-01/tls-alpn-01 attempt; nothing for $UNCOVERED"

step "Switch while the old proxy still holds the ports: refused, standby keeps serving"
render public | docker exec -i $P-fakecf sh -c 'cat > /shared/public.json'
if docker exec $P-caddy caddy reload --config /shared/public.json --force >"$RL" 2>&1; then fail "Caddy loaded :80/:443 while they were taken"; fi
grep -q 'address already in use' "$RL" || { cat "$RL"; fail "unexpected load error"; }
[ "$(curl_in -sk --resolve $COVERED:18443:127.0.0.1 https://$COVERED:18443/)" = launchroom ] || fail "the standby config stopped serving after the refused load"
ok "/load refused with 'address already in use'; 127.0.0.1:18443 still serves"

step "The user stops the old proxy, Switch now"
docker rm -f $P-oldproxy >/dev/null
docker exec $P-caddy caddy reload --config /shared/public.json --force >"$RL" 2>&1 || { cat "$RL"; fail "the switch load failed"; }
[ -n "$(listening 443)" ] && [ -n "$(listening 80)" ] || fail "Caddy does not listen on 80/443 after the switch"
[ -z "$(listening 18443)" ] && [ -z "$(listening 18080)" ] || fail "the standby ports are still open after the switch"
[ "$(docker inspect -f '{{.State.StartedAt}}' $P-caddy)" = "$started" ] || fail "Caddy restarted"
[ "$(curl_in -sk --resolve $COVERED:443:127.0.0.1 https://$COVERED/)" = launchroom ] || fail "443 does not serve after the switch"
issuer="$(curl_in -sk -v --resolve $COVERED:443:127.0.0.1 https://$COVERED/ 2>&1 | sed -n 's/.*issuer: \(.*\)/\1/p' | head -n 1)"
case "$issuer" in *Pebble*) ;; *) fail "the public edge does not serve the Pebble certificate (issuer: $issuer)" ;; esac
sleep 5
orders_after="$(docker logs $P-pebble 2>&1 | grep -c 'POST /order-plz\|/new-order\|NewOrder' || true)"
[ "$orders_after" = "$orders_before" ] || fail "the switch ordered a new certificate ($orders_before -> $orders_after)"
ok "one /load moved the listeners to :80/:443 (no restart, standby ports closed); the standby certificate is reused, no new order"

step "Switch back"
docker exec $P-caddy caddy reload --config /shared/standby.json --force >"$RL" 2>&1 || { cat "$RL"; fail "the switch-back load failed"; }
[ -z "$(listening 443)" ] && [ -z "$(listening 80)" ] || fail "80/443 still open after switching back"
docker run -d $L --name $P-oldproxy --network container:$P-caddy busybox:1.37 sh -c 'httpd -f -p 80 -h /tmp & httpd -f -p 443 -h /tmp & wait' >/dev/null
retry 10 sh -c "docker exec $P-caddy cat /proc/net/tcp /proc/net/tcp6 | grep -q ':01BB 00000000:0000 0A\|:01BB 00000000000000000000000000000000:0000 0A'" || fail "the old proxy could not take 443 again"
[ "$(curl_in -sk --resolve $COVERED:18443:127.0.0.1 https://$COVERED:18443/)" = launchroom ] || fail "standby does not serve after switching back"
[ "$(docker inspect -f '{{.State.StartedAt}}' $P-caddy)" = "$started" ] || fail "Caddy restarted"
ok "back on loopback, 80/443 free for the old proxy again, no restart"
rm -f "$RL"
printf '\nPASS: V4\n'
