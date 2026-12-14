# install.sh beside another platform whose proxy holds 80 and 443 (D141,
# docs/11 §2.1d). The last screen of such an install is finish_side_by_side
# (lib/install/finish.sh).

# detect_platform: which platform's proxy holds 80 or 443, from the names of
# the containers that publish them (PLATFORM: dokploy, coolify, caprover,
# easypanel or other; PLATFORM_NAME: its name, "" when unknown).
detect_platform() {
	PLATFORM_NAME=""
	command -v docker >/dev/null 2>&1 || return 0
	for port in 80 443; do
		for name in $(docker ps --filter "publish=$port" --format '{{.Names}}' 2>/dev/null | tr -cd 'A-Za-z0-9._\n-'); do
			case "$name" in
			dokploy-traefik*) PLATFORM=dokploy PLATFORM_NAME=Dokploy ;;
			coolify-proxy*) PLATFORM=coolify PLATFORM_NAME=Coolify ;;
			captain-nginx*) PLATFORM=caprover PLATFORM_NAME=CapRover ;;
			kamal-proxy*) PLATFORM=other PLATFORM_NAME=Kamal ;;
			traefik.*)
				if [ -n "$(docker ps -q --filter name=easypanel 2>/dev/null)" ]; then
					PLATFORM=easypanel PLATFORM_NAME=Easypanel
				fi
				;;
			esac
			[ -z "$PLATFORM_NAME" ] || return 0
		done
	done
}

# check_side_by_side: a side-by-side install needs a dashboard name of the
# user's own (certificates come by DNS-01 until the switch; an sslip.io name
# can't be validated that way) and warns about a swarm address pool that
# covers launchroom's environment range (launchroomd refuses an overlapping
# network; D141).
check_side_by_side() {
	[ "$SIDE_BY_SIDE" = 1 ] || return 0
	[ -n "$DOMAIN" ] || die "--side-by-side needs --domain with the dashboard's name, for example --domain launchroom.example.com. While the other proxy keeps ports 80 and 443, launchroom gets its certificates through your DNS provider, which only works for a domain you manage. Nothing was changed."
	case "$(docker info --format '{{.Swarm.LocalNodeState}}' 2>/dev/null)" in
	active | pending | locked) ;;
	*) return 0 ;;
	esac
	pools="$(docker info --format '{{range .Swarm.Cluster.DefaultAddrPool}}{{.}} {{end}}' 2>/dev/null || true)"
	case " $pools " in
	*" 10.0.0.0/8 "* | "  ") warn "this server is part of a Docker swarm. launchroom runs beside it and never joins or leaves it. The swarm hands out network ranges from ${pools:-10.0.0.0/8}, which covers launchroom's 10.231.0.0/16: launchroom refuses a network that overlaps one of the swarm's. If that happens, set LAUNCHROOM_ENVIRONMENT_RANGE in $DIR/.env to a free range." ;;
	esac
}
