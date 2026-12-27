# Hand-off: Storage, server side, part 3 (D170)

Network storage (contract-2 section 1), stopping a taken-over database (3.8), the tests left open by the NFS spike, the dev NFS server, and images kept after `run_once`. Nothing else of section 3. Nothing is committed.

## Problems and decisions

### 1. A NAS that changes its address can block its storage

Contract 1.3 says a running service stays on the old address and the next start uses the new one. That only holds while the old address still answers. The kernel recognizes the NFS server and sends mounts through the new address over its connection to the old one.

| Case (kernel 7.0.5, arm64) | Result |
|---|---|
| Something mounted, old address dead, mount through the new one | hangs |
| The same after the service was killed and unmounted | still hangs, tried once a minute for 8 minutes |
| With `max_connect=4` | still hangs |
| Old address answers, second mount through the new one, then the old one goes away | the mount through the new address stops as well |
| Everything unmounted first, then mounted through the new one | works |
| The old address comes back | everything goes on, new entries get the new address (4 s) |

launchroomd now says so in the report: "it moved from A to B, and this server still waits for the old address. Give the storage its old address back, or restart the server". No data is lost, running services wait. A restart of the server should help, since the kernel forgets the connection; I couldn't try it, because the test shares the laptop's kernel. docs/03 §14.7 is corrected, contract-2 1.3 isn't.

**Recommendation:** keep it like this and put it in the user docs: fixed address for the NAS, or stop the services before changing it.

### 2. The storage tools image has to be pinned again on the dev servers

Setup of a network storage uses the new `check` command. I haven't loaded it into the dev servers: `make storage-tools-image-pin` touches server-1.

### 3. Smaller points

- Way 1 of 3.8 is stricter than the contract: without a saved claim of its own, the server doesn't kill. The normal, polite stop follows.
- Server files with unknown fields are unusable now. A later version that adds a field has to consider older servers.
- Shares of kind `mount` also get the new timeouts and run beside the reconcile pass.
- An empty folder without a marker no longer gives `folder_exists`.
- New for the dashboard: `StorageSetupResult.address`, plus the vocabulary keys and enums in `protocol/CHANGELOG.md`.

## When a database is killed (3.8, for review)

`daemon/internal/storage/takeover.go`, `daemon/internal/reconcile/takeover.go`. Every condition has a test with its opposite. All of them must hold.

**Always**

1. The storage is declared and shared.
2. The Docker volume of that name has this storage's label and this volume's ID.
3. The container has this server's labels and mounts exactly this volume.

**Way 1, the dashboard says so (`takenOver`)**

4. The desired state is signed, for this server and newer than the last one (existing checks).
5. The volume isn't declared here any more, neither by ID nor by name.
6. The new owner is another server.
7. This server had a database's exclusive claim on this volume and storage, and the new epoch is higher than the highest it ever had. That is kept in `storage-claims.json`.

**Way 2, the storage says so (dashboard unreachable)**

4. This server's desired state has the exclusive claim for a database on this volume.
5. The storage is `ready` and was looked at in the last 90 s.
6. Another server's file parses strictly, names this storage, and its file name fits its server.
7. Its claim has the same volume and name, is exclusive, and says `takeoverFrom` = this server.
8. Its epoch is higher than the declared one and than the highest this server ever had. A dashboard restored from a backup therefore can't make an old claim count again.
9. That server isn't in `goneServers`.
10. A second look at least 5 s later says exactly the same.

**What happens:** the container is killed and removed, with launchroomd's own helpers on that volume. The event `taken_over` with the last log lines is saved before the kill and sent until the dashboard has it, also after a restart. The workload is `pending` / `storage_claimed`. Files and Docker's volume entry stay. The own claim is released once no container is left. A kill that doesn't end is reported and tried again in every pass.

**Left over:** if `storage-claims.json` is lost, condition 8 only has the declared epoch. That matters only together with a restored dashboard and an old claim still on the share.

## Seen working on a real NFS server

Through dockerd-guard, in an own test server.

| Test | Shows | Docker |
|---|---|---|
| `TestNFSSetup` | 4.2; 4.1 over IPv6 on another port; the right refusal for read-only, root_squash, NFS 3 only, nobody there, closed port, this server, missing folder | 29.9.1, 26.1.4 |
| `TestNFSSilentShare` | other services are deployed while a share is silent, Postgres keeps its container and every confirmed row, also after a crash of the NFS server | 29.9.1, 26.1.4 |
| `TestNFSOtherPortReconnects` | a service on another port writes again 14 s after a lost connection | 29.9.1 |
| `TestNFSAddressChanges` | the table above: message, nothing stopped, goes on with the old address back | 29.9.1 |
| `TestNFSFirewallOpenConnection` | an app's open connection to the share is cut, a new one refused, the server's own mount goes on | 29.9.1 |
| `TestNFSTwoServers` | ten services each added at once: no claim lost. One database started on both at once: ran on one only. Takeover without the dashboard: killed after 63 s, started on the other after 76 s | 29.9.1 |

Silent share in numbers:

What counts is whether Docker can kill a service that waits for the share, not Docker's version. The first version of this table said the version; the test service had changed between the two runs. Measured again on 29.9.1 with both services:

| A service on the share is removed meanwhile | It can be killed (`sync`) | It can't (`fsync`) |
|---|---|---|
| Slowest reconcile pass | 3 s | 19 s |
| New service without the share runs after | 9 s | 24 s |

Docker 26.1.4 with `fsync`: 19 s and 24 s as well. In the worst case a removal holds up every other deployment on the server for about 20 s per pass, which is the limit in docs/03 §14.7.

`TestNFSTwoServers` failed in its first run, in the test itself: busybox's `sync` waits for every filesystem of the kernel, so the services hung on another experiment's dead share. The service now syncs only its own file. The same can happen to a user's app that calls `sync()` while any network storage on the server is silent.

## Not verified

- A real NAS, amd64, and two servers with separate kernels (both launchroomd shared one).
- Behaviour on a server's own network namespace. In a container's, the kernel mounts with `fatal_neterrors=ENETDOWN:ENETUNREACH`; on a real server it should be `none`.
- Docker 26 for the other four tests.
- The full suites, as agreed. The dashboard's contract tests ran (228 pass) before the last change of the test code, no protocol change since.

## Also done

- **Addresses in Tailscale's range** no longer ask for the public confirmation outside the private network. Tested for IPv4 and IPv6, inside and outside, `100.100.100.100`, and a name with a public answer beside it. The guard doesn't ask for that confirmation at all, it only refuses; no second place in Go has the gap. The dashboard's check of literals (`NfsAddress::isPublic`) already draws the same line.
- **Images after `run_once`** stay for 24 h, also across restarts and when the disk is nearly full. The images are taken out after the selection, so everything else is freed as before.
- **`make dev-nfs`** starts the NFS server for the fake servers, `make dev-nfs-delete` deletes it, `make down-dev-extras` stops it. It refuses while a fake server has it mounted.
- Docs: docs/03 §14, 04, 05, 09 §6.7, 11 §6, `protocol/CHANGELOG.md`.

Unit tests with `-race` and lint pass for the touched packages, `make lint-deploy` too. The integration tests are vetted, not linted.
