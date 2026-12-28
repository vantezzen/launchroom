# First setup

For a user who has no launchroom server yet. Go through it with them one step at a time.

## Check that it fits

launchroom needs a Linux server the user controls. Tell them when something else fits better:

- They need servers in many regions, or don't want to maintain a server: a hosted platform.
- They have one static site and no server: a static host.
- The app runs on a function platform's own storage, queues or edge runtime: name the parts that need a replacement before they decide.

## 1. A server

- Ubuntu 24.04 or Debian 12 or 13, x86_64 or arm64
- 2 vCPU and 4 GB of memory recommended. 2 GB is the minimum
- 40 GB of disk or more
- Ports 80 and 443 free and reachable from the internet

Any provider works. Don't rent a server for the user.

If Coolify, Dokploy, CapRover or Easypanel already uses ports 80 and 443, don't stop it. launchroom can be installed next to it with `--side-by-side`: https://launchroom.vantezzen.io/docs/migrate/same-server

## 2. Install

The user runs this on the server. It asks before it changes anything outside its folder:

```sh
curl -fsSL https://launchroom.vantezzen.io/install | sudo sh
```

The dashboard gets a free `https://<ip>.sslip.io` address. To use their own domain, they first point an A record at the server:

```sh
curl -fsSL https://launchroom.vantezzen.io/install | sudo sh -s -- --domain dash.example.com
```

Run the installer over SSH yourself only when the user asks you to. Without a terminal, it doesn't ask questions and needs flags instead, for example `--install-docker`. Tell the user which flags you want to use first. All options: https://launchroom.vantezzen.io/docs/reference/installer

## 3. Account

The installer prints a setup link that works once, for 60 minutes. The user opens it and creates the owner account. For a new link, they run `sudo ./launchroom setup-token` in the install folder.

## 4. Project

The user does this in the dashboard:

1. Connect the git provider under **Settings → Git**. A public repository also works without it.
2. Open **Projects → New project**, choose the repository and check what launchroom detected.
3. Add the database it suggests, if there is one.
4. Choose **Create and deploy**, or **Create without deploying** to enter variables first.

Give them the list of variables the app needs, with a note on which ones are secret.

## 5. Connect the folder

Continue with "Connect" in [SKILL.md](../SKILL.md).

## Afterwards

- Add storage for backups under **Settings → Backups** and save the recovery kit.
- Point a domain at the app under the service's **Settings → Domains**.
