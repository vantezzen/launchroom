<p align="center">
  <picture>
    <source media="(prefers-color-scheme: dark)" srcset=".github/assets/logo-white.svg">
    <img src=".github/assets/logo.svg" alt="launchroom" height="56">
  </picture>
</p>

<h3 align="center">The comfort of a cloud host. On your server.</h3>

<p align="center">
  <a href="https://github.com/vantezzen/launchroom/actions/workflows/ci.yml"><img src="https://github.com/vantezzen/launchroom/actions/workflows/ci.yml/badge.svg" alt="CI"></a>
  <a href="https://github.com/vantezzen/launchroom/releases/latest"><img src="https://img.shields.io/github/v/release/vantezzen/launchroom?sort=semver" alt="Latest release"></a>
  <a href="LICENSE"><img src="https://img.shields.io/github/license/vantezzen/launchroom" alt="MIT license"></a>
</p>

<p align="center">
  <a href="https://launchroom.vantezzen.io">Website</a> ·
  <a href="https://launchroom.vantezzen.io/docs">Docs</a> ·
  <a href="https://launchroom.vantezzen.io/docs/getting-started/install">Install guide</a>
</p>

launchroom is a self-hosted PaaS for your apps and databases, on one server or several.

- **Deploy from git.** Pick a repository and a domain. launchroom builds the app, gets the certificate and deploys every push without downtime.
- **Add servers with one command.** launchroom sets up the private network, the image registry and the routing between them. You don't exchange SSH keys.
- **Managed on your server.** Once you connect S3 storage, production databases are backed up daily, and a backup is restored every week to check it. Every public app sits behind a web firewall.
- **Used in production.** Our own projects run on one VPS for €12 a month, which handled 234 million requests in 30 days ([case study](https://launchroom.vantezzen.io/case-study)).
- **Free and open source.** MIT licensed, every feature included, no account with us.

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="site/public/screenshots/canvas-dark.webp">
  <img src="site/public/screenshots/canvas-light.webp" alt="A project canvas in the launchroom dashboard">
</picture>

<p align="center">
  <a href="https://youtu.be/cVQtflGI1pM"><img src=".github/assets/overview-video.jpg" alt="Watch launchroom in one minute on YouTube" width="480"></a><br>
  <a href="https://youtu.be/cVQtflGI1pM">Watch launchroom in one minute</a> or the <a href="https://youtu.be/73LkaA3ZYMk">20 minute walkthrough</a>
</p>

## Highlights

- **Your computer at home builds, your VPS serves.** launchroom sends builds to the machine at home and ships the images to the servers that run them.
- **Run apps at home too.** Visitors connect to your VPS, which passes requests to the machine at home over the private network. You open no ports on your router.
- **Drop in a database.** Add Postgres, MySQL, MariaDB, Redis/Valkey, MongoDB or ClickHouse to the canvas and it is connected: credentials, private network path and startup order are set up for you. Backups go to your own S3 storage, with point-in-time recovery for Postgres.
- **Previews for pull requests.** Switch them on for a project, and each pull request gets its own address and its own database, with the link posted in the pull request.
- **Every server on one screen.** See each server's load, which service takes how much CPU and memory, and how the servers are connected.
- **Builds without a Dockerfile.** Next.js, Laravel, Django, FastAPI, Node servers, static sites and more are detected and built; a repository Dockerfile is used when there is one.
- **Releases you can undo.** Health-checked rollouts, instant rollback, staged changes, environments and Compare & promote from staging to production.
- **Your server stays yours.** launchroom keeps to one folder, never logs into your servers and keeps your apps running when the dashboard is down.

Also included: HTTPS on every domain, encrypted variables, logs, metrics and alerts, teams and 2FA, templates and Compose import, `launchroom.json` config as code, a public API and the `launchroom` CLI.

## Before you rely on it

- Set up [backups](https://launchroom.vantezzen.io/docs/databases/backups) and save the [recovery kit](https://launchroom.vantezzen.io/docs/databases/restore-and-disaster-recovery).
- The dashboard runs on one server and is not highly available. Your apps keep running while it is down.
- There are about 30 app templates. For anything else, import a Compose file or deploy an image.

[How launchroom compares](https://launchroom.vantezzen.io/alternatives) to other platforms, including where they are the better choice. Something missing or broken? [Open an issue](https://github.com/vantezzen/launchroom/issues).

## Install

On a Linux server with Docker Engine 24 or newer and the compose plugin (the installer installs Docker with Docker's official script if it's missing):

```bash
curl -fsSL https://launchroom.vantezzen.io/install | sudo sh -s -- --domain dash.example.com
```

The [install guide](https://launchroom.vantezzen.io/docs/getting-started/install) covers requirements, DNS and your first deploy. Then [add a server](https://launchroom.vantezzen.io/docs/servers/add-a-server) or [deploy your first app](https://launchroom.vantezzen.io/docs/getting-started/first-deploy).

More servers join with one line: Linux machines (x86_64 or arm64), and Macs with OrbStack, Docker Desktop or Colima. A Mac builds for every server, x86 included, and with OrbStack or Colima it can run apps too ([macOS guide](https://launchroom.vantezzen.io/docs/servers/macos)).

### Set it up with your coding agent

The launchroom skill teaches Claude Code, Cursor, Codex and other agents to deploy to your server:

```bash
npx skills add vantezzen/launchroom
```

Then ask, for example, "Deploy this app on my VPS". You install launchroom, create the project and enter secrets yourself. To let the agent use your dashboard directly, [connect it over MCP](https://launchroom.vantezzen.io/docs/projects/ai-agents).

### Verify the release

The installer downloads the release bundle and refuses it unless its cosign signature verifies (keyless, issuer `https://token.actions.githubusercontent.com`, identity `https://github.com/vantezzen/launchroom/.github/workflows/release.yml@refs/tags/v<version>`). The same identity is pinned for later self-updates. To check a bundle by hand:

```bash
cosign verify-blob --bundle launchroom-deploy.tar.gz.sigstore.json \
  --certificate-identity https://github.com/vantezzen/launchroom/.github/workflows/release.yml@refs/tags/v0.1.0 \
  --certificate-oidc-issuer https://token.actions.githubusercontent.com launchroom-deploy.tar.gz
```

Updates run from Settings → Updates in the dashboard ([updates guide](https://launchroom.vantezzen.io/docs/operations/updates)).

## Documentation

- User docs: [launchroom.vantezzen.io/docs](https://launchroom.vantezzen.io/docs) (servers, projects, builds, databases, observability, security, API and CLI)
- Design docs and decision log for contributors: [`docs/`](docs/README.md)

## Develop

Everything runs in Docker; the host needs Docker and `make`.

```bash
make up     # start the dev stack
make help   # list all tasks
```

Repository layout:

- `dashboard/`: control plane (Laravel + Inertia/React)
- `daemon/`: `launchroomd`, the per-server daemon, plus `dockerd-guard` and the ambassador (Go)
- `cli/`: the `launchroom` CLI (Go)
- `protocol/`: dashboard ↔ daemon contract (JSON Schemas, signing spec)
- `skills/`: the launchroom skill for coding agents
- `packages/`: JS packages (`@vantezzen/launchroom-next-adapter`)
- `deploy/`: install bundles, install scripts and images
- `site/`: website and user docs
- `dev/`: local development environment
- `docs/`: design docs and decision log

## Contributing

Read [CONTRIBUTING.md](CONTRIBUTING.md) to get started and [AGENTS.md](AGENTS.md) for the rules every change follows.

## Security

Report vulnerabilities privately as described in [SECURITY.md](SECURITY.md).

## License

[MIT](LICENSE)
