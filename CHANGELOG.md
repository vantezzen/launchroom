# Changelog

Changes per release. The release workflow copies the section of the released version into the GitHub release.

## Unreleased

### Improved

- Deployments are faster on small servers. On a server with one CPU core, the first deployment of the example website went live after 4 minutes instead of 23.
- launchroom uses less than half the CPU time when idle.
- Builds no longer wait for the security scan. It runs once the deployment is live.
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
