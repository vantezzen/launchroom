# Copy audit of the dashboard

**Status: applied on 2026-12-27.** 220 of the 225 proposals are in the code; see [Result](#result) for the five that stayed, the rows that got another wording and the second pass. The tables below keep the state before the change.

225 proposals, 13 of them uncertain (marked "?" in the reason), 9 deletions. "How it fits together" is not counted: `features/servers/fleet-topology.tsx` already says "Server topology".

Paths starting with `app/` are relative to `dashboard/`, all others to `dashboard/resources/js/`. Line numbers were checked against the working tree on 2026-12-27. Other work is changing it, so search for the text if a line is off. `{x}` stands for a name or number. "Current" is sometimes the distinctive part of a longer string; "Proposed" then replaces the whole string.

## The 25 most visible changes

| # | file:line | current | proposed |
|---|---|---|---|
| 1 | `pages/projects/index.tsx:645` | Needs you | Needs attention |
| 2 | `features/new-project/new-project-start.tsx:100` | Deploy something new | New project |
| 3 | `pages/servers/show.tsx:603` | What runs here | Services |
| 4 | `features/servers/server-glance.tsx:186` | At a glance | Overview |
| 5 | `features/servers/server-attention.tsx:209` | Needs a look | Needs attention |
| 6 | `features/servers/server-disk.tsx:271` | What takes the disk | Disk usage |
| 7 | `features/servers/server-roles.tsx:162` | What this server does | Roles |
| 8 | `features/servers/server-runtime.tsx:95` | What this server can do | Capabilities |
| 9 | `pages/servers/create.tsx:158` | What kind of machine is it? | Machine type |
| 10 | `pages/servers/create.tsx:180` | What should it do? | Roles |
| 11 | `features/onboarding/checklist-progress.tsx:101` | Your launchroom is up. | Get started |
| 12 | `features/onboarding/checklist-progress.tsx:114` | Nothing here is urgent. | {n} steps left. |
| 13 | `pages/projects/index.tsx:1178` | Your projects will live here | No projects yet |
| 14 | `pages/projects/new.tsx:846` | We looked at | Import {repo} |
| 15 | `features/handled/handled-view.tsx:469` | Runs by itself | Automatic maintenance |
| 16 | `pages/settings/notifications.tsx:228` | Where we tell you | Channels |
| 17 | `features/alerts/rules-card.tsx:266` | What we tell you about | Alert rules |
| 18 | `features/backups/storage-section.tsx:536` | Where backups go | Destinations |
| 19 | `features/backups/backups-overview.tsx:164` | What’s protected | Backed-up data |
| 20 | `features/buckets/storage-card.tsx:292` | Where the files live | Storage location |
| 21 | `pages/settings/git.tsx:116` | Where does your code live? | Connect a git provider |
| 22 | `pages/settings/system.tsx:73` | Something is broken | 1 problem |
| 23 | `features/templates/template-setup.tsx:201` | What you get | Services |
| 24 | `pages/imports/index.tsx:179` | Bring your projects over | Import your projects |
| 25 | `features/security/investigation-report.tsx:203` | What we found | Findings |

## Recurring patterns

Counts marked "sweep" are all matches of a search over the extracted strings. The others count rows in this file, and a row can count twice.

| pattern | count | rule to apply |
|---|---|---|
| Clause or question as a title or label ("What runs here", "Where backups go") | 54 rows | Use the noun: Services, Destinations |
| "Needs you" and variants | 26 strings (sweep) | "Needs attention" for states, "Needs input" for imports, "needs approval" for a decision |
| "Needs a look", "worth a look" | 14 strings (sweep) | "Needs attention" or a count of warnings |
| "by itself", "by themselves", "on its own" | 56 matches (sweep), 8 rows here | "automatically". Many matches are plain ("runs on its own disk"). The rest can change when the file is edited anyway |
| Data or apps that "live" somewhere | 21 matches (sweep), 7 rows here | "is stored at", "runs on". Deploy status "live" is a product term and stays |
| Personified or personal wording | 34 rows | Say what happens or what the user has to do |
| Slogans, filler and reassurance | 19 rows | Delete |
| Subtitle restates the title | 3 rows, plus 5 settings subtitles in one row | Delete |
| "·" separators and em dashes | 0 (sweep) | None left |

## One thing, several names

No row in the tables below, because each needs one decision first.

| thing | names in use | proposed |
|---|---|---|
| Server that runs the dashboard | "the dashboard's server" (design system), "main server" (`ControlPlaneBackups.php:70`, `DashboardProbe.php:142`, `ServerHealth.php:315`, `SetFallbackChannel.php:42`), "control plane" (`ServerReplacementPage.php:39`, `recovery.tsx:115,128,151`, `recovery-mode-banner.tsx:26`, `BackupScheduleData.php:52`, two update flash messages, one registry flash message) | the dashboard's server |
| Alert destination | channel, place, "where we tell you" | channel |
| Email | "email" in the UI, "e-mail" in the email-change notifications and profile flash messages | email |
| Steps of an operation | "What will happen", "What happens" (`update-status.tsx:573`) | one of them, or "Steps" (?) |
| launchroomd | `recovery.tsx:139` names it; the design rules say to talk about servers | "the server" |

## Vocabulary the docs fix

These need `docs/design-system.md` (and the doc named) changed in the same commit: "needs a look" and "Nothing needs you" (summary rules, docs/08, docs/22), "Worth knowing" (D140, docs/22), "Handled for you" (docs/08, own page `site/content/docs/observability/handled-for-you.mdx`), "You're live" (D166, own page `youre-live.mdx`), "What will happen" (docs/08, docs/14). I recommend the first pair. The last four are marked "?" because they are recorded design decisions or have their own docs page.

Changed enum labels need `make gen-types`. The generated TypeScript is not edited by hand.

## Servers

| file:line | current text | proposed text | reason |
|---|---|---|---|
| `pages/servers/index.tsx:266` | Where your apps run. | delete | restates the title |
| `pages/servers/index.tsx:112` | At a glance | Server summary | aria-label, name the content |
| `features/servers/server-glance.tsx:186` | At a glance | Overview | cute title |
| `features/servers/server-glance.tsx:200` | Does | Roles | verb as a label; the row lists roles |
| `features/servers/server-attention.tsx:209` | Needs a look | Needs attention | one term for this everywhere |
| `features/servers/server-attention.tsx:189` | A retired volume needs your OK | A retired volume needs approval | colloquial |
| `features/servers/server-attention.tsx:190` | {x} retired volumes need your OK | {x} retired volumes need approval | colloquial |
| `pages/servers/show.tsx:603` | What runs here | Services | clause as title |
| `features/servers/what-runs-here.tsx:297` | What runs here | Services | same section |
| `features/servers/server-disk.tsx:271` | What takes the disk | Disk usage | clause as title |
| `features/servers/server-roles.tsx:162` | What this server does | Roles | clause as title; settings nav already says Roles |
| `features/servers/server-runtime.tsx:95` | What this server can do | Capabilities | clause as title |
| `features/servers/server-runtime.tsx:126` | What this server can do | Capabilities | same card, second state |
| `features/hibernation/server-hibernation.tsx:57` | Hibernating here | Hibernating services | vague |
| `pages/servers/create.tsx:158` | What kind of machine is it? | Machine type | question as title |
| `pages/servers/create.tsx:161` | Only used for good defaults. | Sets the default roles. Hardware is detected when the server connects. | vague; replaces the whole description |
| `pages/servers/create.tsx:180` | What should it do? | Roles | question as title |
| `features/servers/add-server.tsx:113` | What kind of machine is it? | Machine type | question as label |
| `features/servers/add-server.tsx:173` | What should it do? | Roles | aria-label |
| `features/servers/add-server.tsx:14` | What is it | Machine type | step title |
| `features/servers/add-server.tsx:15` | What it does | Roles | step title |
| `features/servers/server-settings.tsx:66` | Looks like | Device type | unclear label |
| `features/servers/server-test.tsx:70` | Test how fast {x} is | Test the performance of {x} | informal; docs say server test |
| `features/servers/server-notices.tsx:108` | See what takes the space | View disk usage | matches the renamed section |
| `pages/servers/enrollment.tsx:137` | Don’t need it anymore? | Remove this server | rhetorical question |
| `pages/servers/enrollment.tsx:138` | Changed your mind? | Remove this server | rhetorical question |
| `pages/servers/enrollment.tsx:142` | so nothing runs there | Removing it disables the install command. | reassurance; replaces the sentence pair |
| `pages/servers/move.tsx:391` | Which server takes over? | Target server | question as title |
| `pages/servers/replace.tsx:146` | 1. Which server takes over? | 1. Replacement server | question as title |
| `pages/servers/replace.tsx:280` | Everything else | Other services | vague |
| `features/servers/public-entry.tsx:139` | takes your traffic | Public traffic enters through {x} | personified |
| `features/servers/public-entry.tsx:308` | What to rent | Server requirements | clause as title |
| `features/servers/public-entry.tsx:322` | Once it connects | After it connects | ? plain "after" |
| `features/servers/role-hints.tsx:57` | Heads up: | Note: | conversational |
| `features/servers/cpu-steal-notice.tsx:48` | Apps run slower than the plan promises. | Apps run slower as a result. | ? dramatic; keep the effect |
| `app/Enums/Servers/PublicEntryStatus.php:45` | Takes your traffic | Receives public traffic | personified |

## Projects and overview

| file:line | current text | proposed text | reason |
|---|---|---|---|
| `pages/projects/index.tsx:645` | Needs you | Needs attention | the dashboard's most visible personal wording |
| `pages/projects/index.tsx:1178` | Your projects will live here | No projects yet | personified empty state |
| `features/new-project/new-project-start.tsx:100` | Deploy something new | New project | slogan title; the button and Head say New project |
| `features/projects/team-welcome-card.tsx:40` | Deploy something new | Create a project | same slogan |
| `features/projects/team-welcome-card.tsx:49` | Find anything with | Search with ⌘K | overclaim |
| `features/app-shell/nav-items.ts:108` | Needs you | Needs attention | nav badge label |
| `pages/projects/new.tsx:846` | We looked at | Import {repo} | narrates; Head already says Import |
| `pages/projects/new.tsx:849` | We found | Detected {found}. | narrates |
| `pages/projects/new.tsx:113` | Looking at the code… | Reading the repository… | personified |
| `pages/projects/new.tsx:590` | Looking at the repository failed. | Reading the repository failed. | same verb as above |
| `pages/projects/new-compose.tsx:343` | Here’s your project | Preview | conversational |
| `pages/projects/new-compose.tsx:201` | Your file | Compose file | name the object |
| `pages/projects/new-compose.tsx:399` | Line by line | Import details | cute |
| `pages/projects/new-compose.tsx:400` | What launchroom does with each part of the file. | How each part of the file is imported. | shorter, about the file |
| `pages/projects/previews.tsx:566` | Waiting for you | Waiting for approval | says what is needed |
| `pages/projects/activity.tsx:36` | What happened in | delete | restates the title |
| `pages/projects/promote.tsx:131` | without redoing it by hand | Compare two environments and copy configuration between them. | sales wording |
| `pages/projects/settings.tsx:207` | Who can open them | Access | clause as label |
| `features/projects/live-moment.tsx:253` | You’re live | {service} is live | ? D166 owner decision; has its own docs page youre-live.mdx |
| `features/activity/activity-feed.tsx:340` | Everything is running as expected. | delete (keep "No open alerts.") | reassurance |
| `features/activity/activity-feed.tsx:342` | the story shows up here | Automatic restarts and rollbacks appear here. | cute |

## Onboarding, setup, recovery, sign-in

| file:line | current text | proposed text | reason |
|---|---|---|---|
| `features/onboarding/checklist-progress.tsx:96` | You’re all set. | Setup complete | slogan |
| `features/onboarding/checklist-progress.tsx:98` | is ready. | Setup complete | same state, second variant |
| `features/onboarding/checklist-progress.tsx:100` | Get your team deploying. | Get started | slogan |
| `features/onboarding/checklist-progress.tsx:101` | Your launchroom is up. | Get started | slogan |
| `features/onboarding/checklist-progress.tsx:111` | short | {n} steps until your first app is live. | drop "short" |
| `features/onboarding/checklist-progress.tsx:113` | One more step and you’re done. | 1 step left. | cheering |
| `features/onboarding/checklist-progress.tsx:114` | Nothing here is urgent. | {n} steps left. | reassurance nobody asked for |
| `features/onboarding/checklist-progress.tsx:233` | What’s next | Next steps | clause as title |
| `features/onboarding/get-started.tsx:510` | Watch it | View deployment | vague link |
| `features/onboarding/get-started.tsx:614` | a kit to rebuild everything | a recovery kit | use the product term |
| `pages/setup.tsx:75` | Your launchroom is installed. | launchroom is installed | "your launchroom" is brand talk |
| `pages/setup.tsx:111` | walks you through the rest | This account owns the instance. | narrates the next page |
| `pages/recovery.tsx:72` | bring everything back | Restore launchroom | dramatic |
| `pages/auth/reset-password.tsx:49` | Repeat it | Repeat password | setup and invitations already say Repeat password |

## Imports

| file:line | current text | proposed text | reason |
|---|---|---|---|
| `pages/imports/index.tsx:179` | Bring your projects over | Import your projects | chatty |
| `pages/imports/new.tsx:193` | Pick where your projects run now | Choose the current platform | clause as title |
| `pages/imports/run.tsx:117` | needs you | The import from {x} needs input | personal wording |
| `pages/imports/run.tsx:166` | What happened | Results | clause as title |
| `features/imports/run-view.tsx:124` | Something below needs you. | Some items need input. The rest of the import continues. | vague |
| `features/imports/needs-you.tsx:139` | Needs you | Needs input | personal wording |
| `features/imports/needs-you.tsx:193` | Needs you: | Needs input: | same |
| `features/imports/docker-host-form.tsx:53` | Which server runs the containers? | Server | question as title |
| `features/imports/docker-host-form.tsx:123` | What launchroom reads | Data read from the server | ? clause as title |
| `features/imports/done-view.tsx:42` | Needs a look: | Warning: | screen-reader text; one term |
| `pages/imports/discover.tsx:155` | What the token is missing | Missing token permissions | clause as title |
| `components/patterns/scope-rows.tsx:27` | What launchroom can do with it | Permissions | clause as label |
| `app/Enums/Imports/ImportItemStatus.php:49` | Needs you | Needs input | enum label; run make gen-types |
| `app/Enums/Imports/ImportRunStatus.php:52` | Needs you | Needs input | enum label; run make gen-types |
| `app/Queries/Imports/ImportSidebar.php:47` | needs you | Import from {x} needs input | same |
| `app/Support/Imports/StartRules.php:36` | Answer what Needs you first | Answer the open questions first | broken sentence |

## Settings

| file:line | current text | proposed text | reason |
|---|---|---|---|
| `features/settings/settings-layout.tsx:80` | (several, see reason) | delete or shorten | section subtitles :80, :81, :83, :84, :85 restate their titles |
| `features/settings/settings-layout.tsx:82` | Ways in from outside the dashboard | API tokens, the CLI and AI agents. | roundabout |
| `features/settings/settings-layout.tsx:88` | Where launchroom tells you when something needs you. | Channels and rules for alerts. | personified |
| `features/settings/settings-layout.tsx:91` | How launchroom itself is doing | Status of launchroom’s own services. | personified |
| `features/settings/settings-layout.tsx:94` | this dashboard answers on | The address of this dashboard. | roundabout |
| `features/settings/settings-layout.tsx:185` | what’s protected | Destinations and schedules | vague |
| `features/settings/settings-layout.tsx:296` | Where this dashboard answers | Address of this dashboard | roundabout |
| `pages/settings/git.tsx:116` | Where does your code live? | Connect a git provider | question as title |
| `pages/settings/git.tsx:115` | Connect another place | Connect another provider | "place" is not the term |
| `features/git/connect-provider-form.tsx:128` | Where is your | {x} server | question as title |
| `pages/settings/system.tsx:73` | Something is broken | 1 problem | dramatic; :74 becomes "{n} problems" |
| `pages/settings/system.tsx:80` | One thing needs a look | 1 warning | vague; :81 becomes "{n} warnings" |
| `pages/settings/system.tsx:268` | What the dashboard’s server did on its own | Automatic actions | clause as title |
| `pages/settings/registry.tsx:92` | Where your app images and build cache live. | Storage for app images and the build cache. | data "lives" |
| `pages/settings/registry.tsx:104` | Fast and free. | If the server is lost, images are rebuilt from git. | slogan; keep the consequence |
| `pages/settings/network.tsx:226` | Nothing to set up. | Encrypted connections between your servers, including servers behind a router. | personified and reassuring |
| `pages/settings/network.tsx:248` | On the network | Connected servers | vague |
| `pages/settings/dockerfile-generation.tsx:282` | What launchroom sends | Data sent to the provider | ? privacy fact, keep the content |
| `pages/settings/tokens.tsx:38` | For you | Personal | ? "For CI" and "For an AI app" become "CI" and "AI apps" |
| `features/updates/update-preferences.tsx:49` | How launchroom updates | Update settings | clause as title |
| `features/updates/update-preferences.tsx:56` | rough edges | may be less stable | idiom |
| `features/updates/update-status.tsx:675` | You don’t need to fix anything. | Everything is as it was before the update. | reassurance; second sentence holds the fact |
| `features/updates/update-status.tsx:801` | What you can do | Next steps | clause as title |
| `features/updates/update-status.tsx:818` | What happened | Details | ? clause as title |

## Notifications and alerts

| file:line | current text | proposed text | reason |
|---|---|---|---|
| `pages/settings/notifications.tsx:228` | Where we tell you | Channels | clause as title, "we" |
| `features/alerts/rules-card.tsx:266` | What we tell you about | Alert rules | settings search already calls it Alert rules |
| `pages/settings/notifications.tsx:208` | Where should we tell you? | Add a notification channel | question as title |
| `pages/settings/notifications.tsx:209` | Pick one place to start. | delete | filler |
| `pages/settings/notifications.tsx:272` | Add a place to tell you | Add channel | childish |
| `features/alerts/add-channel.tsx:122` | Where should we tell you? | Channel type | question as label |
| `features/alerts/channel-row.tsx:63` | Also tells you about | Also sends {x} | personified; channel-row.test.ts asserts it |
| `features/alerts/channel-row.tsx:374` | These are extra, for good news. | Alerts are always sent here. Deploy news is optional. | chatty |
| `features/alerts/channel-row.tsx:40` | imports that need you | imports that need input | follows the imports wording |
| `features/settings/settings-index.ts:165` | What tells you and when | Which alerts are sent and when | personified |
| `app/Enums/Alerts/AlertRule.php:78` | launchroom itself has trouble | launchroom’s own services fail | vague |
| `app/Enums/Alerts/AlertRule.php:80` | is out | A newer version of an app is available | colloquial |
| `app/Enums/Alerts/AlertDeliveryEvent.php:70` | An import needs you | An import needs input | enum label; run make gen-types |
| `app/Services/Alerts/AlertMessages.php:144` | needs you | The import from {x} needs input | same |
| `app/Services/Alerts/AlertMessages.php:183` | launchroom can reach you here | Test notification | says what the message is |
| `app/Services/Alerts/Conditions/CpuHigh.php:42` | is busy | High CPU usage on {x} | names the metric |
| `app/Notifications/TeamInvitationNotification.php:53` | on servers the team runs itself | {team} uses launchroom to deploy its apps and databases. | sales wording in an email |

## Automation page ("Handled for you")

| file:line | current text | proposed text | reason |
|---|---|---|---|
| `features/handled/handled-view.tsx:446` | Needs you | Needs attention | as on Overview |
| `features/handled/handled-view.tsx:469` | Runs by itself | Automatic maintenance | personified |
| `features/handled/handled-view.tsx:463` | Your server | Servers | "your" |
| `features/handled/handled-view.tsx:505` | What launchroom watches and repairs, and when it asks you. | delete (keep Learn more) | restates the page |
| `features/handled/handled-view.tsx:165` | The rest runs by itself, as below. | delete | filler |
| `features/handled/handled-view.tsx:168` | Everything below runs by itself. | delete | reassurance |
| `features/handled/handled-view.tsx:167` | starts looking after it | Connect a server to start automatic maintenance. | personified |
| `features/handled/systems-badge.tsx:9` | 1 thing needs you | 1 item needs attention | also the plural: "{n} items need attention" |
| `features/handled/handled-for-you.tsx:105` | Handled for you | Automation | ? page name with its own docs page; also :127, :143, handled-view.tsx:424 |
| `app/Enums/Systems/SystemState.php:23` | Needs you | Needs attention | enum label; run make gen-types |
| `app/Queries/HandledForYou.php:171` | Restores are tested by themselves each week. | Restores are tested weekly. | personified |
| `app/Queries/HandledForYou.php:195` | renewals happen by themselves | Every domain gets an HTTPS certificate with automatic renewal. | personified |
| `app/Queries/HandledForYou.php:206` | Renewed by themselves before they expire. | Renewed automatically before they expire. | also :207, :208 |
| `app/Queries/HandledForYou.php:231` | by themselves | … get patch updates for vulnerable packages automatically. | personified |

## Backups

| file:line | current text | proposed text | reason |
|---|---|---|---|
| `features/backups/storage-section.tsx:536` | Where backups go | Destinations | clause as title |
| `features/backups/backups-overview.tsx:164` | What’s protected | Backed-up data | clause as title |
| `features/backups/backups-overview.tsx:139` | Copies of your databases and volumes, off your servers. | Off-site copies of your databases and volumes. | trailing clause |
| `features/backups/needs-you.tsx:73` | Needs you | Needs attention | personal wording |
| `features/backups/overview-model.ts:90` | needs you | {x} needs attention. | :91 becomes "{n} backups need attention." |
| `features/backups/overview-model.ts:81` | They start by themselves. | delete | reassurance |
| `features/backups/recovery-kit.tsx:173` | Keep it safe | Store the recovery kit | vague |
| `features/backups/recovery-kit.tsx:175` | brings launchroom back | You need it and your passphrase to restore launchroom on a new server. | personified; keep the requirement |
| `features/backups/recovery-kit.tsx:214` | I’ve put both away | I saved both | cute |
| `features/backups/recovery-kit.tsx:277` | launchroom comes back | Restores launchroom on a new server, together with your passphrase. | personified |
| `features/backups/recovery-kit.tsx:291` | Put away | Saved {ago} | cute |
| `features/backups/recovery-kit.tsx:81` | Repeat it | Repeat passphrase | unclear label |
| `features/backups/recovery-kit-banner.tsx:29` | can come back | … to restore launchroom on a new server | personified |
| `features/backups/restore-place.tsx:194` | Where the data goes | Restore location | clause as title |
| `features/backups/restore-place.tsx:229` | Where it is now | Current location | clause as label |
| `features/settings/settings-index.ts:117` | Bring launchroom back | Restore launchroom on a new server | personified |

## Buckets, databases, data transfer

| file:line | current text | proposed text | reason |
|---|---|---|---|
| `features/buckets/storage-card.tsx:292` | Where the files live | Storage location | clause as title |
| `features/buckets/external-storage-sheet.tsx:128` | Keep the files at a provider | Use an external provider | colloquial; storage-card.tsx:97 has the same |
| `features/buckets/copy-card.tsx:212` | the files wait for it | … the files are unavailable until it is back. | personified and hides the outage |
| `features/service-settings/buckets-source.tsx:50` | nothing runs on your server | Files are stored at {x}. | contrast clause |
| `features/database-upgrades/upgrade-sheet.tsx:169` | Way back | Rollback | idiom |
| `features/database-upgrades/upgrade-sheet.tsx:59` | is the way back | You can still roll back to the old database. | idiom |
| `features/database-upgrades/upgrade-sheet.tsx:177` | What will happen | Steps | ? standard section in the design system; also copy-sheet.tsx:822, import-sheet.tsx:989 |
| `features/data-transfer/copy-sheet.tsx:636` | Which data | Data source | clause as title |
| `features/service-settings/maintenance-view.tsx:246` | Give the unused space | Free unused space in {x}? | roundabout question |
| `features/service-settings/maintenance-view.tsx:251` | Comes back | Space freed | unclear label |
| `features/service-settings/maintenance-view.tsx:255` | Needed meanwhile | Temporary space needed | unclear label |
| `features/service-settings/maintenance-view.tsx:286` | Give space back to the disk | Free disk space | roundabout |
| `features/app-updates/update-dialog.tsx:167` | Not right now | Update unavailable | conversational |

## Service settings

| file:line | current text | proposed text | reason |
|---|---|---|---|
| `features/service-settings/scaling-section.tsx:880` | Where it may run | Placement | clause as title; also :899 |
| `features/service-settings/scaling-section.tsx:683` | How many | Replicas | question word as label |
| `features/service-settings/scaling-section.tsx:649` | where its data lives | Runs on {x}, with its data | data "lives"; :449 the same |
| `features/service-settings/deploy-section.tsx:136` | When memory is short | Low memory behavior | ? clause as title |
| `features/service-settings/build-section.tsx:743` | When to build | Build triggers | clause as title |
| `features/service-settings/build-section.tsx:821` | Keep it with your code | Build config file | cute; the row below names railpack.json |
| `features/service-settings/schedule-section.tsx:231` | When it runs | Run mode | aria-label; options are "On a schedule" and "Continuously" |
| `features/service-settings/schedule-section.tsx:267` | What each run does | Run type | aria-label |
| `features/service-settings/external-source.tsx:321` | What a connection gives an app | Connection variables | clause as title |
| `features/service-settings/external-source.tsx:79` | nothing of it runs on your servers | An external service. Connected apps get its values as variables. | contrast clause |
| `features/add-service/external-form.tsx:193` | Runs elsewhere. | launchroom stores the values and adds them to connected apps. | "A. B; C." chain |
| `features/service-settings/variables-section.tsx:874` | wins | A variable you set with the same name overrides it. | personified |
| `features/config-as-code/config-file-settings.tsx:293` | Where the file lives. | Repository that contains the file. | data "lives" |
| `features/config-as-code/managed-by-file.tsx:113` | what it says wins | Edit them in the file. The next push overwrites changes made here. | clearer consequence |
| `features/service-settings/settings-index.ts:108` | Where the app lives in the repository | Path of the app in the repository | data "lives" |

## Deployments, domains, previews

| file:line | current text | proposed text | reason |
|---|---|---|---|
| `features/domains/domain-routing.tsx:809` | Who can open it | Access | clause as title |
| `features/previews/preview-settings-section.tsx:529` | Which pull requests | Pull requests | clause as title |
| `features/previews/preview-settings-section.tsx:583` | When nobody opens them | Hibernation | clause as title |
| `features/previews/preview-settings-section.tsx:628` | Who can open them | Access | clause as title |
| `features/domains/add-domain-dialog.tsx:341` | You’re all set | Domain added | slogan |
| `features/domains/dns-setup.tsx:303` | Where do you manage DNS? | DNS provider | question as title |
| `features/domains/domain-steps.tsx:361` | needs a look | {n} needs attention | one term; plural too |
| `features/deployments/related-cards.tsx:90` | printed in this deployment | Output of {x} in this deployment | personified |
| `features/request-trace/trace-view.tsx:214` | What to do next | Next steps | clause as title |
| `features/moves/move-progress.tsx:108` | Needs you | Needs attention | personal wording |
| `features/moves/control-plane-move.tsx:948` | both think they are in charge | … two active dashboards. | personified; keep the warning |

## Security

| file:line | current text | proposed text | reason |
|---|---|---|---|
| `features/security/shape.ts:200` | Nothing needs you | No action needed | personal wording; shape.test.ts asserts it |
| `features/security/security-overview.tsx:237` | Nothing needs you in this service. | No action needed in this service. | :238 the same for the project |
| `features/security/investigation-report.tsx:203` | What we found | Findings | clause as title, "we" |
| `features/security/investigation-report.tsx:215` | What to do now | Recommended steps | clause as title |
| `features/security/investigation-report.tsx:234` | What we checked | Checks | clause as title, "we" |
| `features/security/investigation-report.tsx:159` | worth a look | {n} to review | idiom; :74 and shape.ts:123 the same |
| `features/security/firewall-section.tsx:326` | Attack mix | Attack types | cute |
| `features/security/firewall-section.tsx:466` | Watching, not blocking yet | Log only | personified; "Log only" is the mode's name |
| `features/security/finding-detail.tsx:513` | Makes it riskier | Increases risk | informal; :514 becomes "Reduces risk" |
| `features/security/audit-log-section.tsx:170` | Copies outside launchroom | Export destinations | vague |
| `features/security/audit-log-section.tsx:204` | Send a copy of the audit log | Add audit log destination | matches the renamed section |
| `features/security/add-audit-sink.tsx:174` | Where should a copy go? | Destination | question as label |
| `features/security/client-certificates-section.tsx:131` | Servers can prove who they are | Servers can authenticate with a certificate in addition to signed requests. | personified |
| `features/security/worth-knowing.tsx:60` | Worth knowing | Other findings | ? binding vocabulary (D140), used on the site too |
| `app/Support/Security/InvestigationReport.php:376` | worth a look. | Checked the container: {n} to review. | same as the report title |

## Templates and AI agents

| file:line | current text | proposed text | reason |
|---|---|---|---|
| `features/templates/template-setup.tsx:201` | What you get | Services | marketing title |
| `features/templates/template-setup.tsx:361` | Set it up | Configuration | vague |
| `features/templates/template-setup.tsx:248` | Good to know | Notes | filler title |
| `features/templates/template-setup.tsx:533` | Your first sign-in | First sign-in | drop "your" |
| `features/templates/add-template-sheet.tsx:294` | What it creates | Services | clause as title |
| `features/ai-agents/agent-setup.tsx:123` | What the agent can do, and what to ask it | Capabilities and example prompts | clause as title |
| `features/ai-agents/agent-setup.tsx:118` | Go through the CLI instead | Use the CLI instead | also :93 |
| `features/ai-agents/agent-setup.tsx:229` | Understand your projects | Read project data | overclaim |
| `features/ai-agents/agent-setup.tsx:235` | Ship and follow | Deploy | slogan |
| `features/ai-agents/agent-setup.tsx:241` | Fix what failed | Fix failed deploys | vague |
| `features/dockerfile-generation/generation-sheet.tsx:257` | What launchroom sends | Data sent to the provider | ? same wording as settings |
| `features/dockerfile-generation/generation-sheet.tsx:283` | What launchroom sent | Data sent | ? same |
| `features/dockerfile-generation/generation-sheet.tsx:383` | What it does | Summary | clause as title |

## Where the old titles are quoted

Exact quotes in docs, `site/content`, `site/lib`, `cli`, tests, API controllers and `dev/screenshots` scripts. Found by search: generic phrases ("What it does", "How many", "Everything else", "Your server", "Set it up", "What you get", "Good to know", "What happened") include ordinary prose or marketing text, so read each hit before changing it. Unquoted mentions are not listed. Changelog entries describe past releases and can stay. An old text that is not listed had no quoted match.

| old text | quoted in |
|---|---|
| How it fits together | `docs/08-dashboard-ux.md:103`, `docs/design/direction.md:344`, `site/lib/screenshots.json:1318`, `dev/screenshots/p4/e/links/shoot_links.py:117` |
| Needs you | `docs/04-build-and-deploy.md:586`, `docs/15-observability.md:94`, `docs/08-dashboard-ux.md:21,265,424,461,503`, `docs/design-system.md:371`, `docs/14-backup-and-restore.md:87`, `docs/19-git-providers.md:83`, `docs/design/flows.md:82`, `site/content/changelog/import-projects.mdx:24`, `site/content/changelog/replica-hint.mdx:28`, `site/content/changelog/app-updates.mdx:24`, `site/content/docs/databases/backups.mdx:38,47`, `site/content/docs/projects/keep-apps-up-to-date.mdx:27`, `site/content/docs/projects/scaling.mdx:52`, `site/content/docs/troubleshooting/builds.mdx:202`, `site/content/docs/observability/logs.mdx:121`, `site/content/docs/observability/handled-for-you.mdx:11,17`, `site/content/docs/builds/git-providers.mdx:14,81`, `site/content/docs/migrate/import-projects.mdx:57,91`, `site/content/docs/migrate/from-another-platform.mdx:170,171,204,214,216,243,257,303,370,417,465,507,513,600,630,631,670,674`, `dashboard/tests/Feature/Projects/ProjectsHomeTest.php:27,50,65`, `dashboard/tests/Feature/Scaling/ReplicaHintTest.php:281`, `dashboard/resources/js/features/app-shell/nav-items.test.ts:170` |
| At a glance | `docs/README.md:176`, `docs/08-dashboard-ux.md:103,312,313,324`, `docs/design-system.md:585`, `docs/05-networking-ingress.md:85`, `docs/design/direction.md:353`, `site/content/docs/servers/basic-hardening.mdx:12`, `dev/screenshots/hd/shots.py:12,13,14`, `dev/screenshots/storage-s2b/real.py:39` |
| Needs a look | `docs/README.md:176`, `docs/08-dashboard-ux.md:323` |
| What runs here | `docs/15-observability.md:79,81`, `docs/08-dashboard-ux.md:104`, `docs/design/direction.md:353`, `site/content/changelog/storage.mdx:58`, `site/content/docs/observability/metrics.mdx:60`, `dev/screenshots/storage-s2b/real.py:39` |
| What takes the disk | `docs/08-dashboard-ux.md:324` |
| What this server does | `docs/08-dashboard-ux.md:104,315`, `docs/design-system.md:586`, `docs/design/direction.md:353`, `site/content/docs/servers/roles-and-placement.mdx:29`, `dev/screenshots/v2/feedback/servers-polish/_scripts/roles_shot.py:1` |
| What this server can do | `docs/11-installation-and-dev.md:437,472`, `docs/08-dashboard-ux.md:327`, `site/content/docs/troubleshooting/servers.mdx:156`, `site/content/docs/troubleshooting/builds.mdx:83`, `site/content/docs/servers/rootless-docker.mdx:59`, `site/content/docs/servers/macos.mdx:88`, `dev/screenshots/site-retake/shots.py:130`, `dev/screenshots/ux-round/shots.py:130` |
| What kind of machine is it? | `docs/08-dashboard-ux.md:105`, `docs/design/flows.md:118`, `dev/screenshots/v2/final/_scripts/flows.py:190` |
| What should it do? | `docs/08-dashboard-ux.md:105,315`, `docs/design-system.md:586`, `docs/design/flows.md:119`, `dev/screenshots/v2/final/_scripts/flows.py:197` |
| What is it | `site/content/docs/servers/add-a-server.mdx:66` |
| What it does | `docs/14-backup-and-restore.md:409`, `site/content/docs/servers/add-a-server.mdx:80`, `site/content/docs/servers/high-availability-ingress.mdx:107` |
| Looks like | `docs/07-data-model.md:52`, `docs/14-backup-and-restore.md:72`, `docs/design/flows.md:153`, `docs/design/direction.md:278` |
| Changed your mind? | `docs/08-dashboard-ux.md:105`, `site/content/docs/troubleshooting/servers.mdx:184` |
| 1. Which server takes over? | `site/content/docs/servers/replace-a-server.mdx:37` |
| Everything else | `docs/15-observability.md:79`, `docs/README.md:222`, `docs/08-dashboard-ux.md:324`, `site/content/docs/projects/external-services.mdx:92` |
| What to rent | `docs/08-dashboard-ux.md:314`, `site/content/docs/servers/run-at-home.mdx:27` |
| Once it connects | `docs/08-dashboard-ux.md:314` |
| Your projects will live here | `docs/design/direction.md:431` |
| Deploy something new | `docs/08-dashboard-ux.md:75,267` |
| We looked at | `docs/08-dashboard-ux.md:76,278`, `docs/design/flows.md:51,60`, `site/content/docs/builds/git-providers.mdx:116`, `dev/screenshots/v2/final/_scripts/flows.py:162` |
| We found | `docs/design/flows.md:51,60` |
| Waiting for you | `docs/08-dashboard-ux.md:288,351`, `docs/design/flows.md:120,145`, `docs/design/direction.md:406`, `site/content/docs/troubleshooting/servers.mdx:40` |
| Who can open them | `docs/08-dashboard-ux.md:289` |
| You’re live | `docs/08-dashboard-ux.md:140,292`, `docs/design-system.md:262`, `docs/design/flows.md:75`, `site/content/docs/projects/youre-live.mdx:3,6,8`, `site/content/docs/getting-started/first-deploy.mdx:111`, `dashboard/tests/Feature/Blueprints/TemplatesTest.php:85`, `dashboard/tests/Feature/Projects/LiveMomentTest.php:24`, `dashboard/tests/Feature/Canvas/CanvasQueryBudgetTest.php:97,123`, `dev/screenshots/int-magic/live.py:7,13,26` |
| You’re all set. | `docs/08-dashboard-ux.md:145`, `docs/design/direction.md:409` |
| Get your team deploying. | `docs/08-dashboard-ux.md:143` |
| Your launchroom is up. | `docs/08-dashboard-ux.md:143`, `docs/design/flows.md:26,37` |
| What’s next | `docs/README.md:162`, `docs/08-dashboard-ux.md:144,145,146`, `docs/design/direction.md:409` |
| Watch it | `docs/08-dashboard-ux.md:139`, `docs/design/flows.md:30`, `site/content/docs/getting-started/first-deploy.mdx:111` |
| Your launchroom is installed. | `docs/08-dashboard-ux.md:132`, `docs/design/flows.md:24` |
| What happened | `docs/11-installation-and-dev.md:526`, `docs/08-dashboard-ux.md:236`, `docs/design-system.md:613`, `site/content/docs/projects/ai-agents.mdx:139` |
| What launchroom reads | `docs/25-imports.md:201`, `site/content/docs/migrate/from-another-platform.mdx:154` |
| Where does your code live? | `docs/08-dashboard-ux.md:120` |
| Connect another place | `docs/08-dashboard-ux.md:120` |
| On the network | `docs/08-dashboard-ux.md:115,313`, `site/content/docs/troubleshooting/mesh.mdx:19`, `dashboard/tests/Feature/Mesh/MeshSettingsTest.php:113` |
| What launchroom sends | `docs/20-dockerfile-generation.md:95`, `docs/08-dashboard-ux.md:417` |
| For you | `docs/16-api-and-cli.md:46,48`, `site/content/docs/reference/api.mdx:16` |
| How launchroom updates | `docs/08-dashboard-ux.md:124,236`, `site/content/docs/operations/updates.mdx:91` |
| What you can do | `docs/08-dashboard-ux.md:236`, `docs/design-system.md:613` |
| Where we tell you | `docs/15-observability.md:275` |
| What we tell you about | `docs/15-observability.md:276`, `site/content/docs/observability/alerts.mdx:14,61` |
| Where should we tell you? | `docs/15-observability.md:274`, `site/content/docs/observability/alerts.mdx:12` |
| Also tells you about | `docs/15-observability.md:275`, `dashboard/resources/js/features/alerts/channel-row.test.ts:6,8,11` |
| Runs by itself | `docs/08-dashboard-ux.md:505`, `site/content/docs/observability/handled-for-you.mdx:19` |
| Your server | `docs/08-dashboard-ux.md:115,314,504`, `docs/05-networking-ingress.md:246`, `site/content/docs/observability/handled-for-you.mdx:18`, `site/lib/screenshots.json:1319` |
| 1 thing needs you | `docs/08-dashboard-ux.md:500`, `site/content/docs/observability/handled-for-you.mdx:9` |
| Handled for you | `docs/15-observability.md:103`, `docs/README.md:220`, `docs/08-dashboard-ux.md:501`, `docs/design-system.md:484`, `site/content/docs/observability/handled-for-you.mdx:15` |
| Where backups go | `docs/08-dashboard-ux.md:111`, `docs/14-backup-and-restore.md:90`, `docs/design/direction.md:447`, `site/content/docs/databases/backups.mdx:42`, `dev/screenshots/v2/feedback/projects/_scripts/ids.py:60`, `dev/screenshots/v2/final/_scripts/pages.py:60`, `dev/screenshots/ux-round/bk_shots.py:285`, `dev/screenshots/site/_dash/ids.py:60` |
| What’s protected | `docs/README.md:148`, `docs/08-dashboard-ux.md:109`, `docs/14-backup-and-restore.md:88`, `docs/design/flows.md:150`, `docs/design/direction.md:445`, `site/content/docs/databases/backups.mdx:40` |
| Keep it safe | `docs/08-dashboard-ux.md:112`, `docs/14-backup-and-restore.md:104`, `docs/design/flows.md:151`, `dev/screenshots/ux-round/bk_shots.py:265` |
| I’ve put both away | `docs/08-dashboard-ux.md:112`, `docs/14-backup-and-restore.md:104`, `docs/design/flows.md:151`, `site/content/docs/databases/backups.mdx:118`, `site/content/docs/troubleshooting/backups.mdx:89` |
| Where the data goes | `docs/08-dashboard-ux.md:524` |
| Where the files live | `docs/14-backup-and-restore.md:923`, `site/content/changelog/bucket-files-at-a-provider.mdx:13,15`, `site/content/docs/databases/buckets.mdx:52`, `site/lib/screenshots.json:273`, `dev/screenshots/int-cloud/batch3.py:37` |
| Way back | `docs/README.md:201` |
| What will happen | `docs/08-dashboard-ux.md:211`, `docs/14-backup-and-restore.md:600,628,857,885`, `site/content/docs/databases/import-and-export.mdx:43` |
| Give space back to the disk | `docs/08-dashboard-ux.md:390`, `site/content/changelog/storage.mdx:56`, `site/content/docs/databases/managed-databases.mdx:108` |
| Where it may run | `docs/README.md:174`, `site/content/docs/projects/scaling.mdx:97`, `site/content/docs/servers/roles-and-placement.mdx:68` |
| How many | `site/content/docs/projects/scaling.mdx:27`, `cli/internal/mcpserver/tools_imports.go:37`, `cli/internal/mcpserver/tools_commands.go:93` |
| When memory is short | `docs/README.md:174`, `docs/08-dashboard-ux.md:366` |
| When to build | `site/content/docs/builds/how-builds-work.mdx:118`, `site/content/docs/builds/git-providers.mdx:168` |
| Keep it with your code | `site/content/docs/builds/how-builds-work.mdx:35` |
| What a connection gives an app | `site/content/docs/projects/external-services.mdx:76` |
| Who can open it | `site/content/changelog/routing-and-protection.mdx:26`, `site/content/docs/projects/domains-and-tls.mdx:175`, `site/content/docs/projects/using-cloudflare.mdx:40` |
| Which pull requests | `docs/08-dashboard-ux.md:222,289`, `docs/design-system.md:541` |
| When nobody opens them | `docs/08-dashboard-ux.md:289` |
| You’re all set | `docs/08-dashboard-ux.md:145,383`, `docs/design/flows.md:112`, `docs/design/direction.md:409`, `site/content/docs/projects/domains-and-tls.mdx:83`, `site/lib/screenshots.json:973` |
| What to do next | `docs/08-dashboard-ux.md:254`, `docs/23-request-trace.md:294` |
| Nothing needs you | `docs/README.md:193`, `docs/08-dashboard-ux.md:265`, `docs/design-system.md:624`, `docs/22-security-center.md:18,630,669`, `dashboard/resources/js/features/security/shape.test.ts:187` |
| What we found | `docs/22-security-center.md:569` |
| What to do now | `docs/22-security-center.md:577`, `site/content/docs/security/investigations.mdx:34` |
| What we checked | `docs/22-security-center.md:567` |
| Attack mix | `docs/22-security-center.md:653` |
| Watching, not blocking yet | `docs/22-security-center.md:654`, `site/content/docs/security/web-firewall.mdx:22` |
| Makes it riskier | `docs/README.md:177`, `docs/22-security-center.md:692` |
| Copies outside launchroom | `docs/08-dashboard-ux.md:403`, `site/content/docs/teams-and-security/audit-log.mdx:67` |
| Where should a copy go? | `docs/08-dashboard-ux.md:403` |
| Worth knowing | `docs/README.md:116,193`, `docs/design-system.md:122`, `docs/22-security-center.md:9,18,164,180,191,193,224,231,249,251,253,281,283,621,731,863,873`, `site/content/changelog/automatic-security-updates.mdx:42`, `site/content/docs/security/vulnerability-checks.mdx:16,20,45`, `site/content/docs/security/alert-levels.mdx:10,12,66`, `cli/internal/commands/security.go:21`, `dashboard/tests/Unit/Security/FindingRulesTest.php:66`, `dashboard/tests/Feature/Security/AutomaticFixesTest.php:212`, `dashboard/tests/Feature/Security/FindingsLifecycleTest.php:98,221` |
| What you get | `docs/17-templates-and-compose.md:237`, `docs/design-system.md:609`, `site/content/docs/index.mdx:12`, `site/content/docs/projects/templates-and-compose.mdx:55,59`, `site/lib/seo/migrate.ts:57,175,286,610,719,830` |
| Set it up | `docs/17-templates-and-compose.md:237`, `docs/design-system.md:609`, `site/content/changelog/ai-coding-agents.mdx:11`, `site/content/docs/projects/templates-and-compose.mdx:56`, `site/content/docs/servers/run-at-home.mdx:42` |
| Good to know | `site/content/changelog/bot-protection.mdx:45`, `site/lib/seo/self-host.ts:172,270,412,484,709,778,1042,1111,1188,1327,1718`, `site/lib/seo/deploy.ts:63,174,272,364,454,536,621,710,788,875,963,1053,1136,1236,1329,1409,1507,1594,1675,1752,1827,1903,1983,2063` |
| Your first sign-in | `docs/17-templates-and-compose.md:237` |
| What it creates | `docs/17-templates-and-compose.md:238` |
| Go through the CLI instead | `docs/16-api-and-cli.md:313` |
| What launchroom sent | `docs/20-dockerfile-generation.md:37,95` |

API and MCP: `app/Http/Controllers/Api/V1/ImportRunController.php:81,98` describe "Needs-you questions", which follow the enum label (then `make gen-openapi` and `make gen-cli`). `SecurityController.php:45` says "Action needed" where the UI says "Act now".

Screenshots: most of these titles are visible in site screenshots, so the affected images need a retake.

## Coverage

Texts were read from the source, not in the running dashboard.

- **In full:** `resources/js/pages` (except `pages/dev`), `resources/js/features` (except storage and design-gallery), `resources/js/components`, `hooks`, `lib`; `app/Enums`, `app/Notifications`, `app/Listeners`, `app/Models`, `app/Scheduling`, `app/Data`, `app/Queries`, the mail and edge error views.
- **In full in the second pass:** `app/Support`, `app/Services`, `app/Actions`, `app/Http`, `app/Console`. The first pass had read only parts of them.
- **Also read in the second pass:** template and external service definitions (`dashboard/resources/templates`, `external-services`), MCP and CLI texts, `config/`.
- **Not covered:** the Go error pages (`daemon/internal/ingress/caddy/errorpages.go`), `pages/dev` and design-gallery fixtures (developer only). There is no `lang` directory.
- **Out of scope:** the storage feature and pages, `fleet-topology.tsx`, `site/app`. Two storage texts seen in passing in `app/`: `Enums/Alerts/AlertRule.php:69` and `Services/Alerts/Conditions/StorageMoveWaiting.php:46` say "needs your OK" (proposed "needs approval"); `StorageMoveWaiting.php:26` says "Someone decided about the move." (proposed "The move was approved or cancelled.").

## Result

Kept by decision: "You're live", "Handled for you", "Worth knowing", "What will happen" ("What happens" was changed to it) and "When memory is short".

Different wording than proposed:

| where | now | why |
|---|---|---|
| `server-glance.tsx` | Server summary | "Overview" is already the name of the tab it sits in; the servers page uses the same words |
| Navigation dot, import rows | Needs input | Same word as the import status |
| `channel-row.tsx` | Also notifies about {list} | Fits the list that follows |
| `scaling-section.tsx` | Number of replicas; "Stays on {x}, with its data" | The section is already called Replicas; the reason a service can't move is kept |
| `build-section.tsx` | Build config file | Names the file |
| `schedule-section.tsx` | Run mode, Run type | Labels for screen readers, two settings that need different names |
| `get-started.tsx` | New project, View deployment | Same words as the rest of the dashboard |
| `enrollment.tsx` | keeps "It never connected." | Says that nothing is lost by removing the server |
| `system.tsx` | 1 warning, 1 problem | Counts instead of a verdict |
| `maintenance-view.tsx`, `network.tsx` | Free up unused space in {x}?; Encrypted connections between your servers, including servers at home behind a router. | Decision after the audit |
| `shape.ts` | accepts "to review" and "worth a look" | Stored investigation reports still contain the old words |

Left as they are: texts for operators (console commands), messages between the dashboard and `launchroomd`, "control plane" and "main server" in docs about architecture, the wake and error pages in Go, and the prose of the website.

## Second pass

Texts in `app/Support`, `app/Services`, `app/Actions`, `app/Http`, `app/Console`, `config/`, the templates, the CLI and the MCP server, plus leftovers of the patterns above. Paths as in the tables above.

| file | before | after |
|---|---|---|
| `app/Actions/Alerts/SetFallbackChannel.php` | the team that owns the main server can | the team that owns the dashboard’s server can |
| `app/Actions/Backups/DownloadRecoveryKit.php` | Add the control-plane backup destination first. | Add a backup destination for launchroom itself first. |
| `app/Actions/Ingress/SetSharedEdge.php` | The control plane always shares the certificates. | The dashboard’s server always shares the certificates. |
| `app/Actions/Instance/ReplacePreviousControlPlane.php` | there is no previous control-plane server to replace. | there is no previous dashboard server to replace. |
| `app/Actions/Servers/ReplaceServer.php` | The control-plane server is replaced from recovery mode, after restoring the control plane with `install.sh --restore` on a new server. | The dashboard’s server is replaced from recovery mode, after restoring launchroom with `install.sh --restore` on a new server. |
| `app/Actions/Transfers/CreateUpload.php` | The control-plane server doesn’t have room for this file | The dashboard’s server doesn’t have room for this file |
| `app/Actions/Updates/AdvanceUpdates.php` | The main server didn’t start the update | The dashboard’s server didn’t start the update |
| `app/Actions/Updates/AdvanceUpdates.php` | handed to the main server, so | handed to the dashboard’s server, so |
| `app/Actions/Updates/RunControlPlaneUpdate.php` | The control-plane server is not enrolled. | The dashboard’s server is not connected. |
| `app/Actions/Updates/StartControlPlaneUpdate.php` | The control-plane server is not enrolled. | The dashboard’s server is not connected. |
| `app/Actions/Updates/StartControlPlaneUpdate.php` | Automatic updates need a control-plane backup destination. | Automatic updates need a backup destination for launchroom itself. |
| `app/Http/Controllers/Settings/RegistrySettingsController.php` | ' on the control-plane server to use it.' | ' on the dashboard’s server to use it.' |
| `app/Http/Controllers/Settings/UpdatesController.php` | Updating the control plane to | Updating launchroom to |
| `app/Data/Backups/BackupScheduleData.php` | 'Control plane' | 'launchroom' |
| `app/Queries/ServerHealth.php` | the registry on the main server over | the registry on the dashboard’s server over |
| `app/Queries/ServerReplacementPage.php` | restore the control plane on a new server | restore launchroom on a new server |
| `app/Services/Alerts/Conditions/ControlPlaneBackups.php` | a broken main server can’t be restored | launchroom can’t be restored if its server breaks |
| `app/Services/Backups/RestoredControlPlaneRuns.php` | Interrupted: the control plane was restored from a backup. | Interrupted: launchroom was restored from a backup. |
| `app/Services/Backups/EndpointGuard.php` | is part of the control plane, not a backup destination. | is part of launchroom itself, not a backup destination. |
| `app/Services/Deployments/RolloutStatus.php` | 'the main server' | 'the dashboard’s server' |
| `app/Services/Http/DashboardProbe.php` | the main server has no public address yet. | the dashboard’s server has no public address yet. |
| `app/Services/Http/UrlGuard.php` | it points to the control plane itself | it points to launchroom itself |
| `app/Services/Registry/PrivateImageCopier.php` | the registry is running on the main server. | the registry is running on the dashboard’s server. |
| `app/Services/Registry/PrivateImageCopier.php` | Check its free space on the main server. | Check the free space on the dashboard’s server. |
| `app/Actions/Audit/VerifyAuditChain.php` | isn't signed by this control plane. | isn't signed by this launchroom. |
| `features/backups/recovery-mode-banner.tsx` | the control plane was restored from a backup. | launchroom was restored from a backup. |
| `pages/recovery.tsx` | on that server and restart launchroomd. | on that server and restart launchroom there. |
| `app/Services/Imports/ImportDataTasks.php` | Update launchroomd on | Update launchroom on |
| `app/Services/Imports/ImportObjectTasks.php` | Update launchroomd on | Update launchroom on |
| `app/Http/Controllers/Settings/ProfileController.php` | Kept your current e-mail address. | Kept your current email address. |
| `app/Http/Controllers/Settings/ProfileController.php` | Your e-mail address is changed. | Your email address was changed. |
| `app/Actions/Instance/ResetOwnerTwoFactor.php` | has this e-mail address | has this email address |
| `app/Actions/Instance/IssueSignInLink.php` | has this e-mail address | has this email address |
| `app/Actions/Teams/AcceptInvitation.php` | a different e-mail address | a different email address |
| `app/Actions/Teams/AcceptInvitation.php` | Verify your e-mail address first | Verify your email address first |
| `app/Actions/Teams/AcceptInvitation.php` | An account with this e-mail already | An account with this email already |
| `app/Actions/Account/ConfirmEmailChange.php` | Change your e-mail again for a new one. | Change your email address again to get a new one. |
| `app/Notifications/ConfirmEmailChangeNotification.php` | launchroom e-mail address | launchroom email address |
| `app/Notifications/EmailChangedNotification.php` | launchroom e-mail address | launchroom email address |
| `app/Notifications/EmailChangedNotification.php` | another e-mail address. | another email address. |
| `app/Notifications/EmailChangedNotification.php` | The e-mail address of | The email address of |
| `app/Console/Commands/ResetOwnerTwoFactorCommand.php` | E-mail address of | Email address of |
| `app/Console/Commands/Users/SignInLinkCommand.php` | E-mail address of | Email address of |
| `app/Support/Deployments/Failures/RuntimeFailures.php` | The service starts by itself once it is back. | The service starts automatically once it is back. |
| `app/Support/Deployments/Failures/RuntimeFailures.php` | It starts by itself once | It starts automatically once |
| `app/Support/Deployments/Failures/FailureCatalogue.php` | Nothing says how to start this app | No start command found |
| `app/Support/Servers/ServerTestReference.php` | so apps run slower than the plan promises. | so apps run slower. |
| `app/Support/Imports/ImportPlanner.php` | launchroom makes previews of pull requests by itself. | launchroom creates previews of pull requests automatically. |
| `app/Support/Imports/ImportPlanner.php` | Bring the data of { | Data of { |
| `app/Support/Imports/ImportPlanner.php` | "Where the files of {$bucket->name} live" | "Storage location for the files of {$bucket->name}" |
| `app/Support/Imports/SourceGuide.php` | The temporary database logins expire on their own. | The temporary database logins expire automatically. |
| `app/Support/Imports/SourceGuide.php` | CapRover’s session, which ends on its own after 20 days. | CapRover’s session, which expires after 20 days. |
| `app/Support/Imports/SourceGuide.php` | (it also ends by itself) | (it also turns off after 7 days) |
| `app/Support/Imports/SourceGuide.php` | CapRover hands back, which ends on its own after 20 days. | CapRover hands back, which expires after 20 days. |
| `app/Support/Imports/SourceGuide.php` | It turns itself off after 7 days. | It turns off after 7 days. |
| `features/imports/docker-host-form.tsx` | Reading turns itself off after 7 days. | Reading turns off after 7 days. |
| `app/Support/Security/FindingTitle.php` | can sneak requests past | can smuggle requests past |
| `app/Support/Security/InvestigationReport.php` | A shell runs that no launchroom console explains | A shell is running that wasn’t started from a launchroom console |
| `app/Services/Imports/Readers/Heroku/HerokuApi.php` | Reading continues on its own. | Reading continues automatically. |
| `app/Services/Imports/Readers/Railway/RailwayApi.php` | Reading continues on its own. | Reading continues automatically. |
| `app/Services/Imports/Readers/Render/RenderApi.php` | Reading continues on its own. | Reading continues automatically. |
| `app/Services/Imports/Readers/Support/HostedApi.php` | Reading continues on its own. | Reading continues automatically. |
| `app/Services/Imports/Readers/Dokploy/DokployDiscovery.php` | The Compose file lives in the repository | The Compose file is in the repository |
| `app/Services/Imports/Readers/Vercel/VercelProject.php` | Their cache lives in the container | Their cache is in the container |
| `app/Services/Audit/AuditDeliveryFailed.php` | The destination is rate limiting us (429). We will try again. | The destination is rate limiting launchroom (429). launchroom will try again. |
| `app/Services/Audit/AuditForwarder.php` | Delivery failed unexpectedly. We will try again. | Delivery failed unexpectedly. launchroom will try again. |
| `app/Services/Projects/ImageInspector.php` | We couldn’t find | launchroom couldn’t find |
| `app/Http/Controllers/Projects/ImageImportController.php` | an image name we can read | an image name launchroom can read |
| `app/Actions/Projects/ImportImage.php` | an image name we can read | an image name launchroom can read |
| `features/service-settings/detected-plan.tsx` | <span className="text-muted-foreground">We detected </span> | <span className="text-muted-foreground">Detected </span> |
| `app/Actions/Buckets/KeepBucketCopy.php` | The bucket’s files already live on | The bucket’s files are already on |
| `app/Actions/Moves/AdvanceServerMoves.php` | Its files live at | Its files are stored at |
| `app/Actions/Domains/AddDomain.php` | Its files live at | Its files are stored at |
| `app/Actions/Deployments/AttemptRedeploy.php` | Its files live at | Its files are stored at |
| `app/Actions/Backups/StartServiceBackup.php` | Its files live at | Its files are stored at |
| `app/Services/Deployments/DeploymentFactory.php` | Its files live at | Its files are stored at |
| `app/Actions/Buckets/UseExternalStorage.php` | Its files already live at a provider here | Its files are already stored at a provider here |
| `app/Http/Controllers/Buckets/BucketStorageController.php` | Files live at { | Files are stored at { |
| `app/Http/Controllers/Buckets/BucketStorageController.php` | Files live on this server | Files are stored on this server |
| `app/Http/Controllers/AppUpdates/AppUpdateController.php` | updates only when you say so. | no longer updates automatically. |
| `app/Http/Controllers/OAuth/AppSignInController.php` | The person said no. | The person denied access. |
| `app/Actions/Databases/CancelDatabaseUpgrade.php` | The data is being copied already. The upgrade finishes or stops on its own. | The data is already being copied, so the upgrade can’t be cancelled any more. |
| `app/Actions/Updates/CancelControlPlaneUpdate.php` | it goes back to the old one by itself. | it goes back to the old one automatically. |
| `app/Data/Ingress/IngressReportData.php` | launchroom tries again by itself. | launchroom tries again automatically. |
| `app/Data/Ingress/IngressReportData.php` | It tries again by itself. | It tries again automatically. |
| `app/Data/Servers/RequestRejectionData.php` | It reconnects by itself. | It reconnects automatically. |
| `app/Data/Servers/RequestRejectionData.php` | It asks for a new one by itself. | It asks for a new one automatically. |
| `features/service-settings/hibernation-section.tsx` | It opens the page by itself, | It opens the page automatically, |
| `features/security/client-certificates-section.tsx` | Certificates renew on their own every | Certificates renew automatically every |
| `features/imports/discovery-progress.tsx` | Reading picks up by itself, and | Reading continues automatically, and |
| `features/updates/update-status.tsx` | launchroom starts it again by itself if | launchroom starts it again automatically if |
| `features/hibernation/wake-screen-preview.tsx` | The page opens by itself in | The page opens automatically in |
| `features/domains/dns-setup.tsx` | domain goes live by itself. | domain goes live automatically. |
| `features/domains/domain-routing.tsx` | It runs by itself in about a second. | It takes about a second. |
| `features/onboarding/get-started.tsx` | This page updates by itself. | This page updates automatically. |
| `features/servers/add-server-connect.tsx` | This page updates by itself as | This page updates automatically as |
| `features/errors/error-copy.ts` | This page reloads by itself as | This page reloads automatically as |
| `features/moves/dns-switch.tsx` | addresses that follow the server by themselves. | addresses that follow the server automatically. |
| `features/moves/move-checklist.tsx` | Certificates follow by themselves once a record points here. | Certificates are issued automatically once a record points here. |
| `pages/settings/dashboard-domain.tsx` | This page updates by itself. | This page updates automatically. |
| `pages/settings/dashboard-domain.tsx` | Servers switch on their own and keep | Servers switch automatically and keep |
| `pages/settings/dashboard-domain.tsx` | Updates by itself after its next report. | Updates automatically after its next report. |
| `features/service-settings/deploy-section.tsx` | The update waits for you. One click applies it with a few seconds offline. | The update waits for your approval. Applying it takes the service offline for a few seconds. |
| `resources/templates/anubis.yaml` | People pass once, mass scrapers give up. | People pass once, and mass scrapers are kept out. |
| `features/service-settings/buckets-source.tsx` | when the files live at a | when the files are stored at a |
| `pages/settings/tokens.tsx` | title="For you" | title="Personal" |
| `pages/settings/tokens.tsx` | title="For CI" | title="CI" |
| `pages/projects/index.tsx` | Nothing needs your attention. | No action needed. |
| `features/new-project/image-import.tsx` | We couldn’t find | launchroom couldn’t find |
| `features/new-project/image-import.tsx` | an image name we can read | an image name launchroom can read |
| `resources/templates/nextcloud.yaml` | Files live on the service's volume | Files are stored on the service's volume |
| `features/data-transfer/import-sheet.tsx` | label="What happens to the files there" | label="Existing files" |
| `features/data-transfer/import-sheet.tsx` | label="It isn’t empty" | label="Existing data" |
| `pages/projects/settings.tsx` | label: 'Which pull requests' | label: 'Pull requests' |
| `features/servers/server-notices.tsx` | aria-label="What happened" | aria-label="Server notices" |
| `features/updates/update-steps.ts` | ("What happened") | ("Details") |
| `pages/projects/previews.tsx` | ("Waiting for you") | ("Waiting for approval") |
| `cli/internal/output/output.go` (`StatusLabel`), also used by `launchroom import` and the MCP import tools | needs you | needs input |
| `app/Http/Controllers/Api/V1/ImportRunController.php`, `SecurityController.php` (API descriptions) | Needs-you questions, Action needed | open questions, Act now |
| `app/Services/Http/DashboardProbe.php` | Is port 443 open on the main server? | Is port 443 open on the dashboard’s server? |
| `features/servers/public-entry.tsx` | it takes your traffic. | it receives public traffic. |
