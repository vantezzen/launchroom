# P3H: same-server installs, Docker hosts, object storage, Postgres replication

Status: **proposal for the owner** (design only, no code). Workstream P3H of imports phase 3 ([brief](brief.md)). Builds on D134 ([25](../../../25-imports.md)), D49 (dockerd-guard), D55 (data import and export), D56 (moves) and the research in [03-self-hosted-platforms.md](../03-self-hosted-platforms.md) §5, §7, §8.

Each topic has the problem, the options with their trade-offs (security first), a recommendation, the new rules and an implementation outline. §5 lists the owner decisions, §6 the order to build in, §7 what has to be proven in dev before building.

| Topic | Recommendation in one line |
|---|---|
| 1. Same-server installs | Install in **standby**: launchroom's Caddy listens only on loopback until the switch, the dashboard is reached through an SSH tunnel, the user stops the old proxy and launchroom takes 80/443 after a signed reachability check. Same-host data goes through a **relay** in launchroomd (no firewall exception), volumes through a **stopped-source, read-only copy** the user confirms by name. |
| 2. Plain Docker hosts | A typed `host_inspection` task with a read-only guard allow-list that returns **projections** of foreign objects, gated by a **host-local switch with an expiry**; env values sealed to a per-task key, never in logs. |
| 3. Object storage | A managed **Bucket** service (versitygw, pinned) as the general target, Supabase Storage into the template's own storage volume, a resumable typed `object_copy` task, and a URL **map plus read-only scan**, never an automatic rewrite. |
| 4. Postgres logical replication | **Not now.** Improve "Copy latest data" (measured window, parallel dump) instead; revisit for databases above roughly 20 GB. |

---

## 0. Facts from the code that drive this design

Checked on main at 00ce262:

1. **Egress order** (`daemon/internal/firewall/ruleset.go`, chain `egress`): same bridge, established, DNS, then drop metadata and mesh, drop every other launchroom bridge, drop `oifname "br-*"` and `docker0`, accept `LR_FIREWALL_ALLOW_PRIVATE`, drop RFC 1918 and other private ranges, accept the internet.
2. **Hairpin to a published port is dropped.** A workload or import throwaway that dials `<host address>:<published port>` gets DNATed by Docker (prerouting, priority -100) to the foreign container's IP before launchroom's `forward` hook (priority -10) sees it. The packet then leaves on `br-<foreign>` (dropped by the `br-*` rule) or, for Swarm services, on `docker_gwbridge` / the ingress sandbox (dropped by the RFC 1918 rule, since Docker's pools are private). A host-network listener (no DNAT) is dropped by chain `host` (only 53, 80, 443). So every same-host path is closed today, by design.
3. **`docker_gwbridge` is not matched by name.** Only the private-range rule catches it. A Swarm host with a non-private `default-addr-pool` would leak. Hardening item H1 in §1.9: add `oifname "docker_gwbridge" drop`.
4. **Host to container is unfiltered** (output hook). launchroomd (host network) can dial any container address on a local bridge, as Caddy does for upstreams.
5. **dockerd-guard refuses foreign objects** on inspect (`kindForeign` → `not managed`), filters container and volume lists to `launchroom.managed`, and leaves `/info`, `/system/df`, `/networks` (list) and `/images/{ref}/json` unfiltered. No Swarm route exists.
6. **Caddy's ports are render options** (`caddy.Options.HTTPPort/HTTPSPort`, set to 80/443 in `cmd/launchroomd/runtime.go`), listening on `:<port>`. A loopback listen address is a small render change.
7. **launchroomd already names who holds 80/443** (`ingress/caddy/diagnose.go`, `port_in_use` from `/proc/net/tcp*`, it runs with `pid: host`) and **never stops it**. The installer does the same before install (`check_ports`) and has `--skip-port-check` (dashboard only on `127.0.0.1:8000`).
8. **A signed reachability check exists**: every edge Caddy answers `/.well-known/launchroom/check/<nonce>` with an Ed25519 signature by the server's key (`EdgeReachability`, docs/05 §5). It proves that launchroom's Caddy, not someone else's proxy, answered.
9. **Loopback dashboard origins** are never redirected (docs/05 §4.1), which is what an SSH tunnel needs.
10. **Self-hosted Supabase** stores objects with `STORAGE_BACKEND: file` in its `files` volume and already serves the S3 protocol (`S3_PROTOCOL_ACCESS_KEY_*`) (`resources/templates/supabase.yaml`). The **versitygw template** (`posix /data`, pinned v1.9.0) is the only general S3 server launchroom ships.

---

## 1. Same-server installs

### 1.1 Problem

The owner, and many people moving off Dokploy, Coolify, CapRover or Easypanel, have one VPS. They want launchroom on that VPS, move the apps across, then remove the old platform. Four things collide:

- **Ports.** `dokploy-traefik`, `coolify-proxy`, `captain-nginx`, Easypanel's Traefik (and `kamal-proxy`) hold 80/443. launchroom's Caddy is a host-network system container that needs them. Only one can serve.
- **The dashboard** is published on `127.0.0.1:8000` and routed by Caddy. Without Caddy on 443 it has no public address.
- **Data.** The old databases sit on foreign bridges or Swarm overlays. launchroom's firewall closes every path from a workload to them (§0.2).
- **Swarm.** Dokploy, CapRover and Easypanel put the host in Swarm mode. launchroom must neither join nor leave it.

Constraints that hold throughout: launchroom never stops, changes, relabels, connects or removes a foreign container, volume, network or image; no SSH, no shell; the old platform keeps serving until the user switches.

### 1.2 Install mode

| Option | How | For | Against |
|---|---|---|---|
| A. Refuse (today) | `install.sh` stops when 80/443 are taken; `--skip-port-check` installs without a working edge | No new code | The edge stays broken, nothing guides the switch, apps can't be checked |
| B. Caddy on public high ports (8080/8443) until the switch | Edge serves the dashboard and apps on `:8443` | Apps reachable before the switch | No public certificate is possible on other ports (HTTP-01 is port 80 only, TLS-ALPN-01 port 443 only), so every host shows a certificate warning; apps that build absolute URLs break; a new public surface; teaches people to click through warnings |
| **C. Standby edge (recommended)** | The server keeps the edge role, but launchroomd renders Caddy on **loopback ports** (`127.0.0.1:18080`, `127.0.0.1:18443`) until the dashboard says "switch"; nothing listens publicly | No public surface, no certificate warnings, routes and the web firewall are already loaded and testable through loopback, certificates can be issued ahead with DNS-01 | Apps can't be opened in a browser before the switch without a tunnel (mitigated by the test request below and by a switch that undoes in seconds) |

**Recommendation: C.** The installer detects a known platform proxy on 80/443 and offers `--side-by-side` (asked interactively: "Dokploy's proxy holds ports 80 and 443. Install launchroom beside it and switch later? [Y/n]"). Without a known proxy the current refusal stays.

What standby means in detail:

- **NodeState**: `system.caddy.ingress: "standby" | "public"` (daemon feature `ingressStandby`). Older launchroomd ignores the field and binds 80/443, so the dashboard sends `standby` only to servers that announce the feature, and the installer installs a release that has it.
- **Caddy in standby** listens on `127.0.0.1:18080` / `127.0.0.1:18443` (local config `LR_INGRESS_STANDBY_PORTS`, refused below 1024 or on 2019 to 2024 and 5000). Redirects keep 443 (they are only seen after the switch).
- **No failed ACME attempts.** In standby, routes get certificates only from DNS-01 (when the team has a DNS provider for the zone) or Caddy's internal CA; HTTP-01 and TLS-ALPN-01 are never attempted (they would fail against the old proxy, count toward Let's Encrypt's failed-validation limit and put Caddy into back-off right before the switch).
- **Test request** (instead of opening the app in a browser): on the cutover page, "Check through launchroom" runs a typed request through the standby edge: launchroomd connects to `127.0.0.1:18443` with the route's SNI and `Host`, `GET /`, no redirects followed, 10 s, 256 KiB read, and reports status, content type, `<title>` (≤ 120 bytes, control characters stripped) and time. Same rules as `cert_retry`'s handshake (routed hosts only) and D139's bounded request. It proves routing, the web firewall, the app and its data in one step.
- **Advanced**: the docs explain browsing through the tunnel (`ssh -L 8443:127.0.0.1:18443` plus a hosts-file line). Not in the UI.

### 1.3 Reaching the dashboard before the switch

| Option | For | Against |
|---|---|---|
| **SSH tunnel to `127.0.0.1:8000` (recommended)** | Exists (`--skip-port-check`), no exposure, loopback origins are never redirected, everyone who ran `curl … \| sudo sh` already has SSH | One terminal command; `http://localhost` origin |
| High port with Caddy's internal CA, fingerprint printed by the installer | No tunnel | Certificate warning, a public admin surface on a self-signed certificate, passkeys can't be registered (browsers refuse WebAuthn on certificate errors) |
| High port with a real certificate through DNS-01 | Proper HTTPS | Needs a domain and a DNS provider token at install time, before the dashboard exists to store it |
| sslip.io on another port | No domain needed | Same as the internal CA: no ACME challenge can be answered on other ports |
| A route in the old proxy to launchroom | Proper HTTPS | A change in the old platform the user has to make by hand; the old proxy can't reach the host's loopback anyway |

**Recommendation: SSH tunnel only.** The installer's last screen prints:

```
launchroom runs beside Dokploy. Open the dashboard through an SSH tunnel:
  ssh -L 8000:127.0.0.1:8000 root@203.0.113.7
then visit http://localhost:8000/setup?token=…
```

Consequences to handle:

- `APP_URL` stays the final address (`https://<ip>.sslip.io` or `--domain`), so nothing changes at the switch.
- **Passkeys**: the relying party is `APP_URL`'s host, which doesn't match `localhost`, so registration fails in the browser. The dashboard hides "Add a passkey" and the two-factor card's passkey option while the request origin is loopback and the server is in standby ("Passkeys can be added once launchroom serves its own address").
- **Secure cookies over `http://localhost`**: Chrome and Firefox accept them on localhost; Safari's behaviour needs a test (§7, V3). If it fails, the session cookie drops `Secure` for loopback origins only.
- **GitHub webhooks and new servers**: `APP_URL` isn't served yet, so webhooks don't arrive (the existing `WebhookReachability` notice covers it) and **Add server** says "Switch this server first, or add the server after the switch". Manual deploys work.
- **Headscale**: unaffected (the mesh is off with one server).

### 1.4 The switch

Same host means DNS already points here. The switch is a port hand-over, not a DNS change, and it moves **every domain on the host at once** (one proxy can hold 80/443). The guided step lives on the import's cutover page and on the server page while it is in standby.

1. **Before**: every imported service is running and its test request passed (or the user ticks "Switch without checking"). Copy latest data runs here (§1.7) while the old apps are stopped or in maintenance.
2. **Stop the old proxy, in the old platform.** launchroom shows the platform's own way, never runs it. The platform comes from the import source; without one, from the port holder launchroomd reports (`docker-proxy` for a container, with the container name when host inspection is on, §2):

   | Platform | What the user does (to verify per platform, §7 V5) |
   |---|---|
   | Dokploy | `docker update --restart=no dokploy-traefik && docker stop dokploy-traefik`. The Dokploy panel on port 3000 keeps working by IP. |
   | Coolify | Servers → (this server) → Proxy → Stop. Coolify then doesn't start it again. |
   | CapRover | `docker service scale captain-nginx=0`. Check that CapRover doesn't scale it back up on its next start. |
   | Easypanel | Scale its Traefik service to 0. |
   | Anything else | The installer's existing message: who holds the port and the command that frees it. |

   The page says why the restart policy matters: after a reboot, whichever proxy binds first wins.
3. **launchroom notices.** launchroomd reports `Report.ingress.standby {ports: [{port, free, holder}]}` every heartbeat (from `/proc`, as `diagnose.go` does today). When 80 and 443 are free the step turns to **Switch now** (a button, never automatic: the user decides the moment).
4. **Switch now** sets `system.caddy.ingress = "public"`. launchroomd loads the config with `:80`/`:443` (one `/load`, no container restart) and certificates start (§1.5).
5. **Proof**: the dashboard runs the signed reachability check (§0.8) against the server's public address on port 80 and 443. Only a valid signature from this server's key counts, so a Swarm ingress rule or another proxy that still answers is caught ("Port 443 answers, but not from launchroom: something still forwards it, often a Docker swarm service"). Result `switched` or `switch_blocked` with that reason.
6. **Switch back** (shown for 7 days): sets `standby` again, Caddy returns to loopback within one pass, and the page tells the user to start the old proxy (`docker start dokploy-traefik`, Coolify: Proxy → Start). The old platform was never changed, so this is a full rollback.

Statuses on the server (`ServerIngressMode` enum with its own transition table): `standby → switching → public`, `switching → standby` (blocked or cancelled), `public → standby` (switch back). Audited: `server.ingress_switched`, `server.ingress_switched_back`.

### 1.5 Certificates and Let's Encrypt

- **With a DNS provider** for the zone (the existing DNS-01 providers): certificates are issued **in standby**, so the switch has no certificate gap. The cutover page shows "Certificates ready: 12 of 12".
- **Without**: Caddy requests certificates by HTTP-01 right after the switch, a few seconds per host. Custom domains use on-demand TLS (first request); the switch step then opens one TLS connection per routed host to `127.0.0.1:443` with its SNI (the `cert_retry` mechanism) so issuance doesn't wait for the first visitor.
- **Limits** (Let's Encrypt, [rate limits](https://letsencrypt.org/docs/rate-limits/), check before building): 50 new certificates per registered domain per 7 days; 300 new orders per account per 3 hours; 5 failed authorizations per hostname per account per hour. launchroom shares one ACME account per instance (docs/09 §7). The switch step counts the hosts per registered domain (public suffix aware) and:
  - above 40 for one registered domain: warns before the switch and recommends adding a DNS provider first, so the certificates are issued in standby over several days (one host can't keep half the domains on the old proxy);
  - above 250 hosts in total: issues in batches of 100 per 3 hours (on-demand hosts are throttled by launchroomd's ask endpoint).
- **Hosts whose DNS doesn't point here** (stale domains in the old platform): their DNS check is red on the cutover page and they are left out of the pre-issue step, so they don't burn failed authorizations.
- **Behind a CDN proxy** (Cloudflare orange cloud): HTTP-01 may meet an "Always use HTTPS" redirect. The page recommends DNS-01 for those zones.
- launchroom never reads the old proxy's certificates (`acme.json`, `/data/coolify/proxy`): they hold private keys in host files.

### 1.6 Swarm-mode hosts

launchroom works on a Swarm node without joining or leaving:

- The guard has no Swarm route; launchroom never calls `/swarm`, `/services`, `/tasks`, `/secrets` or `/configs`. Workload networks stay local bridges (the guard refuses other drivers).
- launchroomd reports `Report.host.swarm` (`inactive | active | manager`, from `/info`, already allowed). The server page shows "This server is part of a Docker swarm. launchroom runs beside it and never changes it."
- **Address pools**: Swarm hands out overlay subnets from `10.0.0.0/8` by default, which contains launchroom's `10.231.0.0/16` and `10.232.0.0/24`. Collisions are unlikely (overlays are allocated from `10.0.0.0` upward) but silent. launchroomd checks a new environment subnet against every network's IPAM in `GET /networks` (unfiltered) before creating it, and refuses with "10.231.4.0/24 overlaps the swarm network dokploy-network. Set LAUNCHROOM_ENVIRONMENT_RANGE." The installer warns when Swarm is active and `docker info` shows a default pool that covers the range.
- **Swarm ingress ports**: a Swarm service that publishes 80/443 in ingress mode intercepts traffic in Docker's NAT rules, even for local connections. The signed reachability check (§1.4 step 5) is what catches it.
- **Leaving the swarm** is the user's step after removing the old platform. The docs say what it deletes (the old platform's services, overlay networks and Docker secrets) and that launchroom doesn't need it.
- Hardening H1 (§0.3) closes `docker_gwbridge` by name.

### 1.7 Data on the same host

The import's data paths today: a connection URL the source opens to the internet, the source's S3 backup file, a pasted dump link, an upload. On the same host the first is blocked (§0.2) and exposing a database port to the internet to copy it across a loopback distance is the wrong trade.

| Option | How | Security | Works for | Verdict |
|---|---|---|---|---|
| a. Scoped, time-boxed firewall exception | `egress`: `ip saddr <throwaway> ip daddr <source IP> tcp dport <port> accept` before the `br-*` drop, removed after the task | Widens a workload bridge's egress; depends on a foreign IP that changes on restart; Docker's own inter-bridge isolation chains may drop it anyway (an nftables accept in launchroom's table can't override a drop in Docker's) | Bridge networks; not Swarm overlays (the host has no route into an overlay) | Reject |
| b. Hairpin through a published port | User publishes the DB port, the throwaway dials the host address | Dropped by launchroom (§0.2); needs (a) as well; the port is public meanwhile | Anything published | Reject |
| **c. Relay in launchroomd (recommended for databases)** | The throwaway joins a dedicated `lr-system-import` bridge whose gateway has one launchroomd listener for the task; launchroomd (host network) dials the source address and relays bytes | No change to workload egress; one listener, one destination, one task; the precedent is the build network's gateway port 5000 and the temporary database proxy | Bridges (container IP), Swarm tasks (their `docker_gwbridge` address, to verify, §7 V2), any port published on the host (`127.0.0.1:<port>`) | Build |
| d. Read-only copy of a foreign volume, source stopped | A never-started helper mounts the foreign volume read-only; launchroomd streams `GET /archive` into the target | A foreign object is referenced, never changed; needs the user's typed confirmation naming the volume, an audit entry, and guard rules that refuse volumes that bind host paths | Volumes, Redis/Valkey files (into P3D's RDB import), SQLite, uploads | Build, for non-database data and Redis |
| e. `docker exec pg_dump` in the foreign container | Consistent dump | Exec into a foreign container breaks the "no run command" posture (rejected by D55 for restores) | Databases | Reject |
| f. The old platform's S3 backup (exists) | `remote_file` from a presigned link | No new mechanism | Dokploy and Coolify with S3 backups configured | Keep as the first choice when present |

**Recommendation**: order per database (planner): (f) the source's S3 backup when it is recent, else (c) the relay, else upload. Per volume and persistent Redis: (d) with the source stopped, else upload. Never (a), (b) or (e). This makes the owner's Dokploy migration a matter of: turn on host inspection for a day (§2), import, copy, stop the old proxy, switch.

#### c. The import relay

- **Network**: one fixed bridge `lr-system-import` (default `10.232.2.0/24`, local config `LR_IMPORT_SUBNET`), created by launchroomd on demand like `lr-system-build`, joined only by import throwaways with a same-host source (`launchroom.helper=import`). The throwaway also joins the target database's environment network, as today.
- **nftables**: chain `import`, jumped from `forward` and `input` for `iifname <import bridge>`: established accept; `ip daddr <gateway> tcp dport <relay port> accept` (input only, the current task's port); drop. No DNS, no internet, no host port, no other bridge.
- **Relay**: launchroomd listens on `<gateway>:<random port>` for the task's lifetime, accepts connections only from the throwaway's address (checked before reading a byte, as temporary access does), dials exactly the resolved source, counts bytes, closes with the task. One import at a time per server (the heavy-backup slot).
- **Source resolution** happens in launchroomd, never in the dashboard: the spec names the source as `{container: {name | swarmService}, port}` or `{hostPort}`. launchroomd resolves it through host inspection (§2: container must be foreign, running, and the port in its exposed ports) to the container's address on a local bridge, else its `docker_gwbridge` address, or `127.0.0.1:<hostPort>`. It never accepts an IP from the spec, so a compromised control plane can't point the relay at the host's sshd, the metadata address or launchroom's own Postgres: those aren't foreign containers, and loopback ports are limited to ports a foreign container publishes (checked against its `PortBindings`).
- **URL**: the sealed `SOURCE_URL` keeps the source's user, password and database; launchroomd replaces host and port with the relay's before it sets `PGHOST`/`PGPORT` (or the MySQL/MongoDB equivalents). TLS is off by default on the relay hop (it never leaves the host); `sslmode` from the URL is kept when set.
- **Reach step**: the Dokploy, Coolify, CapRover and Portainer readers mark a database `sameHost: true` when the source panel's address resolves to one of the target server's public addresses (reported in `Report.host`). The planner then picks the relay instead of the `reach_database` question.

#### d. Stopped-source volume copy

- **Shape**: a helper `lr-xvol-<12 hex>` with `launchroom.helper=foreign-read`, the pinned volume-helper image, network `none`, cap-drop ALL, one volume at `/data` **read-only**, never started (the guard refuses the start, like volume helpers today). launchroomd reads `GET /containers/{id}/archive?path=/data`, converts it entry by entry with the D55 rules (no traversal, no devices, owners kept) and uploads it into the target's volume helper. The helper is removed afterwards (never with `v=1`).
- **Which volumes**: `local` driver, **no `DriverOpts`** (a local volume with `o=bind` and `device=/` would expose the host's root filesystem), not labelled `launchroom.*`, not of the install's compose project (`launchroom`, which holds the control plane's Postgres and keys) or launchroomd's own project. Enforced by the guard and by launchroomd.
- **Source stopped**: before and after the read, launchroomd lists the containers that use the volume (`GET /containers/json?filters={"volume":[name]}` through the foreign-read allow-list) and requires each to be not running with an unchanged `State.StartedAt`; a container that started meanwhile discards the copy ("dokploy-redis started during the copy. Stop it and copy again."). The UI names the containers to stop and where (the old platform's Stop button).
- **Confirmation**: the user types the volume's name. Audited `import.foreign_volume_copied` (server, volume name, size, containers, user). Disk check first: the volume's size from `/system/df?type=volume` plus 1 GiB free.
- **Bind mounts** (Easypanel database data, `HostConfig.Binds`) are never mounted. The Needs-you row shows the command the user runs to archive the folder (`sudo tar -C /etc/easypanel/projects/shop/db/data -czf shop-db.tar.gz .`) and the upload (browser or `launchroom volume import`).

### 1.8 Rules

- **R52 Side-by-side ingress** (D141): a server in standby renders Caddy only on loopback ports; in standby no ACME challenge but DNS-01 is attempted. launchroom never stops, scales or reconfigures another proxy and never reads its certificates; it shows the platform's own steps. The switch is a user action after launchroomd reports both ports free, and it counts only when the signed reachability check verifies with this server's key on 80 and 443. Switch back is always possible. Passkey registration is hidden on loopback origins. Audited.
- **R54 Same-host data** (D142): (1) the import relay listens only on `lr-system-import`'s gateway, only for the task's throwaway, only while the task runs, and dials only a source launchroomd resolved itself to a running foreign container's address or a port that container publishes; never an address from the spec. (2) A foreign volume is read only through a never-started, read-only, networkless helper; only `local` volumes without driver options, never launchroom's or the install project's; the user types the volume name; containers using it must be stopped before and after the read. Both refuse to run unless host inspection (R53) is allowed on the server. No exec into foreign containers.

### 1.9 Implementation outline

| Area | Work |
|---|---|
| Installer | `--side-by-side` (and the interactive question when `port_report` finds a known platform proxy: container names `dokploy-traefik`, `coolify-proxy`, `captain-nginx`, Easypanel's Traefik, `kamal-proxy`); bootstrap the local server with `--ingress standby`; the tunnel instructions on the last screen; Swarm address-pool warning. `make gen-installers` for the shared region. |
| Protocol | `system.caddy.ingress`, `Report.ingress.standby`, `Report.host.swarm`, feature `ingressStandby`; task `edge_check` (the test request, `hosts` 1 to 50, result per host); `db_import.source.sameHost {container \| hostPort, port}`, feature `importRelay`; `volume_import.source.foreignVolume {name}`, feature `foreignVolumeCopy`. `make gen-protocol`. |
| launchroomd | Caddy render: listen address + standby issuer policy; port watcher in standby; `lr-system-import` network and `import` chain (firewall golden tests); relay (`internal/importrelay`); foreign volume reader; subnet overlap check; H1 `docker_gwbridge` drop. |
| dockerd-guard | Create class `foreign-read` helper (shape above); network create for `lr-system-import` (fixed name and subnet from `.env`); container create for the import class may join `lr-system-import`; foreign-read list/inspect for the relay's resolution (allow-list in §2.4). |
| Dashboard | `ServerIngressMode` enum + transitions, `SwitchServerIngress` / `SwitchServerIngressBack` actions, cutover page section "Switch this server", server page card, `HostReachability` reuse of `EdgeReachability`, planner path `same_host` for data items, Needs-you `stop_source_for_copy`, passkey hiding on loopback, Add server notice. |
| Site docs | "Install beside Dokploy, Coolify, CapRover or Easypanel": tunnel, switch, switch back, leaving the swarm. |
| Tests | Firewall golden + `TestFirewallIsolation` cases (import bridge reaches only the relay; workloads still can't reach foreign bridges or `docker_gwbridge`); ITEST `sidebyside`: a dind host with a foreign Traefik container on 80/443 and a foreign Postgres, launchroom installed in standby, import through the relay, user-side stop of the foreign proxy, switch, signed check, switch back; guard unit + fuzz cases for the new class (refuses `DriverOpts`, install-project volumes, start); `make test-install` scenario `--side-by-side`; Pest for the status transitions, the switch actions' authorization (`servers.manage`) and the planner's `same_host` choice. |

---

## 2. A plain Docker host

### 2.1 Problem

Many people run `docker compose up -d` on a VPS without a platform. There is no API but the Engine API, which only launchroomd's guard holds. Importing means reading containers, volumes, networks and compose labels launchroom didn't create, without changing them, and without letting a compromised control plane read every secret on every server.

### 2.2 Options

| Option | For | Against |
|---|---|---|
| A. Paste the compose file (exists, D44) | No new access | No env values (they are in `.env` files the file references), no data, no runtime truth (what actually runs) |
| B. Raw foreign inspect through the guard, gated by the dashboard only | Least code | A compromised control plane reads every container's env on every server; raw inspect carries host paths, log paths, and everything future Docker versions add |
| **C. Typed `host_inspection` task with guard projections, gated by a host-local switch with an expiry (recommended)** | The server's admin opts in on the host, for a bounded time; only allow-listed fields cross the guard; env values are sealed for the dashboard | One host command for the user; a guard change |

**Recommendation: C**, and A stays as a fallback for hosts without launchroomd.

### 2.3 The switch on the host

- `.env` of the install (read by the guard only, launchroomd can't write it): `LR_HOST_INSPECTION=off|read|read,volumes` and `LR_HOST_INSPECTION_UNTIL=<RFC 3339>`. Default `off`. The guard refuses every foreign read when `off` or after the expiry (it reads its own clock).
- Turned on by `sudo ./launchroom host-inspection on [--days 1..30] [--volumes]` on the control-plane host, and by re-running `server.sh` with `LR_HOST_INSPECTION=on` on other servers (re-runs are the supported way to change a server's `.env`). Both restart only the guard. `off` the same way. Default 7 days, `--volumes` adds the foreign volume reads of §1.7 d.
- launchroomd announces `hostInspection` (and `foreignVolumeCopy`) only while the guard reports the switch on (guard health endpoint), with the expiry, so the dashboard shows "Reading this server is allowed until Dec 14" and the exact command when it isn't.

### 2.4 Guard allow-list for foreign reads

Only with the switch on, only `GET`, only on requests carrying the header `X-Launchroom-Scope: foreign` (so launchroomd's normal code paths keep receiving managed objects only and a bug there can't widen them). **Foreign** means: no `launchroom.*` label, not compose project `launchroom` or the guard's own install project, not one of the guard's known kinds.

| Call | Query allow-list | What crosses the guard (re-encoded from a typed struct, nothing else) |
|---|---|---|
| `GET /containers/json` | `all` (bool), `filters` (only `label`, `status`, `volume`, `name`; ≤ 8 KiB) | per container: `Id`, `Names`, `Image`, `ImageID`, `Labels`, `State`, `Status`, `Created`, `Ports`, `Mounts` (`Type`, `Name`, `Destination`, `RW`, and `Source` for binds), network names with IP addresses |
| `GET /containers/{id}/json` | none | `Id`, `Name`, `Created`, `State` (`Status`, `Running`, `StartedAt`, `FinishedAt`, `ExitCode`), `Config` (`Image`, `Env`, `Cmd`, `Entrypoint`, `WorkingDir`, `User`, `ExposedPorts`, `Healthcheck`, `Labels`, `StopSignal`, `StopTimeout`), `HostConfig` (`NetworkMode`, `PortBindings`, `RestartPolicy`, `Privileged`, `CapAdd`, `ReadonlyRootfs`, `Memory`, `NanoCpus`, `ShmSize`, `Tmpfs` (paths only), `PidMode`, `IpcMode`, `ExtraHosts`, device count), `Mounts` (as above), `NetworkSettings.Networks` (`NetworkID`, `IPAddress`, `Aliases`, `DNSNames`). Not: `GraphDriver`, `HostsPath`, `ResolvConfPath`, `LogPath`, `ProcessLabel`, `AppArmorProfile`, `HostConfig.Binds` raw strings, `Devices` paths, `LogConfig` options |
| `GET /volumes` | `filters` (only `label`, `name`, `dangling`) | `Name`, `Driver`, `Labels`, `Scope`, `CreatedAt`, `bindsHostPath` (bool: `DriverOpts` present) |
| `GET /volumes/{name}` | none | the same fields |
| `GET /networks/{id}` | none | `Name`, `Id`, `Driver`, `Scope`, `IPAM.Config` subnets, `Labels`, container names and IPv4 addresses |
| `GET /images/{ref}/json` | (already allowed) | unchanged (`Config.Env` defaults, `ExposedPorts`, `RepoDigests`, `User`) |
| `GET /system/df?type=volume` | (already allowed) | unchanged (volume sizes) |

Never for foreign objects: logs, stats, top, changes, archive (except the §1.7 d helper), exec, attach, export, any `POST`/`PUT`/`DELETE`, any Swarm route. Docker secrets and configs of Swarm services stay invisible; their `*_FILE` variables become "needs a value".

### 2.5 The task

`host_inspection` (feature `hostInspection`), pinned to the server, one attempt, deadline 5 minutes, purpose `import_discovery`.

```jsonc
"spec": {
  "sealTo": "x25519:<base64>",   // per-task public key; the private key lives in the run's vault
  "limits": { "containers": 500, "envPerContainer": 256, "valueBytes": 32768, "sealedBytes": 8388608 }
}
"result": { "hostInspection": {
  "docker": { "version": "28.3.1", "swarm": "manager", "rootless": false },
  "containers": [ { "id": "…", "name": "shop-web-1", "image": "…", "imageDigest": "sha256:…",
                    "compose": { "project": "shop", "service": "web", "oneoff": false, "dependsOn": ["db"] },
                    "envKeys": ["DATABASE_URL", "…"], "ports": […], "mounts": […], "networks": […],
                    "labels": { … },            // values except env-like labels (below)
                    "flags": ["socket_mount", "privileged", "host_network"] } ],
  "volumes": [ { "name": "shop_db-data", "sizeBytes": 734003200, "bindsHostPath": false, "usedBy": ["shop-db-1"] } ],
  "networks": [ { "name": "shop_default", "driver": "bridge", "subnets": ["172.20.0.0/16"] } ],
  "sealed": "<crypto_box_seal(JSON {containerId: {NAME: value}})>",
  "truncated": false } }
```

- **Env diff** in launchroomd: a container's `NAME=value` pair that equals the image's default (`GET /images/{ref}/json` `Config.Env`) is dropped; a changed value or a new name is kept. Keys go in clear (they are names), values only inside `sealed`.
- **Sealing**: `crypto_box_seal` to `spec.sealTo`, a fresh X25519 key pair the dashboard makes per task (private key sealed in the run's vault, `import_run|<team>|<run>|host_key`). The completion body therefore carries ciphertext, so the `daemon_tasks` row, request logs and any proxy never hold a value. The dashboard opens it straight into `SealedValues`.
- **Labels** whose value looks like a secret (`traefik.http.middlewares.*.basicauth.users`, any label key containing `password`, `secret`, `token`, `key`) go into `sealed` too.
- **Logs**: launchroomd's task log lines carry counts only ("Read 14 containers, 6 volumes, 3 networks."). The guard logs method and path, never bodies.
- **Permission**: `projects.import` on the team that owns the server (`HostInspectionPolicy`), API tokens with `projects:import`. Audited `import.host_inspected` (server, counts, user), never a value.

### 2.6 Building the inventory

A `DockerHostReader` (`ImportSourceKind::DockerHost`) whose `discover` creates the task and resumes when it finishes (the paused-discovery path readers already have):

1. **Skip**: compose `oneoff=True` containers; infrastructure (socket mounts, the old platform's own containers by image: Traefik, Portainer, Watchtower, Dokploy, Coolify, CapRover, the old proxy); exited containers older than 30 days unless the user includes them.
2. **Group**: by `com.docker.compose.project`, else by `com.docker.stack.namespace`, else by shared user-defined network, else one project per container. Each group becomes one `ProjectBlueprint` through the planner, as for other sources.
3. **Services**: database images map to managed engines (D44's image table, pgvector/PostGIS flavours); images with a registry digest become image services (D129); images without `RepoDigests` (built on the host) ask `connect_repository` ("This image was built on the server. Connect its repository.") or are skipped.
4. **Domains**: Traefik `traefik.http.routers.<r>.rule` (`Host(…)`, `Host(…) || Host(…)`; `PathPrefix` becomes a path note), its `loadbalancer.server.port`; caddy-docker-proxy `caddy` labels; nginx-proxy `VIRTUAL_HOST`/`VIRTUAL_PORT`. Unknown rule shapes are notes with the raw rule.
5. **Links**: the existing planner signals (hostname index from container names, compose service names and network aliases; credential matches; `depends_on`).
6. **Data**: databases through the relay (§1.7 c, live, same host only); named volumes through the stopped-source copy (§1.7 d); bind mounts as upload rows with the archive command; persistent Redis through the copy into P3D's RDB import.
7. **Refused with a note**: host network, privileged, devices, added capabilities beyond the allow-list (D44 rules).
8. **Host crontab**: invisible to Docker. A "Paste your crontab" field recognises `docker exec [-flags] <container> <argv…>` and `docker compose [-f …] exec <service> <argv…>` lines and turns them into cron services of the matching service; other lines stay notes. Parsed by a pure Support class, never executed.

On a host that also runs Dokploy, Coolify or CapRover, the platform's reader stays the source of truth; host inspection adds a section "Also on this server" with containers the platform doesn't manage (matched by container name and labels).

### 2.7 What the user sees

Import → **A Docker server** → pick one of the team's servers (the control-plane server is the same-host case) → if not allowed: a card "launchroom needs your permission to read this server" with the command, its expiry and what is read ("container settings and variables, volume names and sizes; nothing is changed") and Check again → "Read this server" → the usual review with groups, evidence chips and Needs-you rows → run.

### 2.8 Rule

- **R53 Reading foreign Docker objects** (D143): only through `host_inspection` and the same-host data tasks, only while the server's own `.env` allows it and before its expiry; only `GET` calls of the §2.4 allow-list, answered from typed projections; never launchroom's or the install project's objects; env values and secret-looking labels leave the server only sealed to a per-task key the dashboard holds in the run's vault; task logs carry counts; `projects.import` and audit. Nothing on the host changes.

### 2.9 Implementation outline

| Area | Work |
|---|---|
| dockerd-guard | Foreign scope header, the switch and expiry from `.env`, projection structs (`internal/guard/foreign.go`), list filter allow-list, refusal of install-project objects; fuzz `FuzzForeignProjection`. |
| launchroomd | `internal/hostinspect` (collect, env diff, label classification, limits, sealing with `golang.org/x/crypto/nacl/box` anonymous seal), feature announcement from guard health. |
| Protocol | `HostInspectionSpec/Result`, fixtures `protocol/fixtures/tasks/host_inspection*.json`; dashboard Data mirrors. |
| Dashboard | `ImportSourceKind::DockerHost`, `DockerHostReader` + `ConfigFiles/Crontab`, `HostInspectionPolicy`, vault key per task, source picker card, "Also on this server" section. |
| Installer and helper | `./launchroom host-inspection on|off`, `server.sh` `LR_HOST_INSPECTION`, guard restart only. |
| Tests | Guard: projections never contain refused fields (golden JSON from a real `docker inspect` with every field set), switch off and expired refuse, install-project refusal, `POST` refused under the scope header. ITEST `hostinspect`: a dind host with a compose project (web, Postgres, Redis, a Traefik label, a bind mount, a socket-mounting tool), task result matches fixtures, sealed values open only with the task key, task log has no value (`ImportSecretsTest` style). Pest: reader fixtures (`RecordedSource` equivalent for task results), grouping, Traefik rule parser, crontab parser, policy matrix. |

---

## 3. Object storage

### 3.1 Problem

Supabase Storage, Railway Storage Buckets, Vercel Blob, Netlify Blobs and plain S3 buckets hold files apps depend on. launchroom has no managed object storage, only the versitygw template. Imports today list buckets as "Stays at the source". Stored object URLs sit inside database rows, so copying objects alone doesn't move an app.

### 3.2 Options for the target

| Option | For | Against |
|---|---|---|
| **A. Managed Bucket service (recommended)** | One target for every S3-shaped source; connections give apps S3 variables; backups and import reuse volume machinery | A new service kind to build and keep |
| B. Files into a volume of the app | No new kind | Only fits apps that read files from disk; apps using an S3 SDK break; no public URLs |
| C. Leave data at the source (today) | Zero work | Keeps the bill, the egress and the dependency on the old platform |

A and C both stay available per bucket ("Keep it at Railway" is a valid answer). B is right in one case: **Supabase Storage goes into the self-hosted Supabase template's own storage**, because its storage API serves the files and the metadata rows come with the database dump.

**Server software for A**:

| Server | License | For | Against |
|---|---|---|---|
| **versitygw (recommended)** | Apache-2.0 | Already pinned and in a template; `posix` backend keeps objects as plain files, so volume backups, volume export and SFTP into the volume work unchanged; small | Fewer S3 features (check: anonymous read for public buckets, per-user keys through its IAM, multipart) |
| MinIO | AGPL-3.0 | Most complete | Community edition reduced (console removed in 2025, binary releases moved to source-only); license and support direction uncertain |
| Garage | AGPL-3.0 | Light, made for small self-hosting | Own data format (volume backups less useful), partial S3 API |
| SeaweedFS | Apache-2.0 | Complete, fast | Heavier, several components |

### 3.3 The Bucket service (A)

- A managed engine `s3` next to the database engines (`DatabaseEngine` gains no member; a sibling `StorageEngine::Versitygw` keeps database code paths clean), image pinned in the same table as database images, one volume `lr-v_…` at `/data`, private by default (reachable by slug on the environment network, like a database).
- **Buckets** are part of the service's settings (names by S3 grammar, created by launchroomd through the S3 API on the service's address after start, typed, idempotent).
- **Connections** expose `S3_ENDPOINT` (`http://<slug>:7070`), `S3_REGION` (`us-east-1`), `S3_BUCKET` (when one bucket), `S3_ACCESS_KEY_ID`, `S3_SECRET_ACCESS_KEY`, `S3_FORCE_PATH_STYLE=true`, plus `AWS_ACCESS_KEY_ID`/`AWS_SECRET_ACCESS_KEY`/`AWS_ENDPOINT_URL_S3` aliases. Phase 1 uses the root keys (as the template does); per-consumer keys through versitygw's IAM come later.
- **Public access**: a domain on the service routes to it like any service. Public-read buckets depend on versitygw's anonymous access support (§7 V6). Without it, typed routing can't make a read-only public view, so the bucket stays private and the import notes which objects were public at the source.
- **Backups**: the volume's snapshots (D-volume backups, `consistency: live`; versitygw writes objects by rename, to verify) and volume export.

### 3.4 The copy task

`object_copy` (feature `objectCopy`), pinned to the target bucket's server, attempts 3 (it is idempotent), deadline 6 h per attempt, heavy-backup slot.

```jsonc
"spec": {
  "mode": "inspect" | "copy",
  "source": { "kind": "s3", "endpoint": "https://….r2.cloudflarestorage.com", "region": "auto",
              "bucket": "avatars", "prefix": "", "pathStyle": false },
           // or { "kind": "supabase", "project": "<ref>", "bucket": "avatars" }   (S3 protocol endpoint)
           // or { "kind": "urls", "transfer": TransferRef }                        (Vercel Blob, below)
  "target": { "workload": "wl_…", "bucket": "avatars", "prefix": "" },
  "maxBytes": 107374182400
}
// sealed at lease time (TaskEnv): SOURCE_ACCESS_KEY_ID, SOURCE_SECRET_ACCESS_KEY (or SOURCE_TOKEN)
// the target's keys come from the workload's own sealed env in the verified NodeState
```

- **launchroomd does the copy** in its own process (host network): `ListObjectsV2` pages (1,000 keys), then per object a streaming `GET` from the source into a `PUT` (multipart above 64 MiB, parts of 64 MiB) to the target container's address. Memory is bounded by the part size and 4 objects in flight. Source addresses follow the `remote_file` rules (public addresses only, checked at dial time, no redirects off the host; `SafeHttpClient`'s rules in Go).
- **Resumable without state**: each copied object carries `x-amz-meta-lr-source-etag` and `…-lr-source-size`. A key whose target `HEAD` matches is skipped. A re-leased attempt or a second run (for new objects) continues where the last one stopped; "Copy latest files" before the switch is the same task again.
- **Kept**: key, `Content-Type`, `Cache-Control`, `Content-Disposition`, `Content-Encoding`, user metadata. **Not kept**: ACLs, versions (latest only), storage class, object lock. Keys are validated (UTF-8, ≤ 1024 bytes, no NUL); objects above `maxBytes` total stop the task with "The bucket holds more than you allowed".
- **Inspect** lists only: object count, total bytes, largest object, sample of 5 keys (for the review screen). It runs first, so the user sees the size before anything moves.
- **Progress**: the D55 `::progress::` lines (objects, bytes, percent).
- **Per source**:
  - S3, R2, Railway Storage Buckets, Tigris: `kind: s3` with keys the user pastes (Railway exposes them as service variables, which the reader already holds).
  - Supabase: `kind: supabase` through its S3 protocol endpoint with S3 keys the user creates in Supabase's dashboard (no API for them). Target: the template's storage service. The dump already carries `storage.objects`; the copy writes the files the restored rows point to, through the target's S3 protocol endpoint with `x-upsert`, so the storage API keeps rows and files consistent (P3S owns the details; §7 V7 checks that writing over an existing row keeps its id).
  - Vercel Blob: its listing API is only reachable through the SDK, not a documented REST API (brief: documented APIs only). Public blobs are plain HTTPS objects, so the copy takes `kind: urls`: the list of blob URLs found by the URL scan (§3.5) in the imported database, uploaded as a transfer, each downloaded from its public URL. Private blobs: "Keep it at Vercel" or an upload.
  - Netlify Blobs: same as Vercel Blob (no documented bulk API): stays, with a note.

### 3.5 URLs inside data

Never rewritten automatically. Three pieces:

1. **URL map**: per copied bucket, the old prefix and the new one (`https://abc.supabase.co/storage/v1/object/public/` → `https://api.shop.com/storage/v1/object/public/`), shown on the done screen with copy buttons and as a CSV download.
2. **Read-only scan** (`db_inspect` mode `url_scan` of the existing inspection path, fixed queries generated by launchroomd): for each text-like column of the imported database (≤ 2,000 columns, sampled with `LIMIT` per column, statement timeout 30 s), the count of values starting with each old prefix. Shown as "users.avatar_url: 1,203 rows". It reads the launchroom copy, never the source.
3. **Keeping old URLs working** where they are the user's own: a custom domain in front of the old bucket (`cdn.shop.com` → bucket) moves to the Bucket service with the domain, and the stored URLs stay valid. Provider hostnames (`*.supabase.co`, `*.public.blob.vercel-storage.com`) can't be moved; the map is the answer there.

An explicit "Rewrite these URLs" action (typed `UPDATE … SET col = <new> || substr(col, <n>) WHERE col LIKE '<old>%'` per column, after a safety snapshot, typed confirmation) is possible later; recommendation: not in phase 3 (owner decision 6).

### 3.6 Size and egress

- The review shows count and size from the inspect step, and that the source provider may bill the transfer as outbound traffic (no prices: they change and differ by plan).
- Free disk on the target server: total plus 10 % plus 1 GiB, checked before `copy` (host health), and again every 1 GiB during the copy.
- Default cap 100 GiB per bucket (`launchroom.imports.object_copy_max_bytes`); above it the user raises it explicitly.

### 3.7 Rule

- **R55 Object storage** (D144): a Bucket service is private by default and stores only on its own volume. Source credentials for a copy are sealed to the target server and task at lease time, never stored readable or logged; launchroomd copies only from public addresses (or the user's LAN override) and only into the target workload named in the verified NodeState. Copies never delete at the source or the target. URLs in user data are never rewritten without an explicit, confirmed action.

### 3.8 Implementation outline

| Area | Work |
|---|---|
| Dashboard | `StorageEngine`, Bucket service (create, settings with buckets, connection variables, backups), template `versitygw` kept for "S3 storage you manage yourself"; planner items `PlannedBucketItem` (copy, keep, upload) and Needs-you `bucket_keys`; readers fill `SourceInventory.buckets` (Railway, Supabase, S3 links from env values); URL map and scan UI on the done screen. |
| launchroomd | `internal/objectcopy` (S3 client: `minio-go` v7, Apache-2.0, pinned; streaming, multipart, HEAD-skip), bucket creation after start, `url_scan` queries. |
| Protocol | `ObjectCopySpec/Result`, `db_import` inspect mode `url_scan`, features `objectCopy`, `bucketService`. |
| Tests | Daemon unit tests with a versitygw container (pinned in `deploy/pins.env`); ITEST `objectcopy`: versitygw as source and target, 2,000 objects, one 200 MB object (multipart), cancel and resume (no object copied twice), metadata kept; Pest: planner mapping per source, connection variables, policy. Supabase end to end belongs to P3S's verification. |

---

## 4. Postgres logical replication

### 4.1 Where it works

| Source | Publisher possible | Notes |
|---|---|---|
| Dokploy, Coolify, CapRover, Portainer, plain Docker | Yes | Superuser available; `wal_level=logical` needs a restart of the source database with a changed setting (a user action in the old platform) |
| Railway | Yes | Superuser `postgres` through the TCP proxy; `wal_level` change and restart by the user (`ALTER SYSTEM` + redeploy) |
| Neon | Yes | "Logical replication" switch in the project settings (restarts compute); roles of `neon_superuser` may replicate |
| Supabase | Yes, with limits | The `postgres` role may replicate, but only over the **direct connection** (IPv6 unless the IPv4 add-on is bought); the session pooler doesn't carry replication connections, and the temporary login role the reader uses is read-only |
| Heroku Postgres | No | No replication grant for customers |
| Render Postgres | Unclear | Treat as no until verified (§7 V8) |

### 4.2 The flow, if built

1. **Preflight** (read-only queries on the source): version ≥ 10 (≥ 14 recommended), `wal_level = logical`, the role has `REPLICATION` (or the provider's equivalent), free `max_replication_slots`/`max_wal_senders`, tables without a primary key or replica identity, extensions, total size, `max_slot_wal_keep_size`.
2. **Publication**: created **by the user** at the source with SQL launchroom shows (`CREATE PUBLICATION launchroom_import FOR TABLE …` listing only tables with a replica identity). If launchroom created `FOR ALL TABLES`, tables without a primary key would start refusing `UPDATE` and `DELETE` at the source ("cannot update table … because it does not have a replica identity and publishes updates"), which breaks the live app. Tables without one are copied by "Copy latest data" at the switch.
3. **Schema**: `pg_dump --schema-only` restored into the target (the D55 pipeline).
4. **Subscription** on the target: `CREATE SUBSCRIPTION … CONNECTION '<sealed URL>' PUBLICATION launchroom_import WITH (copy_data = true)`. This creates a replication slot at the source. The initial copy runs per table.
5. **Lag**: launchroomd reports, every heartbeat, per subscription: tables still copying (`pg_subscription_rel.srsubstate`), `latest_end_lsn` and the last message time from `pg_stat_subscription`, apply errors (`pg_stat_subscription_stats`, Postgres 15+), and the source's `pg_current_wal_lsn()` for byte lag (a read-only source query). UI: "In sync, 0.4 s behind" or "Copying 12 of 40 tables".
6. **Switch**: the user stops writes at the source; launchroom waits until the byte lag is 0 for 10 s, copies sequence values (`setval` from the source's `last_value` plus a margin of 1,000; logical replication doesn't carry sequences), runs "Copy latest data" for tables outside the publication, `DROP SUBSCRIPTION` (drops the slot at the source), then the domain or port switch.
7. **During replication** the launchroom apps must not write to the target (a duplicate key stops the apply), so they run held or read-only, which conflicts with checking the app before the switch.

### 4.3 What goes wrong

- **Slots fill the source's disk.** A subscriber that stops (launchroom server down, apply error, cancelled import without cleanup) keeps the slot, and the source keeps WAL until its disk is full: the old production goes down. Needs a cleanup ledger like temporary database roles, a lag alarm and a hard stop. On sources without `max_slot_wal_keep_size` there is no backstop.
- **DDL isn't replicated.** A migration at the source during replication stops the apply ("column … does not exist"); recovery means copying again.
- **Credentials persist.** The connection string with the source password sits in `pg_subscription` on the target, readable by its superuser (the app's user in the official image) and inside every backup taken meanwhile.
- **Source changes.** A publication, a slot and often `wal_level` with a restart: all changes at the source, against D134's first principle (read only at the source).
- **Network.** The subscriber is the database container itself, so same-host sources need the relay on the database's own environment bridge, a second relay shape.

### 4.4 Worth it now

"Copy latest data" with a short maintenance window covers the people launchroom is for (one or two servers, databases mostly below 10 GB): a 2 GB database is a window of about a minute or two on a VPS-to-VPS copy. Replication saves that window at the cost of source changes, a long-running task type with failure modes that can take down the old production, and a provider matrix to test.

**Recommendation: don't build it in phase 3.** Instead:

1. **Show the window before the switch**: the first copy's measured duration and size become "Copying latest data takes about 3 minutes. Your app is in maintenance during that time." on the cutover page.
2. **Faster copies for large databases**: for Postgres sources above 2 GB, `pg_dump -Fd -j 4` into a directory on the server and `pg_restore -j 4` (parallel), instead of the single-stream pipe. Cuts the window by roughly the job count on multi-core hosts.
3. **A maintenance page for the switch**: a route state "maintenance" on the imported domain serving a launchroom 503 page with `Retry-After` while Copy latest data runs (for remote sources the old platform still serves until DNS changes, so this matters mostly for same-host switches).
4. Revisit replication when someone needs to move a database above roughly 20 GB with a window under a minute. If built then: Postgres ≥ 14 on both sides, sources with `REPLICATION`, publication by the user, a slot ledger, a lag alarm, held apps, and rule R56.

---

## 5. Owner decisions

1. **Side-by-side install with a standby edge on loopback.** Recommend: yes (§1.2 C).
2. **Dashboard before the switch only through an SSH tunnel** (no public high port). Recommend: yes (§1.3).
3. **Same-host database copies through a launchroomd relay** instead of a firewall exception or a published port. Recommend: relay (§1.7 c).
4. **Foreign volume copies with the source stopped, typed confirmation, read-only never-started helper.** Recommend: yes, for volumes and persistent Redis only (§1.7 d).
5. **Host inspection gated by a host-local switch with an expiry** (not by the dashboard alone). Recommend: yes, default 7 days (§2.3).
6. **Object storage target: a managed Bucket service on versitygw; Supabase into the template's storage.** Recommend: yes; URL map and read-only scan, no automatic or one-click rewrite in phase 3 (§3).
7. **Vercel Blob and Netlify Blobs**: copy public blobs from URLs found in the data, private ones stay. Recommend: yes (keeps the documented-APIs rule).
8. **Logical replication**: not now; build the measured window, parallel dump and maintenance page instead. Recommend: defer (§4.4).
9. **Hardening H1**: drop `docker_gwbridge` by name in `egress`. Recommend: yes, independent of the rest.

## 6. Implementation order

1. **Proofs in dev** (§7 V1 to V4), half a day each, before any code: they decide whether the relay and standby work as designed.
2. **H1** and the Swarm subnet check (small, independent, ship with the next release).
3. **Host inspection** (§2): guard foreign scope and projections, `host_inspection` task, `DockerHostReader`, host switch. Everything same-host depends on it.
4. **Standby edge and the switch** (§1.2 to §1.6): installer `--side-by-side`, `ingressStandby`, `edge_check`, the switch and switch back, docs page.
5. **Same-host data** (§1.7): relay first (databases), then the stopped-source volume copy (volumes, Redis into P3D's RDB import).
6. **Owner's own run**: Dokploy on one VPS to launchroom on the same VPS, end to end, written up as the site's guide.
7. **Bucket service and `object_copy`** (§3), then the Supabase Storage step with P3S, then URL map and scan.
8. **Copy latest data improvements** (§4.4: window estimate, parallel dump, maintenance page).
9. Integration pass with full gates, `make test-install` side-by-side scenario, and the docs: docs/25 sections for each piece, docs/09 R52 to R55, docs/03 tasks and guard table, docs/05 standby and the import bridge, D141 to D144 in the decision log.

## 7. To prove in dev before building

| | Question | How |
|---|---|---|
| V1 | Hairpin and cross-bridge traffic are dropped by launchroom's table on Docker 28/29 with iptables-nft and with the nftables backend (§0.2) | Extend `TestFirewallIsolation` with a foreign container publishing 5432 and a Swarm service on an overlay |
| V2 | launchroomd (host namespace) can reach a Swarm task's `docker_gwbridge` address on its service port, and a port published in ingress mode on `127.0.0.1` | dind with `swarm init`, a Dokploy-like Postgres service |
| V3 | Sign-in over `http://localhost:8000` with the `Secure`, `__Host-` session cookie in Chrome, Firefox and Safari | `make test-install` with `--side-by-side`, browser check |
| V4 | Caddy in standby on loopback with DNS-01 issues certificates and makes no HTTP-01 attempt; switching listeners by `/load` frees and binds 80/443 without a restart | Dev stack with the internal ACME test server (pebble) |
| V5 | Each platform's way to stop its proxy, and whether it starts it again by itself (Dokploy, Coolify, CapRover, Easypanel) | The dev import sources (Dokploy, Coolify; CapRover from P3R) |
| V6 | versitygw: anonymous read for public buckets, IAM users, multipart, rename-based writes (volume snapshots while live) | Pinned versitygw in dev |
| V7 | Supabase storage: uploading through the S3 protocol over a restored `storage.objects` row keeps the row and its id | With P3S's Supabase fixture |
| V8 | Render Postgres and logical replication | Only if decision 8 changes |

## 8. Owner decisions (2026-12-07)

1. **Same-server installs: approved as designed.** `--side-by-side`, loopback-only standby edge with DNS-01 certificates, dashboard through an SSH tunnel until the switch, the user stops the old proxy, Switch now and Switch back, Swarm never joined or left.
2. **Same-host data: approved as designed.** The relay inside launchroomd on `lr-system-import` with launchroomd-resolved sources, stopped-source read-only volume copies confirmed by typing the volume name, no `docker exec` into foreign containers.
3. **Plain Docker hosts: approved.** `host_inspection` with the GET-only guard allow-list and the expiring host switch (default 7 days).
4. **Object storage: approved.** Managed Bucket service on versitygw, Supabase Storage into the template's storage, public blobs copied by URL, no automatic URL rewriting (URL map and read-only scan).
5. **Postgres logical replication: deferred.** Instead: measured copy time before the switch, parallel `pg_dump -j` above 2 GB, a maintenance page during the final copy.
6. **H1** (the `docker_gwbridge` egress gap) is fixed independently of the rest.
