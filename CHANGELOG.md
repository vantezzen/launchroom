# Changelog

Changes per release. The release workflow copies the section of the released version into the GitHub release.

## Unreleased

### Improved

- A new version goes live sooner after its build: its image is downloaded as soon as it is built, health checks of a starting app run more often at first, and the steps of a deployment no longer wait for the next poll of a queue.
- Pushes of Next.js apps are much smaller: unchanged packages are no longer packed, uploaded and downloaded again. For a small app that is 2 MB per push instead of 42.
- Builds with a lot of output no longer keep the dashboard busy: storing 300 log lines takes a seventh of the CPU.
- Housekeeping stays out of the way of deployments: the daily cleanup waits for a running build, and the jobs of every full minute leave the CPU to a starting app.
- Copying images between servers that only reach each other through the relay is about three times as fast.
- When several builds wait, short ones go first. A long build is never held back for longer than it is expected to take.
- Several builds in a row no longer get slower and slower: the build engine is restarted between them.
- launchroom uses about half as much CPU while nothing happens on a server with one core, which leaves more for builds and your apps.
- Measuring how large your volumes are takes a few seconds. On servers with a large build cache it kept the CPU busy for over a minute, twice an hour.
- The security scan of a new version starts once it has been live for 10 minutes, and is skipped when another version replaced it by then. Automatic security updates are still scanned at once.
- JavaScript, CSS and font files that the edge serves itself take a quarter of the CPU and a third of the time on apps with the web firewall: they no longer go through its rules. Pages, API requests and missing files still do.

### Fixed

- A secret that launchroom generated for the first deployment of an app, such as Laravel's `APP_KEY`, is hidden in the logs of that deployment as well.
- Deploying an app no longer closes the WebSocket connections of the other apps on the server. They stay open for up to an hour after a change.
- `./launchroom uninstall` with `delete` also removes the images of earlier deployments. They stayed on the server before.
- Small servers no longer log "this first build starts from scratch" on every build.

## 0.3.2

### Improved

- Pushes go live faster on small servers. A build no longer waits for the security scan of the previous deployment, which took up to 2.5 minutes on one CPU core.
- An open project page no longer slows down the deployment it shows, and launchroom checks its own containers less often.
- Images of Node.js apps are up to 270 MB smaller, so servers download and start them sooner.
- The first deployment of a Node.js app skips a package installation that took over a minute on a small server.
- Servers download the build tools after the installation, before the first deployment needs them.
- The first start after an installation takes about a minute less, and images are downloaded at the same time.
- The dashboard image is 126 MB smaller.
- Builds of Laravel apps and other apps with many files are several times faster on small servers. A change to a Laravel app went live after 5 minutes on a server with one CPU core and 2 GB of memory. Before, its build alone took 24.
- Pushes of Laravel and other PHP apps are much smaller: unchanged Composer packages are no longer uploaded and downloaded again with every push.
- Queue workers, schedulers and other processes of an app go live together with it. Before, they could wait up to a minute longer.
- launchroom uses less CPU while nothing happens, most noticeably on servers with one core.
- The build engine gives its memory back after a build, up to 0.8 GB on a small server.
- Images of Laravel and Symfony apps no longer contain Node.js and `node_modules`, unless the app needs them while it runs. You can turn this off under **Settings → Build**.
- Small servers with swap have room for more services, such as a database next to a few apps.
- Sites and the dashboard load faster for visitors far away from the server. The installer offers to change two network settings; [the docs](https://launchroom.vantezzen.io/docs/getting-started/install#network-settings) have the commands for an existing server.
- The security scan of images without Next.js no longer reads the whole image twice.
- A web firewall exception can leave out the content of requests to one address, for services that receive code or queries, such as an error tracker. Templates can bring such exceptions.

### Fixed

- Updating launchroom while a build ran failed that deployment. The build now starts again after the update.
- Every deployment closed all security findings of the service and opened them again after the scan, with their alerts. They now stay open until the new version is scanned. Matching them also slowed down deployments on small servers.
- A deployment, a new domain or a changed number of replicas could fail the requests of visitors who were connecting at that moment.
- New project no longer warns about SQLite when a database is selected.
- The web firewall blocked `git clone` and `git push` to Gitea and other git servers, and requests with JSON types such as `application/vnd.api+json`.
- The web firewall blocked error reports sent to GlitchTip. New installs from the template receive them. For a GlitchTip you already run, [add the exception](https://launchroom.vantezzen.io/docs/observability/error-tracking#reports-blocked-by-the-web-firewall) once.
- Projects can be deployed from a git server that runs on the same server.
- A build no longer fails when the build engine doesn't answer in time on a busy server. It is started again.
- Get started recognizes a connected GitLab, Gitea or Git server under **Deploy on every push**.
- A new volume is no longer placed on top of another card on the project page.
- The first deployment shows the command that is running instead of an old warning.
- The Gitea template says that the first account becomes the administrator.

## 0.3.1

### Improved

- Deployments are faster on small servers. On a server with one CPU core, the first deployment of the example website went live after 4 minutes instead of 23.
- launchroom uses less than half the CPU time when idle.
- The security scan runs once a deployment is live, no longer during its build.
- New projects are inspected once instead of twice.

### Fixed

- An update that restarted the queue store could keep the dashboard offline for an extra minute.

## 0.3.0

### What you need to do

- Update your servers too, under **Settings → Updates**. Changing database passwords, connection counts and database access from a laptop need the new version on the server.
- Production logs are now kept for 7 days instead of 1, unless you changed the setting. Check whether that fits if your logs contain personal data.
- Backup destinations need an `https://` address. Destinations saved with `http://` are marked, and servers don't back up to them until the address is corrected.
- Apps built without a Dockerfile are rebuilt once on their next deployment.

### New

**Projects and deployments**

- New project has one field for repositories, Git URLs, Docker images and templates.
- Before the first deployment, one page shows the server, the build steps, the address, databases and variables. You can paste an `.env` file, change build commands and the folder, and add workers and cron jobs.
- The first deployment shows its steps, times and latest output in one card, then the live site or the reason it failed.
- Templates can show a first step after going live, such as creating the admin account.
- Adding a cron job asks for its schedule. Adding a Docker image detects its port.
- **Undo this change** takes back the change that made a deployment fail.
- Failed deployments quote the app's own last lines.
- Static sites with serverless functions get a warning that the functions won't run.

**Databases**

- Change the password of a managed database. launchroom updates the variables and restarts the services that use it.
- See how many connections PostgreSQL, MySQL and MariaDB use, with an alert before they run out.
- Replacing or recovering a server restores PostgreSQL databases with point-in-time recovery to the newest archived change. The expected loss is shown first.

**Local development**

- `launchroom run` opens the PostgreSQL, Redis and Valkey databases of environments other than production while your app runs. The token needs the permission **Connect to databases**, which full access doesn't include.
- Values in `.env.local` win over launchroom's in `launchroom run`.
- Owners and admins can let a developer read secrets outside production.
- The CLI names the values it left out and why, and asks before linking a folder to production.

**Setup, email and alerts**

- Install launchroom while your server is being created, with a start script for the provider's order form.
- `--recommended` accepts every recommended change to the server and lists them first.
- **Settings → Email** sends mail through Resend, Postmark, Amazon SES or an SMTP server.
- Invitation links can be copied.
- Get started covers alerts, automatic updates and a monitor outside your server.
- Alert channels that fail are listed under **Needs attention**.

**Logs, activity and canvas**

- Logs hide health checks by default, and `-text` leaves out matching lines.
- Activity shows all changes with the person who made them, and has filters.
- Shared variables are managed in the dashboard.
- launchroom Buckets and external services can be connected on the canvas.

**Templates and docs**

- GlitchTip template and external service for error tracking.
- New guides: work on it locally, track errors with GlitchTip, rotate a leaked secret, what to do when a site is under attack, when a server gets too small, and how to leave launchroom.

### Fixed

- Apps started through npm, npx or pnpm scripts and PHP apps now receive the stop signal, so requests and jobs in progress can finish. Each app gets this with its next deployment.
- Log lines no longer appear twice or in the wrong order.
- Email that could not be sent is no longer reported as sent.
- **Visit** no longer opens a custom domain without a DNS record.
- Laravel projects are shown with PHP, and failed detection shows a readable reason.
- Rollbacks name the secrets that differ, and automatic deployments pause only for projects with a repository.
- The installers wait for a new server's own package updates instead of failing.
- Offline servers that run nothing are shown as a warning.

### Security

- The setup link no longer ends up in the boot log of an unattended install.
- A secret stays a secret when its variables are put on the canvas or promoted.
- Changing the host, port or username of an SMTP service, or the endpoint of S3 backup or registry storage, asks for the password or key again.
- `MAIL_MAILER=log` no longer writes the content of emails to the log in production.
