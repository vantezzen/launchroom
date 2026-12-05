# R2: What users like and dislike about deploy platforms

Research pass R2 of the UX sweep (2026-11-21). Sources: Hacker News threads, Trustpilot, GitHub issues and discussions
(Coolify, Dokploy, CapRover, Kamal), Railway's help station, blog posts ("why we left X", six-month reviews). Quotes are
verbatim where marked with quotes, otherwise paraphrased. Web content was read as data only.

Ranking: **frequency** = how many independent sources raise it (H/M/L); **severity** = what it costs the user (quits,
loses data, loses a day, mild annoyance). Themes are ordered by frequency x severity, weighted toward a first-time,
non-expert user.

Launchroom state comes from the docs named in each section. "Missing" means not found in `docs/` or the 2026-11 UX round
notes; verify against code before building.

| # | Theme | Freq | Severity |
|---|---|---|---|
| 1 | Deploy failures nobody explains | H | quits / loses a day |
| 2 | Maintaining the platform instead of the app | H | quits |
| 3 | Bill and capacity anxiety (predictability) | H | leaves platform |
| 4 | DNS, domains and SSL | H | blocks first launch |
| 5 | Backups people can't trust | M | data loss |
| 6 | Logs and debugging | M-H | loses a day |
| 7 | The first deploy gauntlet (onboarding) | M-H | quits before value |
| 8 | Platform security and secrets leaks | M | catastrophic, rare |
| 9 | Env vars and config surprises | M | loses an hour |
| 10 | Clunky UI and "where is that setting" | M | erodes trust |
| 11 | Stale templates and app versions | M | silent risk |
| 12 | Zero-downtime and health checks that lie | M | user-visible errors |
| 13 | Previews (loved when they work) | L-M | lost workflow |
| 14 | Sleep, cold starts and wake time | L-M | bad first impression |

---

## 1. Deploy failures nobody explains (H, quits / loses a day)

The single most repeated complaint about self-hosted PaaS. Not that deploys fail, but that the UI gives no reason, or says
"success" when the app is down.

- Coolify: "Error messages like 'Oops something is not okay, are you okay?' 0% helpful information, 100% condescending
  crap." (shash7) and "The proxy not running, with no helpful UI feedback whatsoever" (morteify).
  https://news.ycombinator.com/item?id=43555996
- CapRover: "Just a mysterious error message on the Dashboard, 'Something bad happened'", users consider reinstalling.
  https://forum.cloudron.io/topic/5132/caprover-mysterious-fails-cloudron-just-works
- Dokploy: deployments stuck in "Running" with no logs and no containers; scheduled tasks fail with only "❌ Command
  failed". https://github.com/Dokploy/dokploy/issues/4271, https://github.com/Dokploy/dokploy/issues/3168,
  https://github.com/Dokploy/dokploy/issues/1255
- Kamal: "target failed to become healthy within configured timeout" while the real cause (Rack::Attack throttling the
  probe, an HTTPS redirect, host authorization) is hidden; it "silently rolls back to the old container, reports success,
  and you spend 20 minutes wondering why your feature is not live."
  https://www.ivanturkovic.com/2026/02/06/honest-take-kamal-rails-deployment/,
  https://levelup.gitconnected.com/kamal-said-healthy-my-users-said-down-b18a411e4ecc
- The top cause of a 502/503 on Coolify is "almost always one of three things: the app crashed, Port Exposes has the wrong
  port, or the app listens on 127.0.0.1 instead of 0.0.0.0." Railway's help station is full of "Railpack could not
  determine how to build the app." https://meetrix.io/blogs/coolify-bad-gateway/,
  https://station.railway.com/questions/railpack-could-not-determine-how-to-bu-8123225a

**Implications for launchroom**

- Already: a failure catalogue keyed on daemon codes with fixes (`FailureCatalogue`, D111, docs/04 §194-195);
  `loopback_only` and `wrong_port` explained in plain words and a one-click "Fix and redeploy" (docs/04 l.271,
  docs/08 l.236); port adoption (D88); health probe sends the right `Host` (D88), which avoids the Kamal
  redirect/host-authorization trap; runtime findings for Django/Rails host errors (docs/08 l.239); "Generate a
  Dockerfile" when Railpack can't plan (D48); rollouts that never hang (D68).
- Missing / open:
  - Automatic rollback (D89 probation) is exactly the Kamal "silent rollback" if the UI is quiet. Check that a probation
    rollback is as loud as a failure: red status on the deployment, the reason first, a notification, and the canvas
    saying "running the previous version".
  - Coverage check: walk 10-15 common beginner repos (Vite SPA, CRA, Express on hard-coded 3000, Flask dev server, Next
    with `output: export`, monorepo with app in a subfolder, Python without requirements.txt) and confirm each lands on a
    catalogue entry, not "other". The Railway bot that opens a fix PR ("add requirements.txt and start command") is a
    pattern worth noting for D48.
  - A probe blocked by the app's own rate limiter or auth middleware (Kamal's Rack::Attack case): add a hint when the
    probe gets 401/403/429.

## 2. Maintaining the platform instead of the app (H, quits)

Self-hosted users leave when the PaaS itself becomes the thing they maintain. Updates that break the proxy are the classic
trigger.

- "Every time I try one I find myself maintaining the PaaS instead of maintaining my app, which defeats the purpose."
  (ksajadi) and "in the end I have to manually restart underlying containers anyway" (morteify).
  https://news.ycombinator.com/item?id=43555996
- Coolify updates: proxy dead after update and reboot ("no available server"), an external dependency broke SSH in
  v430, updates that never finish. https://github.com/coollabsio/coolify/issues/7193,
  https://github.com/coollabsio/coolify/discussions/6695
- CapRover: "needing to reboot CapRover every other day"; a Docker Engine update broke existing installs; development
  stalled. https://forum.cloudron.io/topic/5132/caprover-mysterious-fails-cloudron-just-works,
  https://dev.to/vikasprogrammer/coolify-vs-cloudron-vs-caprover-in-2026-i-self-hosted-apps-on-all-three-46mg
- "If an upgrade goes sideways you are debugging the deployment system with the deployment system offline." Plus OS
  patches, disk filling with images ("over about four months"), cert renewals that "quietly failed".
  https://runsite.app/blog/coolify-vs-managed-paas
- The counterexample: Cloudron "just works" because updates, backups and OS patches are handled for you; Heroku users
  miss "weekly notifications of maintenance that Heroku is doing for me" (ryanSrich).
  https://news.ycombinator.com/item?id=33077118

**Implications for launchroom**

- Already: guided updates with a pre-update backup and rollback (D99, D100, docs/11 l.51, l.214); control-plane watchdog
  (D90); apps keep running when the dashboard is down (D4); `launchroomd doctor` with typed checks and fixes (docs/11
  l.226-227); disk alert at 90 % (docs/15 l.147); prune by age, last N images (docs/01); edge "why isn't it serving"
  diagnosis incl. port in use (docs/05 l.128).
- Missing / open:
  - The host OS is out of scope (docs/01 non-goals: no package management). Users still need to know. A read-only signal
    ("this server needs a reboot for security updates", from `/var/run/reboot-required` or unattended-upgrades state)
    would close the Cloudron gap without running commands. Not found in docs/15 or docs/22.
  - A "what launchroom maintained for you" line (certs renewed, images pruned, backups verified this week) turns invisible
    work into visible trust, the Heroku "maintenance done for you" feeling. Fits the Activity page.
  - Disk forecast ("full in about 3 weeks at this rate") instead of only a 90 % threshold, since disk is the resource that
    runs out "quietly".

## 3. Bill and capacity anxiety (H, leaves the platform)

The main reason people move to a VPS. For launchroom the SaaS anxiety ("surprise bill") turns into a self-hosted one
("will it fit, will it fall over").

- Netlify's $104K bill for a static site under DDoS: "I can't risk receiving a $100k bill for toy projects"; "Using a VPS
  is sorta like an instant hard cap." https://news.ycombinator.com/item?id=39520776
- Vercel: "$400 surprise bills, $1,200 monthly invoices for what they expected to be a $20/month service"; "a traffic
  spike becomes a financial risk". https://massivegrid.com/blog/why-developers-are-leaving-vercel/
- Railway is loved for DX but "given the 10-10000x price difference in comparison to hetzner+coolify, using it in
  production is not justifiable". https://news.ycombinator.com/item?id=42140800
- Laravel Cloud: roughly 70 % of a Reddit thread found it too expensive; storage costs don't stop while hibernating.
  https://wojtalak.com/blog/laravel-cloud-pricing-features-a-deep-dive-into-the-reddit-discussion
- Self-hosted side: builds compete with apps for CPU and memory, "causing production slowdowns during deployments"
  (Coolify). https://dev.to/vikasprogrammer/coolify-vs-cloudron-vs-caprover-in-2026-i-self-hosted-apps-on-all-three-46mg

**Implications for launchroom**

- Already: fixed cost by construction; limits are caps, not reservations (D72); builds protect small servers (D59);
  hibernation frees memory (D115); server headroom shown (docs/01 "show the box").
- Missing / open:
  - "Will it fit?" before adding a template or database: show expected memory against the server's free memory in the
    create flow, with a plain suggestion (turn on hibernation for previews, add a server).
  - The site and first-run copy should say the cost story plainly: one server's price, no per-request billing, nothing
    metered. That is the reason people arrive (see memory: site positioning).

## 4. DNS, domains and SSL (H, blocks the first launch)

The step where non-experts stall. Problems: Cloudflare proxy loops, propagation waits, certificates stuck "validating",
scattered registrars.

- Cloudflare "Flexible" SSL plus the server's HTTPS redirect gives `ERR_TOO_MANY_REDIRECTS`; a recurring Coolify issue
  and docs page. https://github.com/coollabsio/coolify/issues/3004,
  https://coolify.io/docs/troubleshoot/applications/too-many-redirects
- Railway's help station has page after page of "Custom domain SSL certificate stuck in VALIDATING_OWNERSHIP" "for 3+
  hours", "DNS fully propagated". https://station.railway.com/questions/custom-domain-certificate-stuck-on-vali-7049cabf
- Dokploy after six months: managing DNS across registrars "gets tedious", propagation delays cause silent certificate
  failures. https://npmrunseb.com/en/dokploy-hetzner/
- Wildcard domain support "undocumented" in both Dokploy and Coolify (ochronus); Cloudron's mandatory wildcard DNS
  "tripped me up and added 15 minutes". https://news.ycombinator.com/item?id=44884077
- Fly: "My TLS cert did not renew, resulting in 8 hours of downtime." https://news.ycombinator.com/item?id=34953298
- For vibe coders this is step 5 of the "deploy gauntlet": "Wait for propagation. Add the domain in the hosting
  dashboard. Wait for SSL provisioning." https://mk0r.com/t/why-vibe-coded-apps-never-ship

**Implications for launchroom**

- Already: domain card with **DNS → HTTPS → Traffic** and states (docs/08 l.361); Cloudflare Full (strict) recommended
  in the UI (docs/05 l.231); certificate failure kinds incl. `rate_limited` with retry time, `caa`, `dns_mismatch`
  (docs/05 l.221); `certificate_expiring` alert at 14 days (docs/15 l.148); free sslip address to launch first
  (docs/08 l.131); DNS-01 providers (D47).
- Missing / open:
  - Registrar-specific help: "Where do I add this record?" for the 5 most common registrars (Cloudflare, Namecheap,
    GoDaddy, Hetzner, Porkbun), detected from NS records. The docs list record values; non-experts need the place.
  - When a DNS provider token exists, create the record for the user instead of showing it (one click "Add the record in
    Cloudflare"). Docs mention DNS-01 tokens, not record creation; check before building.
  - Time expectations in the waiting state ("usually under 5 minutes, sometimes an hour") and an explicit "Check again"
    so "Waiting for DNS" never looks stuck.

## 5. Backups people can't trust (M, data loss)

Rarer than deploy pain but the most damaging, and the reason people say a platform is not for "critical data".

- Fly: "My PG machine died. Hard. I lost all data." (mrcwinn); Fly staff: Fly Postgres is "not managed".
  https://news.ycombinator.com/item?id=36808296, https://fly.io/docs/postgres/getting-started/what-you-should-know/
- Coolify: "There just isn't a good way to use this with critical data without bolting on some kind of custom backup
  solution" (bberenberg); "I can't find the apps backup... I don't see a way to restore" (tharos47).
  https://news.ycombinator.com/item?id=43555996
- Coolify GitHub: S3 uploads skipped with no error; a MongoDB backup that "fails silently mid-dump with no error, 0 B";
  scheduled backups failing after an upgrade; a volume backup that leaves the container stopped. Dokploy: databases
  dropped after restoring a backup. https://github.com/coollabsio/coolify/issues/11549,
  https://github.com/coollabsio/coolify/issues/3355, https://github.com/coollabsio/coolify/issues/11946,
  https://github.com/Dokploy/dokploy/issues/1667
- "A backup on the same disk as the thing it protects covers exactly one failure mode." Kamal "does not set up backups
  for you". https://runsite.app/blog/coolify-vs-managed-paas,
  https://www.ivanturkovic.com/2026/02/06/honest-take-kamal-rails-deployment/

**Implications for launchroom**

- Already: restic to S3, weekly automatic test restore with engine checks (docs/14 l.77); progress lines per phase
  (docs/14 l.171); blockers shown with reason and fix (docs/14 l.87); launchroom's own backup (D96); volumes backed up by
  default (D97); safety snapshot before restore/move (docs/14 l.241).
- Missing / open:
  - The trust signal must be on the database itself, not only on Backups: "Last backup 3 h ago, restore tested Sunday" on
    the database node/panel. A 0-byte or suspiciously small snapshot should be a failure, not a success (the Coolify
    MongoDB case).
  - No storage configured = no backups. First-run should make "where do backups go" a visible step with a clear "not
    protected yet" state on every database until it is done.
  - Known gap: Redis/Valkey can be backed up but not restored (docs/12 l.33). Users read "backup" as "restorable".

## 6. Logs and debugging (M-H, loses a day)

- Vercel Hobby keeps runtime logs for 1 hour: "bugs reported the next morning can't be investigated".
  https://flarelog.dev/vercel-log-retention
- Heroku keeps 1,500 lines; people miss its RAM-over-the-day usage view after leaving.
  https://www.tryorbye.com/products/heroku
- Self-hosted: "Coolify is too high-level to debug small Docker intricacies... bumping into a brick wall" (timsh); Docker
  json logs without rotation fill the disk. https://news.ycombinator.com/item?id=43555996,
  https://www.ivanturkovic.com/2026/02/06/honest-take-kamal-rails-deployment/
- Liked: Dokploy's "Streaming logs directly in the browser" and container inspection "without SSH".
  https://npmrunseb.com/en/dokploy-hetzner/

**Implications for launchroom**

- Already: log search, observe scope shared by Logs/Analytics/Security (docs/08 l.14); request trace "ray" (D102);
  console and recovery shell (D92); per-container log limits (docs/01).
- Missing / open:
  - Production runtime logs kept 1 day / 256 MB by default (docs/08 l.245). On one's own disk that is the Vercel Hobby
    complaint again. Consider 7 days by default with the size cap doing the protecting.
  - Preview and staging logs are opt-in; a PR reviewer hitting a bug on a preview finds nothing. Consider a short default
    (a few hours) for previews.

## 7. The first deploy gauntlet (M-H, quits before value)

What wins people: "2 minutes". What loses them: an existing server, a firewall, a framework misdetected.

- Wins: Railway "took me about 2 minutes to setup my server with a postgres"; Dokploy "Nextjs, Uptime Kuma, and Umami in
  2 minutes" (maelito); "got Dokploy to just work on the first try" where Coolify didn't.
  https://railway.com/, https://news.ycombinator.com/item?id=44884077, https://news.ycombinator.com/item?id=44922603
- Losses: Coolify on an existing VPS: an existing Nginx blocked Traefik, found "after several days of debugging"; Coolify
  failed to connect over SSH on hardened servers. https://bgdnandrew.substack.com/p/the-self-hosting-rabbit-hole,
  https://blog.dreamsofcode.io/coolify-vs-dokploy-why-i-decided-to-use-one-over-the-other
- Non-experts: "Deployment is where most AI-built projects die"; five tools (hosting, git, build config, env vars, DNS)
  each new; "the hosting platform guessed the framework wrong". https://mk0r.com/t/why-vibe-coded-apps-never-ship
- Opinion split worth noting: "Not having to self-host is 80% of the point of these services" (pyb).
  https://news.ycombinator.com/item?id=43555996

**Implications for launchroom**

- Already: one install command, outbound-only daemon (no SSH to fail, D3/D5); first-run checklist with "first app is
  live" as a real step (D87, docs/08 l.203); public git URL without a GitHub App (D70); templates; port-in-use diagnosis
  names the blocking process (docs/05 l.128).
- Missing / open:
  - Installer preflight for an occupied 80/443 with the process name and a plain fix before install finishes, not only a
    later edge diagnosis. Not found in `deploy/install/lib`.
  - Time-to-first-live as a tracked number in the UX sweep's flow walks (R3+): the bar people quote is 2 minutes.
  - pyb's point is the real objection: answer it on the site with what launchroom maintains for you (theme 2).

## 8. Platform security and secret leaks (M, rare but catastrophic)

- Coolify 2026: 40+ advisories in June-July, several CVSS 9.9-10; Censys counted 52,890 dashboards on the public
  internet. https://hostzero.com/articles/is-coolify-safe-2026-cves,
  https://www.heise.de/en/news/Coolify-Critical-vulnerabilities-could-enable-remote-attacks-11354777.html
- Railway (Oct 2026) intrusion into the env var store: "ALL secrets were leaked", "$1,000 in API fees".
  https://www.trustpilot.com/review/railway.com
- Kamal: secrets give "organizational convenience, not encryption at rest"; UFW doesn't stop Docker-published ports
  ("ufw deny 5432 will not block external access to your database"). Laravel Cloud criticised for publicly exposed
  databases. https://www.ivanturkovic.com/2026/02/06/honest-take-kamal-rails-deployment/

**Implications for launchroom**

- Already: no shell, typed signed state, guard on the Docker socket (D49), envelope-encrypted secrets, security center
  and firewall (D63), temporary remote access for databases instead of public ports (D61).
- Missing / open:
  - Make this visible to users as a reason to trust, in product words: a database card saying "Not reachable from the
    internet" is a selling point after the UFW and Laravel Cloud stories.
  - Dashboard exposure: nudge owners toward 2FA and show when the dashboard is publicly reachable (a sign-in page on the
    open internet is the Coolify attack surface). Check Settings → Certificates & audit for an existing signal.

## 9. Env vars and config surprises (M, loses an hour)

- Vercel: changing a variable "doesn't do anything until you actually redeploy"; `NEXT_PUBLIC_` values are baked at build
  time. https://dev.to/anas_sheikh_2/changing-an-environment-variable-on-vercel-doesnt-do-anything-until-you-actually-redeploy-ne8
- "One of them has a trailing newline you cannot see." https://mk0r.com/t/why-vibe-coded-apps-never-ship
- Coolify: "Added 8 variables inside docker-compose, only 7 get recognized"; its own maintainer: "magic variables have
  caused more pain than being helpful". https://news.ycombinator.com/item?id=43555996
- Dokploy: "No solution for config secrets that can't be env variables" (fariszr).
  https://news.ycombinator.com/item?id=44884077

**Implications for launchroom**

- Already: staged changes with one Apply (D75, D87); build vs runtime classified; unresolved references fail loudly
  (docs/01); framework secrets generated (D86); config files (D65); paste a `.env` with conflict preview (docs/06 l.219);
  workers inherit app variables (D101).
- Missing / open:
  - Warn on leading/trailing whitespace or a trailing newline in a pasted value (docs/06 l.226 covers dotenv parsing,
    not the single-value field).
  - Say "needs a new build" vs "restarts with the same build" at the moment of the edit, per variable (public-prefix
    variables like `NEXT_PUBLIC_`, `VITE_` are build-time). Check what the review sheet shows today.

## 10. Clunky UI and "where is that setting" (M, erodes trust)

- Coolify: "incredibly clunky... you need to know what you're doing like configuring tags for Traefik" (pier25);
  inconsistent save buttons and donation banners; the Domains "Port" field that doesn't persist and falls back to 3000.
  https://news.ycombinator.com/item?id=43555996,
  https://blog.dreamsofcode.io/coolify-vs-dokploy-why-i-decided-to-use-one-over-the-other,
  https://github.com/coollabsio/coolify/issues/11664
- Dokploy: "The polish on Dokploy is insane", "First time in ages I got the Heroku vibe again", but "had to consult
  source code due to lack of documentation". https://news.ycombinator.com/item?id=44884077
- Railway: "I loved the DX"; canvas praised. https://news.ycombinator.com/item?id=42140800

**Implications for launchroom**

- Already: one Save control (D87), speak app not container (docs/01), ⌘K, settings reorganised (D114), docs site with
  help links (D52).
- Missing / open: settings reachable from ⌘K by name ("port", "health check", "root directory") so "where is that
  setting" has one answer. Check `features/command-palette` for settings entries.

## 11. Stale templates and app versions (M, silent risk)

- CapRover: "Many one-click apps use old versions, and some templates are broken or unmaintained"; "the catalogue
  shrinks". https://dev.to/vikasprogrammer/coolify-vs-cloudron-vs-caprover-in-2026-i-self-hosted-apps-on-all-three-46mg
- A user moved from Dokploy to Coolify for one "pull latest images" button (zenapollo).
  https://news.ycombinator.com/item?id=44884077

**Implications for launchroom**

- Already: app updates for image services (D106, from a three-year-old Listmonk); security findings grouped by fix
  (D107).
- Missing / open: template digests are bumped by hand (docs/12 l.41). A scheduled bump plus "updated 3 days ago" on
  template cards would prevent the CapRover decay.

## 12. Zero-downtime and health checks that lie (M, user-visible errors)

- Coolify: "Any pending request when you update an app is simply killed" (pier25), the deal breaker for them. Dokploy:
  "Deployment succeeded" before the app is up (docs/01 lesson 5).
  https://news.ycombinator.com/item?id=43555996
- Kamal: the server needs memory for both versions during a rollout; healthy probe, users "said down".
  https://levelup.gitconnected.com/kamal-said-healthy-my-users-said-down-b18a411e4ecc

**Implications for launchroom**

- Already: rolling update with external probe, drain of old replicas (docs/04 l.211-215), probation (D89).
- Missing / open: when a rollout can't fit both versions in memory, say so before starting ("this server has room for
  one copy; the update will have a short gap") rather than failing on OOM.

## 13. Previews (L-M, loved when they work)

- Vercel's "git push, preview URL, merge, done" is the benchmark; Railway previews with an isolated DB copy get a "wait,
  that just works?" reaction. https://blog.railway.com/p/best-preview-environment-platforms-2026
- Heroku alumni miss review apps and "fork: ... It was so trivial to fork the DB".
  https://news.ycombinator.com/item?id=31183573
- Vercel Deployment Protection blocks Stripe/Slack webhooks with 401 until a bypass is set.
  https://vercel.com/docs/deployment-protection/automated-agent-access
- Shared staging DB for previews: one PR's migration changes the schema under every other PR.
  https://encore.dev/articles/preview-database-per-pull-request

**Implications for launchroom**

- Already: empty / clone / share strategies with seed command and sanitize (docs/06 l.336-354); protection on by default
  with share links and a CI bypass header (docs/06 l.374); copy data between environments (D110).
- Missing / open: third-party webhooks (Stripe, Slack) can't send a header. Offer protection exceptions by path
  (`/api/webhooks/*`) and explain it where the 401 would appear.

## 14. Sleep, cold starts and wake time (L-M, bad first impression)

- Render free tier: 30-60 s cold start, "a terrible first impression of both Render and your application".
  https://www.tryorbye.com/products/render
- Laravel Cloud hibernation wake of 8-18 s is a top complaint, though it "cuts costs for testing".
  https://wojtalak.com/blog/laravel-cloud-pricing-features-a-deep-dive-into-the-reddit-discussion

**Implications for launchroom**

- Already: hibernation off for production by default, on for previews, with a wake screen (D115, docs/24).
- Open: show measured wake time per service where hibernation is toggled, so the trade-off is a number, not a surprise.

---

## What makes people say "it just works"

Across sources, the same five things:

1. **Push to deploy with no config**, including a database "in 2 minutes" (Railway, Dokploy, Heroku).
2. **Errors that name the cause** (absence is theme 1; Cloudron praised for the opposite).
3. **Maintenance done for you, and visible** (Heroku's maintenance notices, Cloudron's updates/backups/OS patches).
4. **Predictable cost** (VPS as "instant hard cap").
5. **Nothing breaks on update** (Coolify/CapRover update stories are the most cited reason for leaving).

## What makes non-experts give up

DNS and SSL waits with no feedback, a misdetected framework, an existing service on port 80, invisible env var mistakes,
and errors that don't say what to do. launchroom covers most causes in docs; the open work is making each fix visible
at the moment it's needed (registrar help, whitespace warnings, loud rollbacks, backup trust on the database itself).

## Top open items from this pass (for the main plan)

1. Loud probation rollbacks and a failure-coverage walk over common beginner repos (theme 1).
2. Backup trust on the database node, 0-byte snapshot = failure, unprotected state until storage exists (theme 5).
3. Registrar-specific DNS help and one-click record creation with a provider token (theme 4).
4. Read-only OS reboot/security-update signal and a "maintained for you" summary (theme 2).
5. Installer preflight for ports 80/443 (theme 7).
6. Longer default production log retention; short default for previews (theme 6).
7. "Will it fit?" memory check when adding services (theme 3).
8. Value whitespace warning and build-vs-restart label per variable (theme 9).
9. Webhook path exceptions for protected previews (theme 13).
10. Automated template digest bumps with visible freshness (theme 11).
