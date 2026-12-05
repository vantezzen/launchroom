# R1: Mobbin research, deploy platforms by journey (2026-11-21)

Research pass R1 of the UX sweep. 29 Mobbin searches (web unless marked iOS), grouped by the journey a launchroom user
walks. The November round (docs/notes/2026-11-ux-round, D87) compared areas; this pass compares journeys, with the
first-time, non-expert user first. Where a pattern was already adopted in D87 it is marked *(D87)* and not repeated as
an idea.

**Coverage.** On Mobbin: Vercel, Railway, Render, Laravel Cloud, Supabase, Neon, PlanetScale, Cloudflare, Replit, v0,
plus non-deploy references (Canva, Mintlify, Hashnode, Tally, Customer.io, Better Stack, Sentry, Zapier, GitHub iOS).
**Not on Mobbin** (searched by name, results were unrelated products): Netlify, Coolify, Heroku, DigitalOcean App
Platform, Fly.io. Nothing in this file describes those from memory.

---

## 1. Sign-up and onboarding to first deploy

| Product | What is good |
|---|---|
| Laravel Cloud [onboarding flow](https://mobbin.com/flows/93a93e48-c570-4843-8780-d78b2da20a42) | Promise in the heading: "Get started in minutes. Sign up and deploy your Laravel app in under 3 minutes." One radio choice, one Continue. Then "Create your first application" with two tabs, *Import a repository* / *Use a template* ([screen](https://mobbin.com/screens/8a5d4eff-0ac3-4ed1-8c31-94347889f2ff)). Template form pre-fills repo name, app name and region; one primary button. Lands on an account overview that is just "Recently deployed" + "Latest deployments". |
| Supabase [onboarding flow](https://mobbin.com/flows/9fcac236-9dce-4991-8786-bc4a6a0502bd) | Password rules shown live as a checklist under the field. Create-project form is a two-column label/field table with a one-line why under every field ("This is the password to your Postgres database, so it must be strong and hard to guess. Generate a password."). Project home then leads with a **Get connected** row of five cards (Framework, Direct, ORM, MCP, API keys). |
| Railway [onboarding flow](https://mobbin.com/flows/19b6b703-c781-4cd0-bee1-3589350e5240) | Empty project list is one illustrated card: "Create a New Project. Deploy a GitHub Repository, Provision a Database, or create an Empty Project." New project opens a command-style picker ([screen](https://mobbin.com/screens/c88dd047-3761-4b2e-903b-ac261429127e)) with a search field "What would you like to create?" and suggestions. |
| Better Stack [onboarding flow](https://mobbin.com/flows/7f5901aa-8c56-4b09-9e88-05bc78d58f15) | "Where can we call you when things break?" asks for the URL to monitor and sends a **free test alert** so the user feels the product work before setup ends. Invite step offers a copyable invite link next to email entry; skip link is plain text ("I'll invite colleagues later"). Home then shows a "5 out of 6 steps left" checklist with one expanded step and its button. |
| Cloudflare [account home](https://mobbin.com/flows/d1a079a2-7e78-4d05-b07a-9aebc8b5268f) | Three product cards with a one-line promise and a single verb button each, plus a short "Next steps" list. |

Common: one primary action per step, pre-filled defaults, a skip that is plain text. Standouts: Better Stack's test
alert (prove it works during onboarding), Supabase's "why" line under every field. Anti-patterns: Better Stack asks
role, company size and referral before any value (five required selects).

## 2. Importing a repo and framework detection

| Product | What is good |
|---|---|
| Vercel [import flow](https://mobbin.com/flows/0d992538-325c-42ff-ae7f-66d1ef3dbba8) | "Let's build something new" with one field that accepts a Git URL, then two halves: *Import Git Repository* (provider buttons, then a repo list with date and one **Import** button per row) and *Clone Template*. *Create Empty Project* sits at the bottom as a quiet row. GitHub App install screen is the provider's own, with "All repositories / Only select repositories". |
| Vercel [after first deploy](https://mobbin.com/screens/5ee539fb-a465-4722-aa9b-1dd5958b3676) | "Congratulations! You just deployed a new project to …" with a live preview, then **Next Steps** as four rows with icon + one line each (Instant Previews, Spend alerts, Add Domain, Speed Insights), then *Continue to Dashboard*. |
| Vercel [template config](https://mobbin.com/screens/61b58ba4-1dc9-4406-8b49-f6e73e177b64) | Template card on top (screenshot, repo, branch, path); "Add Products" lists what the template **needs** ("Install all the mandatory products") with an Add button per item and a check when done. |
| AWS Amplify [app settings](https://mobbin.com/screens/4e197c45-1b5a-46e6-a886-ecc0ac8baaaf) | "Your build settings have been detected automatically, please verify …" with the detected build command and output directory shown as editable fields; everything else behind *Advanced settings* with a one-line summary of what is inside. Left rail shows the 4 steps with checks. |
| PlanetScale [framework picker](https://mobbin.com/screens/0a15f070-94ca-4bac-8236-16853b264a5d) | 20 logo tiles to pick a language/framework, used to tailor the connect snippet. |
| Railway [template deploy](https://mobbin.com/flows/5973e16c-f6df-4e4a-bf98-839da06485e4) | "This template deploys 2 services." One card per service with "Ready to be deployed" and a Configure button; Deploy is disabled until every card is ready. |
| Replit [import](https://mobbin.com/flows/f9507918-1f90-4444-9895-50ca01bac8dc) | Anti-pattern: after import, "Configure your App" shows a red "Add a run command" with an empty field; the user must know the command. |

Common: detection result shown as editable values with a "verify" sentence, advanced behind a disclosure with a summary.
Standout: Railway's per-service readiness cards gate Deploy; Vercel's "mandatory products" list for templates.

## 3. Build and deploy progress, success and failure

| Product | What is good |
|---|---|
| Laravel Cloud [deploying](https://mobbin.com/flows/7a7a20dc-bcc4-4013-a9d9-f06531e61beb) | Two groups (Build logs, Deployment logs) with named steps ("Preparing build environment", "Running build commands", "Routing traffic to new deployment"), each with Pending/Finished/Skipped and a duration. Bottom toast "Deployment 2d300ac is building on laravel · main" with **Cancel** *(D87 DPL-10)*. |
| Vercel [failed build](https://mobbin.com/screens/ff81f1e9-25b1-46f9-8448-31fa40a77e4b) | Red bordered "Build Failed" box quoting the error ("Command "astro build" exited with 127") next to the facts; build log below with error/warning counts and "Find in logs ⌘F"; warning lines highlighted *(D87 DPL-2)*. |
| Railway [failed deploy](https://mobbin.com/screens/a772bb45-e352-4362-bcb6-48ba146bd3e9) | Steps as a vertical list; the failing step expands inline with the error line, then a **Diagnosis › Config Error** block in plain language ("Update the start command so …") with a **Fix start command** button and a docs link. The fix is one click from the explanation. |
| Render [blueprint error](https://mobbin.com/screens/513c655c-8cb3-406b-a45b-a3a978a0b504) | Shows the config file with the problem ("unknown type 'static'") above it and a Retry button. Weak: error not tied to the line. |
| Zapier [step error](https://mobbin.com/screens/f1f5e66a-038c-4e1a-b5e8-2a1126467840) | Error box with two buttons, *Go to help center* and *Help me fix it*, then a Troubleshoot tab in plain words. |
| Render [cold start page](https://mobbin.com/flows/a973640e-c916-499d-80c8-6b21d77918cf) | While a sleeping service wakes, visitors see a page that streams real steps with timestamps ("Incoming HTTP request detected", "Service waking up", "Allocating compute resources", "Environment variables injected") and a "Why am I seeing this?" link. |

Common: named steps with durations, error quoted near the top. Standout: Railway's **diagnosis + one-click fix** for
config-class failures (start command, port). Anti-pattern: Tines-style raw stack traces as the only content
([screen](https://mobbin.com/screens/40e1eed2-c979-49ff-80a2-b1f93fc7c864)).

## 4. Project and service overview

| Product | What is good |
|---|---|
| Laravel Cloud [environment](https://mobbin.com/screens/63204509-6daa-4fb9-ac50-c4f4bb571442) | Header: name, repo:branch, URL, then *Deploy* (primary) and *Visit*. Bounded canvas with Network, Domains ("Custom domains: Not connected"), App cluster ("Hibernate after 5m"), "+ Add resource". Top bar shows a **Hibernating 15h** pill. |
| Vercel [project overview](https://mobbin.com/flows/5a5c97f3-f719-49c1-b42b-3c1dc9c9dd53) | Production card with a live screenshot, domain, status, source commit; *Instant Rollback* and *Visit* in the card header. Below, a **Production Checklist 4/6** card with struck-through done items, an Observability card and an Analytics card. "To update your Production Deployment, push to the main branch." sentence under the hero. |
| Vercel [no production yet](https://mobbin.com/screens/905ca5e8-60f9-419d-8757-4da9ba951be3) | Empty hero: "No Production Deployment. Your Production Domain is not serving traffic." Checklist opens as a sheet with Connect/Skip per row ([screen](https://mobbin.com/screens/dc17d998-fce6-46e8-9149-acb19053d7ed)). |
| Cloudflare [worker overview](https://mobbin.com/flows/d1a079a2-7e78-4d05-b07a-9aebc8b5268f) | Right column "Next steps" (Connect a custom domain, Automate your CI, Store your data), each one line of why. Bindings shown as a mini graph with "+ Binding". |
| Render [service events](https://mobbin.com/screens/f1a73214-011a-4e6e-9dc3-5bb76df5a5b0) | Service home is an event list ("Suspended by you", "Service resumed") with a banner: "Your free instance will spin down with inactivity, which can delay requests by 50 seconds or more." |
| Supabase [project home](https://mobbin.com/screens/59920623-3a94-4343-b192-ca168e9eb900) | Six fact tiles (Status Healthy, Compute, GitHub "No repository connected", Last migration, Last backup "No backups") next to a small infra diagram. Empty facts say what is missing, not a dash. |

Standouts: a checklist that lives *in* the project overview (Vercel) instead of only in onboarding; "Last backup: No
backups" as a fact tile (Supabase); hibernation stated as a consequence in plain words (Render).

## 5. Environment variables

| Product | What is good |
|---|---|
| Vercel [add variable sheet](https://mobbin.com/flows/71dc5ac0-12ea-4c92-8815-c6377d06b62a) | Key, Value (masked, eye), **Note (optional): "Where to rotate, or who to contact"**, *Add Another*, environments select, and at the bottom "**Import** or paste .env contents in Key input". Team-level list groups variables by project with a count, and integration-added variables are grouped under the integration ("neon-chestnut-notebook, Neon +13 more"). *Sensitive* badge and lock icon. |
| Railway [variables](https://mobbin.com/flows/84014461-526a-4c41-89a9-f211c4606508) | "3 Service Variables" count, *Shared Variable* / *Raw Editor* / *New Variable*. Hint row: "**Trying to connect a database? Add Variable**". System variables collapsed under "8 variables added by Railway", each with a one-line description. Raw editor with ENV/JSON tabs and *Copy ENV*. |
| StackAI [variables](https://mobbin.com/flows/6a95a934-e326-40b4-b516-0c7c2e751cc0) | One row per key with a column per environment (Development/Staging/Production) and "Last updated by". Good for spotting a key missing in one environment. |
| v0 [add variable](https://mobbin.com/flows/bcd5fa9e-a262-45b5-ab5f-311441925b47) | "Environment variables will be encrypted and stored securely." in the dialog itself; saved row has reveal + copy. |

launchroom already has paste, raw editor, references and reveal (`features/variables/`). Open gaps vs these: the note
field, platform-provided variables listed with descriptions, the database-connect hint, and per-environment comparison.

## 6. Domains and DNS

| Product | What is good |
|---|---|
| Mintlify [custom domain](https://mobbin.com/flows/0d93a267-d24d-4395-9c09-1ad50171817d) | One input with `https://` prefix. Then a status chip "DNS configurations required", a records table (Type, Name, Value, copy buttons), an order hint ("Add your TXT records first and wait for them to be validated before adding your CNAME record") and an expectation: "TXT records are typically validated within 5 minutes. If your records haven't been validated after 5 minutes, you can manually retry." + *Retry validation*. |
| Canva [bring your own domain](https://mobbin.com/flows/d31fac4d-9bb1-42f2-83a9-14bc10dd912e) | Checks the name before DNS: "This domain doesn't look like it's been bought yet. Check your spelling or continue anyway." Then "Syncing your domain to the internet. DNS record updates aren't instant … usually done within 20 minutes, but can take up to 72 hours. **We'll email you when it's done.**" with *Use this domain*. |
| Hashnode [add domain](https://mobbin.com/flows/6de89dd4-d3a8-49d0-9ce6-4a8560fb05ce) | Asks once: "Only add example.com" or "Add example.com and set up www.example.com to redirect to example.com" (**Recommended**). Both rows then show Verifying. |
| Vercel [claim domain](https://mobbin.com/screens/50f72208-2525-4367-9875-bd455dcc71be) | Failure in plain words with the next step: "TXT record not found: The verification TXT record was not found. Please add the record shown above to your DNS configuration and wait a few minutes for it to propagate before trying again." DNS record form has a **Comment** field. |
| Tally [domains](https://mobbin.com/flows/1c80b812-54b6-45ff-bbc1-fbd5b699b1a4) | List row with an animated dot and "Verifying DNS records… · Created just now". |

Standouts: apex + www redirect as one recommended choice (Hashnode); time expectation + "we'll tell you when done"
(Canva, Mintlify); registrar sanity check before showing records (Canva).

## 7. Databases: create, connect, backups, restore

| Product | What is good |
|---|---|
| Render [new Postgres](https://mobbin.com/flows/bfdfb26f-c824-492d-9cc2-2a30d7e57865) | Instance type as radio cards with a one-line audience ("For testing out", "Perfect for production use cases"); selected card expands to show RAM, CPU, storage. Storage field: "You can increase storage at any time, but you can't decrease it." Danger actions at the bottom of Info: *Delete*, *Restart*, *Suspend Database*. Access control row has a "Validate IP address" helper. |
| Neon [create project](https://mobbin.com/flows/768c9cf3-200e-4413-a5cf-5671d64f74b5) | Region select with a side card listing what the plan includes ("Scales to zero when inactive"). New project dashboard opens with "Get connected to your new database": Connection string, CLI init, IDE extension, MCP server, dismissible. |
| Replit [database settings](https://mobbin.com/screens/36ed8105-df08-4a6c-ad01-25d0a484e853) | "Connection string. The address and password your app uses to talk to this database. Copy it into any tool that needs to connect." One masked `DATABASE_URL` with copy and reveal; host/port details collapsed under *Connection details*. |
| PlanetScale [restore](https://mobbin.com/flows/b66b691f-8b69-4c6b-a600-c7f7302d4882) | Restore dialog states the model first ("a new branch is created and the schema and data are copied there"), fact rows, new name pre-filled, cost line. |
| Neon [restore snapshot](https://mobbin.com/flows/5e8b3a4a-5792-41cd-ae25-a5a5e0b00f17) | "Here's what will happen" checklist; after restore a **Success!** card with two next steps (*Get connection details*, *Migrate connections and settings*) *(D87 DAT-2, DAT-7)*. |
| AirOps [connect external DB](https://mobbin.com/flows/f605249e-96ba-4854-9bee-e4a038300f90) | Anti-pattern: failure is a toast "Couldn't connect to the provider" with no reason; recovery is "Chat with support". |

Standout for non-experts: Replit's one-sentence definition of a connection string, and the single masked URL with
details hidden.

## 8. Logs and observability

| Product | What is good |
|---|---|
| Render [metrics + event timeline](https://mobbin.com/screens/50504a21-dc6e-4450-a235-ce809c9d3355) | Charts carry markers where events happened; an **Event timeline** beside them lists "Database restarted", "Database unavailable" with icons and who did it. Answers "why did the line jump". |
| Neon [monitoring](https://mobbin.com/screens/c5ee5c89-e7ad-43fc-828a-46315320e455) | Periods when the compute was **inactive are hatched** with a legend entry "Endpoint inactive"; tooltip lists Allocated / Used / Cached. Compute settings card beside the charts. |
| Laravel Cloud [metrics](https://mobbin.com/screens/b1cd2fc4-7079-4628-a8fd-8afe228908ce) | 6h/24h/7d/30d segmented control; each chart has a headline number with an aggregation word ("<0.01% avg."); edge responses split 2/3XX, 4XX, 5XX with totals. |
| Railway [log explorer](https://mobbin.com/screens/5d1a18b8-0500-44cb-81fc-377da4307131) | Multi-service log stream with a coloured left rule per level, red-tinted error rows, a view-options popover (histogram, severity, attributes, wrap, JSON) and tag columns (Service, Deploy, Replica). |
| Better Stack [log search](https://mobbin.com/screens/21b8ee15-e585-4b94-a276-d10532eae129) | Search history dropdown with past queries labelled by source. |
| Cloudflare [observability](https://mobbin.com/screens/ad394819-f3c4-4409-96cc-540329602310) | Live toggle, a 12 Success / 0 Errors summary above the histogram. |

D87 already took level rules, surrounding lines, download and zoom (OBS-1..12). New here: event markers on charts and
hatched "asleep" periods, both directly useful now that hibernation exists (commit 540392a).

## 9. Previews, deployments list and rollback

| Product | What is good |
|---|---|
| Vercel [deployments](https://mobbin.com/flows/b7c3778f-ba2a-473f-8a2f-8a3ee46989c7) | Rows: id, environment with **Current** badge, status dot + duration, branch + commit message, author. After a rollback a banner: "This project was rolled back to qdwezpe70 3 minutes ago. Production domain auto-assignment is disabled." and the current row gets a left accent. |
| Vercel [instant rollback](https://mobbin.com/screens/f10497e6-9a53-4d09-b1fe-e72cebede2a6) | "Rolling back <domain>" shows the Current deployment, then a radio list "To the following deployment" with Previous marked, then "Share a reason for this rollback". |
| Replit [rollback](https://mobbin.com/screens/7f85ac6c-42a5-4440-8ea9-0b2bbcb902ea) | "What will be impacted": Files, Database, Agent memory, each with one sentence. Clear on what a rollback does to data. |
| Mintlify [previews](https://mobbin.com/screens/31bc9279-f1e6-449c-9143-583e558609b4) | Live/Previews segmented toggle; preview rows show branch chip, status, and a change summary ("2 files added, 1 file edited"). |
| Railway [PR environments](https://mobbin.com/screens/a1ee572f-24ca-494c-b1f4-a3d49cbeabd1) | Settings sentence "Environments automatically created by Railway when a pull request is opened and cleaned up when the PR is closed." Toast after enabling: "Future PRs will be deployed". |

Preview search returned few deploy products; most patterns were covered in D87 DPL-6..8. New: "what a rollback does
to your data" (Replit), the rollback banner that stays until undone (Vercel).

## 10. Team, members and roles

| Product | What is good |
|---|---|
| Customer.io [invite](https://mobbin.com/flows/b9a3df57-713b-49a4-8a48-ff447a311cdd) | Role picker opens a side sheet where every role has a description ("Read-only access. Can't view Source and Destination API credentials."). Members table shows **Last login**, a **2FA** column with a lock icon, and "Invite sent" as a chip in the same table. |
| Ditto [invite](https://mobbin.com/flows/43e021a7-64d3-490c-9d34-996e0dbaef1f) | Email chips, permission select, optional message, toast "Invite sent!". |
| Better Stack [invite step](https://mobbin.com/flows/7f5901aa-8c56-4b09-9e88-05bc78d58f15) | Shareable invite link + email list on one card. |

D87 SET-7 covers inline invites and pending invites in the list. New: role descriptions at the point of choice, 2FA
and last-login columns.

## 11. Settings organisation

| Product | What is good |
|---|---|
| Laravel Cloud [settings](https://mobbin.com/screens/ac786e44-e697-4c82-ba1e-d4e3e77e2c61) | Left list split into *Environment* and *Application* groups; each card has a title, one-line description and "Learn more"; rows are label + helper on the left, control on the right. Environment colour swatches *(D87)*. |
| Railway [project settings](https://mobbin.com/screens/a1ee572f-24ca-494c-b1f4-a3d49cbeabd1) | Short left list (General, Usage, Environments, Shared Variables, Webhooks, Members, Tokens, Integrations, Danger). Each section opens with one sentence on what it is. |
| v0 [visibility](https://mobbin.com/screens/0b3c45a5-90d5-4404-b30c-0f2d6748a633) | Select options carry a second line ("Visible to team and any password holders"). |
| Customer.io [account settings](https://mobbin.com/flows/b9a3df57-713b-49a4-8a48-ff447a311cdd) | Settings index as rows with icon, title, one-line description; summary card on the right with usage bars. |

## 12. Usage and resources

| Product | What is good |
|---|---|
| Framer [usage](https://mobbin.com/screens/44d7002e-b00c-4360-93cf-775429ec81a1) | Three numbers (Used, Limit, Over limit), one chart, then breakdown lists with inline bars. |
| Postman [resource usage](https://mobbin.com/screens/36c098cb-d4a0-4511-8b97-c71cb378ace2) | One bar per resource with "0 / 25 runs · Monthly limit resets on …" and an info icon. |
| Vercel [team overview](https://mobbin.com/flows/71dc5ac0-12ea-4c92-8815-c6377d06b62a) | Usage card on the home page with a progress bar and "Spend Management: Alerts only ✓". |

For a self-hosted product the "limit" is the server: disk, memory, CPU. The bar + "resets"/"fills in ~N days" sentence
transfers; plan/upsell parts do not.

## 13. Servers (self-hosted specific)

| Product | What is good |
|---|---|
| Cloudflare [create tunnel](https://mobbin.com/flows/6975b64d-4b04-4522-86ac-7977e0fc14eb) | OS chips (Windows, macOS, Debian, Red Hat, Docker) and architecture chips change the instructions below. Yellow "Security Notice: This token grants access to your account." The command is masked with copy. Under it, **Connection Status: Waiting for your Tunnel to connect…** updates live on the same page. Empty state lists "Common use cases" as cards. |

The closest Mobbin analogue to "add a server". D87 SRV-4/SRV-8 took masking and the connected proof; new is choosing
the OS up front so the command matches, and the live waiting state on the same page as the command.

## 14. Empty states, errors, command palette, mobile

- **Empty states.** Render [overview](https://mobbin.com/screens/b3ff4d88-92b3-406c-b9c1-577cabdc030f): "You haven't
  created any services yet. Deploy in just a few minutes." with four action cards that each say what the type is for
  ("Dynamic web app. Ideal for full-stack apps, API servers, and mobile backends."). Tally
  [domains](https://mobbin.com/flows/1c80b812-54b6-45ff-bbc1-fbd5b699b1a4): icon, "No custom domains yet", one benefit
  sentence, one button. Anti-pattern: Copilot/Spellbook one-line "No projects yet"
  ([screen](https://mobbin.com/screens/5c465bd2-580a-450d-b921-6b6a19fd1f06)).
- **Errors.** Vercel's TXT error (section 6) and Railway's diagnosis (section 3) are the bar: what happened, why, what
  to do, one button. AirOps' reasonless toast and Tines' stack trace are the floor.
- **Command palette.** Replit [palette](https://mobbin.com/screens/9bfad190-392c-4ad0-ba1b-6475cd1bd0d8): actions with
  a grey second phrase ("Restart compute. Restart development environment to clear …"), shortcuts on the right, then
  jump-to sections. incident.io [palette](https://mobbin.com/screens/907900ee-1dca-4726-ae50-9e043eecfbe4): Actions
  first, Navigation second, footer key hints. n8n [palette](https://mobbin.com/screens/28338d7a-25d5-4fd0-8357-9a770b30ac00):
  verbs scoped to the current context ("Create workflow in Personal").
- **Mobile (iOS).** GitHub [workflow run](https://mobbin.com/screens/a3086985-2b47-4048-af7e-81f6941cfab2): steps as a
  full-width list with check/spinner/hollow circles and durations, floating **Cancel workflow** pill above the tab bar.
  Shopify [domains](https://mobbin.com/screens/1574c9dd-23ad-4430-9f6e-ac91dcc5881d): domain, Primary tag, Connected
  chip and one full-width action per row. v0 [deployment sheet](https://mobbin.com/screens/e36ad06c-1c0f-4489-9e92-74e643d87ee1):
  grouped key/value rows, one big bottom button.

---

## Cross-journey patterns

**Agreed by most products.**
1. One primary action per screen, secondary actions as text or ghost buttons.
2. Every field or section opens with one sentence of why.
3. Status = dot/icon + word + time ("Verifying DNS records… · Created just now").
4. Errors quote the cause, then say the next step, then offer one button.
5. Defaults filled in (names, region, size); advanced behind a disclosure that summarises its contents.

**Standouts worth copying.**
- Railway: diagnosis with a one-click fix on config failures.
- Vercel: production checklist inside the project overview, struck through as you go.
- Canva and Mintlify: DNS time expectation and "we'll tell you when it's done".
- Hashnode: apex + www redirect as one recommended choice.
- Render and Neon: event markers and hatched inactive periods on charts.
- Better Stack: a test alert during onboarding.
- Replit: "what will be impacted" on rollback, and a one-sentence definition of a connection string.

**Anti-patterns seen.** Raw stack trace as the error page (Tines). Reasonless failure toast (AirOps). Required
command field with no suggestion (Replit import). Five required marketing questions before value (Better Stack).
One-line empty states with no "why" (Copilot, Spellbook).

---

## Pattern ideas for launchroom (ranked by first-time-user impact)

Paths are under `dashboard/resources/js/`. "Check" means R2/R3 should confirm current behaviour before building;
this pass did not walk the app.

| # | Idea | launchroom screen | Reference |
|---|---|---|---|
| 1 | **Diagnosis + fix button** on config-class failures (wrong port, missing start command, missing variable): plain sentence, then a button that opens the exact field pre-focused. Builds on `features/service-status/remedy.ts`. | Deployment page failure card `features/deployments/failure-card.tsx` | Railway [failed deploy](https://mobbin.com/screens/a772bb45-e352-4362-bcb6-48ba146bd3e9) |
| 2 | **Detected build shown as editable "we found" rows** (framework logo, build command, start command, port) with a "verify" sentence; everything else under one disclosure whose label lists what is inside. | Add service sheet `features/add-service/github-form.tsx`, `import-plan-asks.tsx` | AWS Amplify [settings](https://mobbin.com/screens/4e197c45-1b5a-46e6-a886-ecc0ac8baaaf) |
| 3 | **Production checklist on the project overview** (Add a domain, Turn on backups, Invite a teammate, Set up alerts), struck through when done, dismissible, separate from onboarding. | Project canvas / overview `pages/projects/canvas.tsx` | Vercel [overview](https://mobbin.com/flows/5a5c97f3-f719-49c1-b42b-3c1dc9c9dd53) |
| 4 | **First deploy success page with Next steps** (domain, previews, backups, alerts) and a live link; check against D87 PRJ-1 first-live card. | `features/onboarding/`, first-live card | Vercel [congratulations](https://mobbin.com/screens/5ee539fb-a465-4722-aa9b-1dd5958b3676) |
| 5 | **Apex + www as one choice** when adding a root domain ("Add example.com and redirect www", Recommended). | Domain setup `features/domains/apps-domain-setup.tsx` | Hashnode [flow](https://mobbin.com/flows/6de89dd4-d3a8-49d0-9ce6-4a8560fb05ce) |
| 6 | **DNS time expectation and notify-when-done**: "Usually a few minutes, can take up to a day. We'll notify you when it works." plus a visible auto-recheck time and *Check now*. | `features/domains/dns-check-result.tsx` | Canva [syncing](https://mobbin.com/flows/d31fac4d-9bb1-42f2-83a9-14bc10dd912e), Mintlify [retry](https://mobbin.com/flows/0d93a267-d24d-4395-9c09-1ad50171817d) |
| 7 | **DNS failure in sentence form**: "We looked up example.com and found A 1.2.3.4. It should point to 5.6.7.8." with the wrong value next to the expected one. | `features/domains/dns-check-result.tsx`, `certificate-problem.tsx` | Vercel [TXT not found](https://mobbin.com/screens/50f72208-2525-4367-9875-bd455dcc71be) |
| 8 | **Platform-provided variables listed** under a collapsed "N variables added by launchroom" with one-line descriptions, so users know `PORT` and database URLs exist. | Variables tab `features/variables/` | Railway [variables](https://mobbin.com/flows/84014461-526a-4c41-89a9-f211c4606508) |
| 9 | **"Trying to connect a database?" hint** in the variables tab when the project has a database and the service has no reference to it; one click adds the reference. | `features/variables/reference-input.tsx` | Railway [hint row](https://mobbin.com/flows/84014461-526a-4c41-89a9-f211c4606508) |
| 10 | **Optional note per variable** ("Where to rotate, or who to contact"). | `features/variables/variable-dialog.tsx` | Vercel [add variable](https://mobbin.com/flows/71dc5ac0-12ea-4c92-8815-c6377d06b62a) |
| 11 | **Per-environment comparison view** for variables (key rows, one column per environment, blank cell flagged). | Variables tab, environments | StackAI [variables](https://mobbin.com/flows/6a95a934-e326-40b4-b516-0c7c2e751cc0) |
| 12 | **Connection string defined in one sentence** with one masked URL, copy and reveal; host/port/user behind "Connection details". | Database service panel, connect section | Replit [database](https://mobbin.com/screens/36ed8105-df08-4a6c-ad01-25d0a484e853) |
| 13 | **"Get connected" cards** right after creating a database (From your app via reference, From your laptop via remote access, With a GUI tool), dismissible. | Database panel after create, `features/remote-access/` | Neon [dashboard](https://mobbin.com/flows/768c9cf3-200e-4413-a5cf-5671d64f74b5), Supabase [home](https://mobbin.com/screens/59920623-3a94-4343-b192-ca168e9eb900) |
| 14 | **Size presets as radio cards with an audience line** ("For trying things out", "For a busy production app") that expand to show memory/CPU. Check vs D87 CNV-11. | Scaling settings, Add database | Render [instance type](https://mobbin.com/flows/bfdfb26f-c824-492d-9cc2-2a30d7e57865) |
| 15 | **Irreversibility notes on the field**, e.g. "You can grow a volume later but not shrink it." | Volume / disk size fields | Render [storage](https://mobbin.com/flows/bfdfb26f-c824-492d-9cc2-2a30d7e57865) |
| 16 | **Event markers on metric charts** (deploys, restarts, wakes, OOM kills) with a side timeline. | `features/metrics/metric-card.tsx`, service metrics | Render [metrics](https://mobbin.com/screens/50504a21-dc6e-4450-a235-ce809c9d3355) |
| 17 | **Hatched "asleep" ranges** on charts for hibernated services, with a legend item. | `features/metrics/`, `features/hibernation/` | Neon [monitoring](https://mobbin.com/screens/c5ee5c89-e7ad-43fc-828a-46315320e455) |
| 18 | **Hibernation consequence banner** in plain words: "This app sleeps after 15 minutes without visitors. The first visit after that takes a few seconds." | `features/hibernation/hibernation-strip.tsx`, panel | Render [banner](https://mobbin.com/screens/f1a73214-011a-4e6e-9dc3-5bb76df5a5b0) |
| 19 | **Wake page streams real steps** ("Request received", "Starting your app", "Ready") with a "Why am I seeing this?" link. Check `wake-screen-preview.tsx`. | Edge wake page, `features/hibernation/wake-screen-preview.tsx` | Render [cold start](https://mobbin.com/flows/a973640e-c916-499d-80c8-6b21d77918cf) |
| 20 | **Rollback says what happens to data**: "Code and settings go back. Database contents and volumes stay as they are." | `features/deployments/rollback-rows.tsx` | Replit [rollback](https://mobbin.com/screens/7f85ac6c-42a5-4440-8ea9-0b2bbcb902ea) |
| 21 | **Persistent rolled-back banner** on the deployments list until a new production deploy ("Production runs an older deployment since 3 min ago. New pushes still deploy."). | Deployments tab `features/deployments/deployments-tab.tsx` | Vercel [banner](https://mobbin.com/flows/b7c3778f-ba2a-473f-8a2f-8a3ee46989c7) |
| 22 | **Add server: pick the OS/host first** (Ubuntu, Debian, a cloud provider image) so the command and notes match; live "Waiting for the server to connect…" on the same page. Check vs D87 SRV-8. | `pages/servers/create.tsx`, `features/servers/add-server.tsx` | Cloudflare [tunnel](https://mobbin.com/flows/6975b64d-4b04-4522-86ac-7977e0fc14eb) |
| 23 | **Test notification during setup** ("Send a test alert") right after adding a channel, with the result inline. | Notifications settings `features/alerts/add-channel.tsx`, onboarding | Better Stack [onboarding](https://mobbin.com/flows/7f5901aa-8c56-4b09-9e88-05bc78d58f15) |
| 24 | **Role descriptions at the point of choice** and **2FA + last sign-in columns** in the members list. | `pages/settings/team.tsx` | Customer.io [invite](https://mobbin.com/flows/b9a3df57-713b-49a4-8a48-ff447a311cdd) |
| 25 | **Empty states that sell the next step**: icon, one benefit sentence, one button; for the empty project list, typed start cards with a "good for" line. | Projects index, domains, previews, backups empties | Render [overview](https://mobbin.com/screens/b3ff4d88-92b3-406c-b9c1-577cabdc030f), Tally [domains](https://mobbin.com/flows/1c80b812-54b6-45ff-bbc1-fbd5b699b1a4) |
| 26 | **Template deploy gated by per-service readiness cards** ("Ready to deploy" / "Needs 1 value") so required variables are visible before Deploy. | `pages/projects/templates.tsx`, `features/templates/` | Railway [template](https://mobbin.com/flows/5973e16c-f6df-4e4a-bf98-839da06485e4) |
| 27 | **Command palette verbs with a second phrase and context scope** ("Redeploy web. Rebuild from the latest commit"), Actions before Navigation. | `features/command-palette/command-palette.tsx` | Replit [palette](https://mobbin.com/screens/9bfad190-392c-4ad0-ba1b-6475cd1bd0d8), incident.io [palette](https://mobbin.com/screens/907900ee-1dca-4726-ae50-9e043eecfbe4) |
| 28 | **Phone deployment view**: full-width step list with state icons and durations, floating Cancel pill above the bottom bar. | Deployment page at phone width, `features/app-shell/phone-nav.tsx` | GitHub iOS [run](https://mobbin.com/screens/a3086985-2b47-4048-af7e-81f6941cfab2) |
| 29 | **Fact tiles say what is missing** ("Last backup: never", "Domain: only the generated one") instead of a dash, each linking to the fix. | Service panel facts `features/service-panel/runtime-facts.tsx` | Supabase [home](https://mobbin.com/screens/59920623-3a94-4343-b192-ca168e9eb900) |
| 30 | **Select options with a second line** wherever a choice has consequences (preview visibility, backup destination, access presets). | Shared `components/` select, preview settings | v0 [visibility](https://mobbin.com/screens/0b3c45a5-90d5-4404-b30c-0f2d6748a633) |

## Still open from the November round

D87 lists what was built. This pass did not re-verify the app; R2/R3 should check these, which the research above
touches again: CNV-11 (size presets), CNV-14 (inline add-variable row), DAT-5/DAT-8 (grid pager, console presets),
OBS-11/OBS-12 (log download, histogram zoom; `features/log-explorer/download.ts` and `zoom.ts` suggest built),
SRV-6 (topology by place), PRJ-9 (database presets).
