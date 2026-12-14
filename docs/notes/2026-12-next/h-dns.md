# Hand-off DNS: Set up DNS through a Cloudflare token (owner item 10, D156)

Built from rs-design.md §5 and the owner decision: a scoped token, a prefilled token link, a diff before every change, only A/AAAA/CNAME for the team's own names, no Domain Connect. Nothing was committed. NC took D155 while I worked, so this is **D156** (check the decision log order at integration).

## Decisions

- **Team connection, not the D47 token.** A new team-scoped `dns_connections` row (envelope encrypted like registry credentials). The instance-wide certificate token is never used for a team's records: teams are separate tenants, and a team admin could otherwise write in zones the instance owner's token reaches. An instance owner can copy the D47 Cloudflare token into their team's connection ("Use the certificate token instead").
- **Permissions**: owners and admins through `servers.manage` (same as registries and network settings). No new `Permission` case. Every member sees the provider and the zone names.
- **Token link**: `https://dash.cloudflare.com/profile/api-tokens?permissionGroupKeys=[{"key":"zone","type":"read"},{"key":"dns","type":"edit"}]&accountId=*&zoneId=all&name=launchroom DNS`. I checked it against Cloudflare's "account-owned token template" docs: the key is `dns` with `type: edit`, the user-token URL format is `profile/api-tokens?permissionGroupKeys=…&accountId=*&zoneId=all&name=…`. Zone Read is in there because the zone id is needed; DNS Edit is the only write. **Owner check**: the decision said "DNS permission only". Zone Read is read-only zone metadata. Remove it only if `/zones` works with DNS Edit alone (I couldn't verify that without a real account).
- **Records wanted**: the same rule as the domain card. Below the zone apex, a CNAME goes to the service's generated name. At the apex, or when other records (MX, TXT) live at the name, A/AAAA go to the reachable edges (D151), because a CNAME can't sit next to other records. The www redirect name joins its domain.
- **Proxy default**: on when an A/AAAA/CNAME record of the names is proxied now, or when the DNS check sees Cloudflare (D147). Otherwise DNS only. The toggle plans again.
- **Refusals** (per name, with a sentence): an MX/SRV record of the zone targets the name whose address would change; Cloudflare marks the record read-only; no edge with a public address; the token doesn't reach the zone or the zone isn't `active`. Refused names stay as they are; the rest still applies.
- **Apply**: re-plans and compares a SHA-256 fingerprint (409 when the records changed). Each change is guarded again (type and name). One Cloudflare `dns_records/batch` per zone: all or nothing per zone. Records are commented `launchroom: <domain id>`. Audited `domain.dns_records_applied` without values. `VerifyDomainJob` runs 10 s later.
- **Not built**: Hetzner (the diff is provider-neutral; a second writer is needed), "remove its DNS records too" when a domain is removed, settings-search rows for Settings → DNS.

## Files

- Dashboard app (new):
  - `Models/Dns/DnsConnection.php`
  - `Policies/Dns/DnsConnectionPolicy.php`
  - `Data/Dns/*`: connection data, input, settings page, zone, provider record, record change, host plan, plan, setup input
  - `Enums/Dns/{DnsRecordChange,DnsSetupOffer}.php`
  - `Exceptions/DnsProviderFailed.php`
  - `Services/Dns/Cloudflare/CloudflareDnsApi.php` (fixed base URL, SafeHttpClient, id grammar, `tokenUrl()`)
  - `Services/Dns/DnsSetupPlanner.php`
  - `Support/Dns/DnsRecordDiff.php` (pure)
  - `Actions/Dns/{ConnectDnsProvider,VerifyDnsConnection,RemoveDnsConnection}.php`, `Actions/Domains/ApplyDnsRecords.php`
  - `Queries/Dns/{DnsSettingsPage,DnsSetupOffers,TeamDomains}.php`
  - `Http/Controllers/Dns/{DnsConnectionController,DnsSetupController}.php`
  - `routes/dns.php` (registered in `bootstrap/app.php`)
  - migration `2027_06_02_100000_add_dns_connections.php`
- Dashboard app (changed):
  - `Enums/AuditAction.php`: 3 cases
  - `Services/Crypto/SealedColumns.php`: MODELS
  - `Models/Team.php`: `dnsConnections()`
  - `Data/Canvas/DomainData.php` and `Data/Imports/Pages/ImportCutoverDomainData.php`: `dnsSetup`, plus `domainId` on the cutover data
  - `Queries/ServiceSettings.php`: 3 lines
  - `Queries/Imports/ImportCutoverPage.php`
- Frontend:
  - New: `features/domains/{set-up-dns,cloudflare-connection}.tsx`, `pages/settings/dns.tsx`
  - Changed: `features/domains/dns-setup.tsx`, `features/service-settings/domains-section.tsx` (bulk), `pages/imports/cutover.tsx` (bulk), `features/settings/settings-layout.tsx`, `lib/pages.ts`, `features/design-gallery/w11-domains-states.tsx`
  - Regenerated: `types/*.generated.*` via `make gen-types`, which also picked up other workstreams' changes
- Tests: `tests/Feature/Dns/DnsSetupTest.php` (faked Cloudflare API in memory: connect, policy matrix, certificate token, diff and batch body, apex + www, proxy, MX refusal, uncovered/pending zone, stale fingerprint, foreign domain, bulk, offers, secrets not in props/audit/model JSON). `tests/Unit/Support/Dns/DnsRecordDiffTest.php` (11 diff cases).
- Docs:
  - `README.md`: D156
  - `05` §5.1 (new)
  - `07`: `dns_connections`
  - `08`: settings list
  - `09`: R13 bullet
  - `25` §6.5 cutover
- Site:
  - New: `projects/set-up-dns-with-cloudflare.mdx`
  - Changed: `projects/domains-and-tls.mdx`, `projects/using-cloudflare.mdx`, `projects/meta.json`, `migrate/import-projects.mdx`

## Checks

- `make check-dashboard` on all files above: Pint, Rector, PHPStan, tsc and Pest green (118 tests, including Arch, SealedColumns, ImportPages, PolicyDiscovery). Domains, Ingress settings and Routing suites: green. `vp check` on the 9 TSX/TS files: green. `make lint-site`: green.
- **CanvasQueryBudgetTest fails by +1 on the canvas and on every panel tab** (53/52, 63/62, 82/81). This is not from this workstream. My offers query is lazy (it runs only once a custom domain asks; the budget test has none), and the canvas and the Deployments tab don't run my code. It is most likely NC's in-progress change. INT: bump the budget with NC's reason.
- Dev DB: `make migrate` applied only `add_dns_connections` (nothing else was pending), so the panels keep working. No e2e against real Cloudflare and no dev projects created. Dropped `launchroom_test_dns`.
- Screenshots, looked at: `dev/screenshots/dns-d155/` (git-ignored; folder named before the renumber). Desktop light/dark and phone shots of: the domain's Set up DNS line, the "zone at Cloudflare, not connected" line, the diff with a refusal, and Settings → DNS (connect form and connected). Taken from the design gallery `/dev/design#w11-domains` with `shots.py`.
