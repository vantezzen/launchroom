# R4: Mobbin research, the import experience (2026-12-05)

Research for "import your projects": connect another platform (hosted PaaS by API token, another self-hosted panel,
or a plain Docker host), discover projects, apps, databases, domains and cron jobs, pick some or all, review the
mapping, recreate everything, copy database data, guide a domain cutover. The job runs long, can partly fail and must
resume.

17 Mobbin searches, all web. Every reference below was opened (inline preview or the full-resolution image). Links go
to the Mobbin screen or flow. Patterns already recorded in [R1](../2026-11-ux-sweep/01-mobbin-research.md) (Vercel
import, Mintlify DNS records, Canva "we'll email you", Hashnode apex + www, Railway template readiness cards, Neon and
PlanetScale restore) are referenced, not repeated.

**Coverage.** Strong on Mobbin: Linear (import assistant), Neon (import data), PlanetScale (workflows, cutover),
ClickUp (Notion import), Base44 (migrate from another platform), Laravel Cloud (create app, add database), Savee,
Klaviyo, PandaDoc, Square, Shopify, Zoho CRM. **Not found:** a hosted PaaS that imports from another PaaS (no
Railway, Render, Netlify or Vercel "import from provider" flow came up); Laravel Cloud has no import or env-variable
flow on Mobbin (searched by name, results were Railway and Cursor). Nothing below describes those from memory.

---

## 1. Importing from another provider

| Product | What is good |
|---|---|
| Linear [import assistant](https://mobbin.com/screens/938149bc-0e08-4f17-92ab-bf98681e805c) | Import lives in Settings as a quiet list: one row per source (logo, name, chevron) under "Import assistant: If you use another service to track issues, this tool will create a copy of them in Linear." The word **copy** sets the mental model: nothing at the source moves. Past runs sit below as "Previous imports" with "15 issues and 0 users imported" and a Completed chip ([screen](https://mobbin.com/screens/13eef89b-e17e-4ee7-bde4-8d3afa7455d4)). |
| Linear [select workspace](https://mobbin.com/screens/904aaae9-b79f-4ca7-b715-5da42330ab36) | A four-step stepper on one centred card: *Select workspace, Select teams, Map users, Confirm*. Each step is one question in a sentence heading ("Select Linear workspace to import"), two short paragraphs of consequence ("The import will be recorded in the audit log and owners and admins in the source workspace will be informed."), one radio list, Back and Next. An *Exit* link top-left, never a modal. |
| Base44 [source picker](https://mobbin.com/screens/7f3069b4-1ec3-4d14-8864-d46d50103221) | "Import existing project. Choose where to migrate a project from": six logo cards in a 2-column grid, each with the source name and one line of **what comes across** ("Migrate entities, data, and React ..."). Selection is a filled check in the corner plus a darker border; one Continue. Reached from a "Migrate from another platform" item in the create menu ([flow](https://mobbin.com/flows/cac8cb74-5d72-4c02-8239-548299eecd64)). |
| ClickUp [source of import](https://mobbin.com/screens/9ddcda22-9975-4d10-9cf3-ed09ea0a9af5) | "Step 1. Select Source of Import": logo tiles in a 3-column grid; once one is picked the others grey out and the button names the source: **Import from Notion**. Next step ([screen](https://mobbin.com/screens/b4ebf8ec-dc98-46d3-9e06-0df8c13c0907)) offers a segmented scope switch, *Entire Notion Workspace / by Pages/Databases*, above numbered prep instructions. "To move to next step press Enter" hint in the corner. |
| HubSpot [data integration](https://mobbin.com/flows/586fb102-5242-4727-99c8-e1357943c698) | Three doors with one line each: *Import from a file* (one-time), *Sync from apps* (keep in sync), *Migrate your data* (a specialist helps). Shows that "import once" and "keep syncing" are separate promises and should never blur. |

Common: a source picker of logo cards with one line of what is imported, then a short stepper. Standouts: Linear's
"create a copy" framing and audit-log sentence, ClickUp's whole-workspace vs pick-some segmented control and the
button that names the source. Anti-pattern: Plane's [CSV importer](https://mobbin.com/flows/778c9ad6-c3d1-42ef-81ab-8b20fb105290)
ends in a migrations table with "Sr No., Total Batches, Imported Batches, Re Run" columns: internal job vocabulary
as the user's result.

## 2. Connecting an account with an API token

| Product | What is good |
|---|---|
| Base44 [Shopify credentials](https://mobbin.com/screens/b187fe8c-4d65-48a0-8c6b-adf9ce49d496) | Source logo in the dialog title ("Bring your Shopify store to Base44"). Each credential field has a **breadcrumb path to where you get it** under its label ("Shopify Dev Dashboard → Apps → your app → Settings"). A neutral reassurance box above the buttons: "Connecting your Shopify credentials lets Base44 securely read your store data during migration only. Nothing in your Shopify store will be modified." Footer: "Need help? Check our documentation". Failure ([screen](https://mobbin.com/screens/4cba91aa-e4e5-429d-814e-5136f73d3605)) adds a red box under the reassurance with the cause and the code: "Failed to get Shopify access token. Check your Client ID and Secret. (HTTP 400)"; fields keep their values. |
| Twingate [connect integration](https://mobbin.com/screens/e15687ca-e18a-4e48-bb16-9f25e709c757) | One masked field with an eye toggle, one full-width Connect. The intro says what you get once connected and which account role must create the key ("Use a 1Password administrator account to generate and paste ..."), with Learn more. Error inline under the field: "Unauthorized access. Check that you have the right credentials and access, then retry". |
| Mintlify [generate credentials](https://mobbin.com/screens/f713ae9c-ed95-456a-adca-5347cd7ee430) | Seen from the issuing side, the best scope presentation found: a 2-column grid of permissions, each a bold verb phrase ("View projects") with one plain line ("View project details and history"), green checks, "Enable all" toggle. "You'll see the client ID and secret once." in the subtitle. |
| OpenAI Platform [save your key](https://mobbin.com/screens/cf614c48-5aa6-4429-a4fe-5ccda5aaff38) | Permissions as a list of resource rows with a right-aligned Read / None value and "3 selected permissions" at the foot. A compact way to show "we only read". |
| Laravel Cloud [GitHub authorize](https://mobbin.com/flows/d52335b5-25cb-4573-a86a-55f316bb0d70) | Entry screen "Let's ship your first application" is three provider logos stacked like cards over one button "Connect to GitHub" and a quiet "Don't have a GitHub account? Use another option". The provider page then lists exactly what is granted ("Read access to metadata", "Read and write access to administration, code, and pull requests") and says where you go next. |

Common: say what the token can do and what will never happen, put "where to find it" next to the field, show the
error under the field with the provider's reason. Standout: Base44's two-sentence reassurance ("read ... during
migration only. Nothing ... will be modified.") and the path breadcrumb. Anti-pattern: AirOps
[database connect](https://mobbin.com/flows/f605249e-96ba-4854-9bee-e4a038300f90) fails with a toast "Couldn't connect
to the provider" that disappears, no reason, recovery is "Chat with support" *(also in R1 §7)*.

## 3. Discovery results and picking many

| Product | What is good |
|---|---|
| Savee [found boards](https://mobbin.com/screens/98d0e2bd-1138-4cd1-b0d1-149c97b67117) | The result is a sentence with counts as chips: "Nice, we found **6 pins** and **2 boards**", then "Select which boards you want to import." Two rows only, each with a thumbnail, name (editable pencil), "3 pins" sub-count and a per-item option on the right (Private toggle). Select all above, one pill button "Start importing". Picture → number → words, no table. |
| ClickUp [upload completed](https://mobbin.com/screens/73fc4f76-58c0-4279-af72-2bbe75451f47) | A large tinted card with the source logo on the left, a "Data upload completed!" list on the right with an icon, noun and count per kind: Documents found 1, Databases found 1, Tasks found 19, Attachments found 4. The inventory reads in two seconds. |
| Teachable [import content](https://mobbin.com/screens/ae9e1d70-d996-40dc-8ec4-5f5d9fec5923) | Two-level tree: section rows with a checkbox that selects their children, child rows indented under them. *Select all* and *Select none* as two small buttons above. Import stays disabled until something is picked. |
| Workable [select employees](https://mobbin.com/screens/8c1dba37-aff1-49c3-836b-ce73d78cb593) | Rows with a name and a one-line subtitle, a per-row dropdown (profile template) on the right, header checkbox for all. The primary carries the count: **Import 3 employees**. Left rail shows the four steps with checks. |
| Laravel Cloud [repository list](https://mobbin.com/screens/47d7d59e-6942-47a4-bd16-c0f65928e40e) | Account switcher + search above a short list with relative dates ("5 days ago"), and a calm green confirmation under it: "10 repositories fetched". Discovery reports its own completeness. |

Common: a headline count, one row per object with a sub-count, select-all, the primary names how many. Standouts:
Savee's sentence-with-chips headline, ClickUp's per-kind inventory, Workable's count in the button. No product showed
per-item **eligibility** ("can't import this one, here's why"); launchroom has to design that itself (see synthesis).

## 4. Review and mapping before running

| Product | What is good |
|---|---|
| Linear [recap](https://mobbin.com/screens/07969196-1fee-46e0-85b4-39972001d7fc) | "Let's recap before starting the migration. Your migration from source workspace **linear.app/slmobbin01** is ready to start. We found:" then one bordered strip of five stat tiles (2 Teams, 3 Users, 0 Initiatives, 2 Projects, 15 Issues), each a big number over an icon + noun. "You can go back to edit your choices." Primary **Start import**. The whole review is a number strip and one sentence. |
| Clay [review checks](https://mobbin.com/screens/f2f126f6-d9c1-47e6-a801-39b1b67c5f11) | Review as three check rows with a status icon each: *Columns are valid* ⚠, *Rows have contact info* ⚠, *Values properly formatted* ✓. Below, one red box names the blocking problem in plain words with the fix and a guidelines link. Import is disabled while a check fails. |
| Subframe [review import](https://mobbin.com/screens/ad96d819-8924-42df-bc9d-54825496359d) | The review shows the **things themselves** (colour swatches with names and hex values), not rows of fields. One grey warning at the top says exactly what was dropped and why. A "+ 77 new" chip in the footer beside Back / Import. |
| ClickUp [map fields](https://mobbin.com/flows/d179f1f7-daf7-41e5-a750-df62db769f60) | Mapping as pairs: *Incoming value → Destination value* with an arrow between and a dropdown per destination, a header chip "5 of 5 values mapped", a side panel "Data preview for Status". Only fields that **need** mapping are shown ("These fields have values that must be mapped"). |
| Melio [review vendors](https://mobbin.com/screens/997a8e01-8187-42f8-9c77-cc7fc6fb5303) | Partial readiness stated as a choice: "2 of 10 vendors are ready to import. You can import them now or resolve errors for 8 vendors." Toggle "Show only vendors with errors". Primary **Import 2 vendors** next to *Re-upload file*. |

Common: a recap the user can take in at once, problems stated per check, the button carries the count. Standouts:
Linear's stat strip, Clay's check rows with one blocking reason, Melio's "import the ready ones now or fix the rest".
Anti-pattern: the field-by-field grids (Square [review items](https://mobbin.com/screens/473cf217-f05b-434e-a27c-c25d9df16933),
Xero, Remote, QuickBooks) make the review a spreadsheet the user has to audit cell by cell.

## 5. Long-running, multi-item progress

| Product | What is good |
|---|---|
| PandaDoc [importing files](https://mobbin.com/screens/f7443f66-5e59-433b-a611-deebd86db562) | Headline is the count: "Imported 1 of 4 files". One row per item with a status icon (filled check, spinner) and a status line under the name: "Imported", "Processing...", "Uploading 90%". *Cancel import* below. Weak: "Keep this window open so your bulk import can continue uninterrupted." |
| Klaviyo [imports tab](https://mobbin.com/screens/0bcc5375-69fe-4eda-91f6-8b28ca3a5e8b) | The running import is a card with a bar and the sentence launchroom needs: "You can stay on this page, or navigate away without affecting the import. Profiles will automatically appear in your list once the import completes." A finished run is a second card: date, **Completed with errors** chip (amber, with ⚠), "1/3 rows imported", then two action rows: what was skipped + *Download error file*, and *Upload new file* to retry. |
| Contractbook [import in background](https://mobbin.com/screens/f4654d56-94ee-455f-93a7-afd17b24b2ce) | The import becomes a place: a sidebar entry "Importing... (33%)" under an Imports group and the same chip in the top bar, so it is reachable from anywhere. Banner: "We're importing your contracts and extracting their data. You'll be notified via email once the import is complete." |
| Hashnode [import in progress](https://mobbin.com/screens/007e2526-7e04-4d12-830c-b38979eba378) | A calm centred card: icon, "Subscribers import in progress", spinner, the file name in a recessed pill, and "You can leave this page while the upload is in progress. You will receive an email and notification once it's complete." |
| PlanetScale [workflow](https://mobbin.com/screens/19f9fbdc-817d-4ece-9f4a-3caa31c9337f) | A job page for a data move: name + **Running** and **Verified data** chips, *Cancel workflow* (red outline) top right, a fact grid (tables, source, destination, copy duration 58s, total duration), then a source → destination diagram (see §8), then raw workflow logs at the bottom for experts. |

Common: count headline, per-item rows with a status word, a "you can leave" sentence, email or notification on
finish. Standouts: Klaviyo's "navigate away without affecting the import" and its finished card with two recovery
rows, Contractbook's sidebar entry for a running import. Anti-pattern: Lyssna
[importing data](https://mobbin.com/screens/915a036a-f15d-448c-b977-f8360bacbebb) "Do not close the window or navigate
away from this page." and Employment Hero "Please do not close this": a long job held hostage by a tab.

## 6. Completion, summary and DNS cutover

| Product | What is good |
|---|---|
| Shopify [import summary](https://mobbin.com/screens/8335ff2d-27c1-43b9-98ab-efbf04d0b2e8) | A short dialog: one paragraph saying what happened including the side effect ("Importing overwrote any existing customer that have the same email or phone number. We sent you an email with additional details"), then fact rows: Successfully imported 9, **Failed to import 1** (row expands), Duplicates skipped 0. Primary *View segment*. |
| Workable [partial success](https://mobbin.com/screens/0bd3f7cb-3199-4ce0-98de-2fe47db02b83) | Success headline first ("You successfully imported 1 employee"), then one amber card for the rest: "2 employees could not be imported" with one action. Partial failure is a second card, not a red page. |
| Square [summary](https://mobbin.com/screens/a13e0b6c-1806-4f5c-a390-956c0fe93ad5) | Two rows with count pills: Imported 0 (green), Failed "Rows 2-11" 10 (red) with **Fix and reimport** right on the failed row. The fix sits on the problem. |
| Zoho CRM [migration finished](https://mobbin.com/screens/f75c7000-ddb8-4dc9-92d2-8e5d47e83b08) | Source icon → green check → destination logo as the hero: a picture of "it moved". Then per-module rows: status, added, updated, skipped, total. |
| Manus [connect domain](https://mobbin.com/screens/0d0d04dc-126a-453b-82df-7b9378ea25dd) | One card per hostname (apex and www separately) with an amber clock, "Please finish the configuration. Time remaining: 1h 58m", *Check again* (primary) and *Disconnect*. Inside: a segmented *Configure using A record / Configure using CNAME*, one record row with copy buttons, "How to configure" and a propagation note. The connect dialog pre-checks "Set up both content-mobbin.com and www.content-mobbin.com" (**Recommended**) ([screen](https://mobbin.com/flows/1204eab4-4c5b-42e9-9d25-1042eb6f59ef)). |
| Peerlist [custom domain](https://mobbin.com/screens/44988112-1b58-4f3d-b32b-843ff61a747a) | Step 1 / Step 2 on one page. Step 2 shows **A Record (recommended)** first, then "or add the following CNAME record (Note: do NOT add both A and CNAME record)". Status "⚠ Domain not configured yet." beside *Check configuration*. Help articles as registrar chips: GoDaddy, Namecheap, Cloudflare. |

Common: success first, failures as a separate actionable row, a status per hostname with a re-check. Standouts:
Square's fix on the failed row, Manus's per-hostname cards with A/CNAME switch, Peerlist's registrar help chips. For
launchroom the cutover is the step with real risk; §8's PlanetScale pattern is the better model for it than any
domain screen.

## 7. Laravel Cloud

| Screen | What is good |
|---|---|
| [Let's ship your first application](https://mobbin.com/flows/d52335b5-25cb-4573-a86a-55f316bb0d70) | Empty page, three provider logos as a small fanned stack, one sentence, one button. Alternatives as a quiet link. |
| [Repository picker](https://mobbin.com/screens/47d7d59e-6942-47a4-bd16-c0f65928e40e) | Tabs *Import a repository / Use a template*; account + search; short list; "10 repositories fetched" confirmation (see §3). |
| [Add resource](https://mobbin.com/flows/5b3d9862-e6ec-4817-aff8-c9f93a4b5916) | On the environment canvas a dashed "Add resource: Database, cache, buckets, WebSockets" node opens a dark menu where every entry says **"Create or connect a ..."**. Connecting existing things is a first-class verb, beside creating. |
| [New database cluster](https://mobbin.com/screens/1dae1e17-845c-47dd-9983-864f97375d48) | Name, Type, Region, then three radio cards (Dev, Prod, Scale) with one spec line each ("Flex (1 vCPU · 2 GiB RAM) · 20 GB storage · 7 days backups"); *Custom configuration* link; a full-width primary; a tinted footer with the consequence that updates with the choice ("This database cluster will cost $24.00 per month + ..."). After creation the canvas gains a Database node with its facts ([screen](https://mobbin.com/screens/742e6e1b-5d3f-4ef5-a8c9-9c4d13fcbc2f)). |
| [Deployment details](https://mobbin.com/flows/7a7a20dc-bcc4-4013-a9d9-f06531e61beb) | Named steps with Pending / Finished / Skipped and durations, bottom toast with Cancel *(R1 §3, D87)*. The same step list reads well for a per-item import run. |

What to take: the resource is shown as the thing it becomes (a canvas node), the consequence line under the primary,
and "create or connect" phrasing. Laravel Cloud has no import or migration flow on Mobbin.

## 8. Database copy and cutover

| Product | What is good |
|---|---|
| Neon [import data](https://mobbin.com/screens/8c5d99e3-4d92-4df7-8b46-8f3b4651f160) | A side panel with two numbered accordion steps: **1 Check compatibility**, **2 Import data**. Top line sets the safety model: "This tool checks compatibility before creating a copy of your data in Neon. Your source database remains untouched." Step 1: paste a connection string, *Run Checks*, a "Running checks..." box; on success the step number turns into a green check and step 2 opens with "We'll copy your data to a new branch." plus a size note ("If your database is larger than 10 GB ... contact us") and *Start Import*. Failure ([screen](https://mobbin.com/screens/7062eab1-79fa-422a-b458-8e0efe3ab1cf)) is a collapsible warning inside step 1: "Cannot connect to the source database ... Please check your connection string and try again." During the copy the branch page carries a blue banner "Database import in progress" ([flow](https://mobbin.com/flows/a15904ee-ae55-46a9-b1bf-cfb6a3ac6924)). |
| PlanetScale [verify then switch](https://mobbin.com/screens/0d1f95a1-2eeb-4cea-b93a-214e2cd9bc92) | The best cutover screen found. A two-box diagram: source (tables listed, each "Initial rows copied", then "Replicating newer changes...") with a "Serving primary and replica traffic" pill on top, a dotted arrow "Replicating data to target", "Replication lag: 0s", and the target box. Below, the state of the world in one bold line: "The source keyspace is currently serving all traffic." Then the safe order: "Before switching traffic, we will verify the data consistency across keyspaces." **Verify data** (primary), and a quiet row "You may choose to skip this step if you're aware of the risks." with *Switch all traffic* as a secondary. While verifying: "Verifying data consistency across keyspaces. 0% verified. 1m 35s remaining". After: "✓ Data verified 23 minutes ago" with *Switch all traffic* now primary ([screen](https://mobbin.com/screens/19f9fbdc-817d-4ece-9f4a-3caa31c9337f)). |
| PlanetScale [import card](https://mobbin.com/flows/5feb0f38-e934-456a-91a3-9d1c32eaeb0e) | Empty state with two equal cards: *Start with an empty database* / *Import from an existing database* ("Import an existing internet-accessible MySQL database into PlanetScale with no downtime."). Import is a peer of create, not a hidden menu item. |
| PlanetScale [deploy request](https://mobbin.com/flows/f7c7d4bb-61fb-4515-b00d-4ef6afe880d2) | Per-table rows with their own bars and "Not started / Completed", then "Deployment completed successfully" and a **revert window**: "Need to revert these changes? ... Time remaining to revert: 29:53" with *Revert changes* and "No thanks, I won't need to revert". |

Standouts: Neon's "check before copy" with "your source remains untouched", PlanetScale's diagram + "who serves
traffic now" + verify-before-switch, and the timed revert window.

---

## Synthesis for launchroom

### Proposed step structure

A full page in the `narrow` layout with the `Wizard` (step in the URL) for steps 1 to 4; from step 5 on, the import
is an object with its own page that the user can leave and return to.

1. **Source.** `ChoiceTiles` of source logos in three groups: hosted platforms (token), self-hosted panels (URL +
   token), a Docker host (connect it as a server first). One line per tile of what comes across ("Apps, databases,
   domains and cron jobs"). Picking one names the primary: **Connect Railway**. (Base44, ClickUp, Linear.)
2. **Connect.** One masked token field with "Where to find it" as a path under the label and a Learn more to the
   source's docs page. A recessed box with **What launchroom can do with it** as two or three check rows (read
   projects, read environment variables, read database contents) and one sentence: "launchroom only reads from
   Railway. Nothing there is changed or deleted." A required scope that is missing fails in place: "This token can't
   read environment variables. Create one with the Read variables scope." Validation runs on Connect, shows a
   `LiveWait` ("Checking the token"), and on success turns into a connected row (logo, account name, Change).
   (Base44, Twingate, Mintlify, Neon.)
3. **Choose.** The discovery result as a sentence with count chips: "Found **4 projects** with **9 apps**,
   **3 databases** and **6 domains**." A segmented control **Everything / Choose projects** (ClickUp's scope switch);
   *Everything* is the default for 1 to 2 server users. *Choose* shows one card per source project (logo or initials,
   name, sub-counts as small chips, a checkbox), select-all above. Inside a card, its apps, databases and domains as
   compact rows with a per-item state: ready (no mark), **Needs a choice** (amber ⚠ + the question), **Can't import**
   (grey, the reason in one line, e.g. "Uses a managed queue launchroom doesn't run"). Primary carries the count:
   **Review 3 projects**. (Savee, ClickUp inventory, Teachable tree, Workable.)
4. **Review.** Top: a stat strip of what launchroom will create (Projects 3, Apps 8, Databases 3, Domains 6,
   Cron jobs 4), like Linear's recap. Then one card per launchroom project drawn as a **mini canvas** (the same nodes
   the project canvas uses: app nodes linked to their database node). This is where grouping lives: when two source
   apps share one database, launchroom proposes one project and says why in one line ("api and worker share
   postgres-main, so they go into one project"), with *Keep separate* as a quiet action. Below the cards, an
   `AttentionSummary` titled "Needs you" listing only the items that need a decision (name clash, server choice,
   a database too large for the free disk, a cron job with an unsupported schedule), each with its one fix inline.
   Everything that maps cleanly stays folded ("21 of 24 map without changes"). Consequence line under the primary,
   Laravel Cloud style: "Copies about 14 GB of data. Your apps on Railway keep running until you switch domains."
   Primary **Start import**. (Linear, Clay, Melio, Subframe, Laravel Cloud.)
5. **Import run** (its own page, reachable from a sidebar entry while it runs, like Contractbook). A hero with the
   overall count ("4 of 8 apps ready") and one sentence: "You can close this page. The import keeps going and you
   get a notification when it's done." Then a `StepList` per project: create services, copy variables, copy data
   (per database a bar with size and estimate: "6.1 of 14 GB, about 20 min left"), deploy, health check. A failed
   item expands with the cause and its one fix (**Retry this app**, **Skip it**), the others keep going. Resume after a
   restart reads as a quiet row: "Picked up where it stopped at 14:02." (PandaDoc, Klaviyo, Hashnode, PlanetScale.)
6. **Done, then switch domains.** Summary first, never greener than its worst row: "7 of 8 apps run on launchroom.
   1 needs a look." The failed one is a row with its fix (Square). Next steps as a short list of rows: open each
   project, compare the generated address with the old one, then **Switch domains**.
7. **Domain cutover** (per domain, PlanetScale model). A two-box diagram: old platform (logo) and launchroom, with a
   pill on the side that serves traffic now: "Railway serves app.example.com". Under it: "Before you switch, check
   the app on its launchroom address." with **Open launchroom address** and a check row "Looks right". Then the
   records per hostname (Manus/Peerlist style: A recommended, CNAME as the alternative, copy buttons, registrar
   help chips) and a `LiveWait` "Waiting for app.example.com to point here", with "DNS changes usually show within
   minutes, sometimes up to a day." Once it points here: "✓ launchroom serves app.example.com". For databases that
   kept changing at the source during the import, offer a final **Copy latest data** before the switch, stated as
   a consequence ("Copies changes made since 14:02. Writes on Railway during the copy are lost.").

### Components to reuse or build

- Reuse: `Wizard`, `ChoiceTiles`, `OptionCards`, `LiveWait`, `StepList`, `AttentionSummary`, `HeroCard` with
  **What happens** rows (docs/design-system.md §13), the canvas node components for the review mini canvas.
- Build `CountSentence`: a headline sentence with inline count chips ("Found 4 projects with 9 apps"), reused for
  discovery, review and run headlines.
- Build `ScopeRows`: the "What launchroom can do with it" check list for token steps (read-only scopes with one line
  each), shared by every source.
- Build `SourceProjectCard`: logo, name, sub-count chips, checkbox, collapsible item rows with ready / needs a choice
  / can't import states (each with a non-colour cue).
- Build `TrafficSwitch`: the two-box source → launchroom diagram with a "serves traffic" pill, used by the domain
  cutover and the final data copy.
- Build an `ImportRun` page shell: hero with overall count + leave-this-page sentence, per-project `StepList`, per
  database `TransferBar` (bytes, rate-free estimate, resumes from the last checkpoint).
- Sidebar entry and ⌘K item for a running or unfinished import ("Import from Railway, 4 of 8"), plus a notification
  on finish and on a step that needs the user.

### Copy tone

- Lead with safety in plain words, once per step: "launchroom only reads from Railway." "Nothing there is changed or
  deleted." "Your apps on Railway keep running until you switch domains."
- Name the source in buttons and headings: **Connect Railway**, **Import from Coolify**. Source platform names are
  allowed as labels; launchroom's own copy never compares itself to them.
- Counts carry the meaning: "Found 4 projects", "Review 3 projects", "4 of 8 apps ready", "7 of 8 apps run on
  launchroom. 1 needs a look."
- Say what an item needs as a question the user can answer: "Which server should postgres-main run on?", not
  "Conflict".
- Time expectations as ranges with a reason: "about 20 min left for 14 GB", "DNS changes usually show within minutes,
  sometimes up to a day."
- Lowercase launchroom, sentence case, no em dashes, no "just/easy/simple/very/really", no "·" separators in
  sentences.

### Anti-patterns to avoid

- "Do not close this window" (Lyssna, Employment Hero, PandaDoc). The import is a server-side job with its own page.
- Field-by-field review grids (Square, Xero, QuickBooks, Remote). Review is a recap, a picture of what gets built,
  and a short "Needs you" list.
- Internal job words as results ("Total Batches", "Re Run", Plane). Say apps, databases, domains.
- An error toast without a reason (AirOps). Errors sit on the item, keep the user's input, and carry one fix.
- A success page that hides partial failure, or a red page for a partial failure. Success first, the rest as a
  separate row with its fix (Workable, Square).
- Switching traffic as the default action before the copy is checked. Verify first, switch second, skipping
  verification is a quiet secondary (PlanetScale).
- Celebratory illustrations and mascots on the finish screen (Mailchimp, SuperHi): against design-system §1.9.
