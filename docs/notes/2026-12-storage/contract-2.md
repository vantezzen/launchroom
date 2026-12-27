# Storage contract, part 2: S3, S5, S6, S7

Extends `contract.md` (D170). Everything there holds unless a line here says "changes". Written from the code on 2026-12-26; nothing here was run. "Reuse" names functions that exist, everything else is new.

- **S3** network storage (NFS) launchroom mounts itself
- **S5** large copies in a server move without staging the whole file
- **S6** bring a disk along, or move a service between two servers that see the same share
- **S7** one app volume used by instances on several servers

## Needs the owner's approval

Nothing at the moment. The wider NFS rule and the database stop (3.8) use only rights that exist or are approved below. A step that turns out to need more goes back to the owner.

## Approved by the owner on 2026-12-26

Their answers, as passed on by the lead: "Yes no problem. The fact everything must be in a launchroom folder significantly reduces the risk for anything here. Let's also really try to be flexible here! I'd say IPv6, host names and public addresses and a different port should also be ok." On the database that keeps running after a takeover: "Yes in that case its ok."

### A. Rights and security rules

**A1. The NFS mount rule (S3), wider than first designed.** dockerd-guard lets launchroomd create Docker volumes with `type=nfs` and fixed options (1.2). Allowed: IPv4 and IPv6, private and public addresses, host names, any port. launchroomd resolves names and opens one TCP connection to the share before a mount.
- *What a taken-over dashboard gains*: it can make a server mount any NFS export the server reaches, also one of the attacker's on the internet, and move service data there. It can use the connection check to learn which addresses answer. A foreign NFS server also talks to the server's kernel, which a private-only rule would have limited to the local network.
- *What limits it*: services get only `launchroom/<name>`, `nosuid` and `nodev` are fixed, the refused addresses in 1.2, and no port or option outside the rule.

**A2. NFS 4.1 next to 4.2.** Buckets stay refused on 4.1, because the gateway exits there.

**A3. One more file name in the setup upload**: `launchroom/.server-<16 hex>`, at most 512 KiB, through the same never-started helper. Each server writes down which data on a shared storage it uses.

**No new right**: the data helper's verb `check` (1.4), the firewall rule for shares (1.2), S5, and the database stop, which uses the guard's existing container removal.

### B. Product decisions

| # | Question | Decision |
|---|---|---|
| B1, B2 | Public addresses, host names, IPv6, ports | allowed, see A1. Public addresses need a confirmation (1.7) |
| B3 | A database too large to pass through the dashboard as a dump (S5) | its stopped data folder is copied when both servers have the same CPU type and the image is identical |
| B4 | Downtime of a large copy (S5) | the service is stopped for the whole copy; the plan shows the time |
| B5 | Bringing a disk along (S6) | everything on the disk moves together |
| B6 | A server comes back with a database that was taken over on a share | launchroom stops that container, for databases only (3.8) |
| B7 | Who may turn on use by several servers (S7) | whoever may change the service's volumes, after a warning |

SMB stays out (1.8).

## 0. Shared ground

### 0.1 Features

| Feature | Covers | Missing on a server |
|---|---|---|
| `networkStorage` | kind `nfs`, its refusals | can't be chosen: "Update launchroom on {server} to use network storage." |
| `storageClaims` | `volumes[].claim`, `.server-…` files, marker field `server`, setup actions `take_over` and `fork` | S6 and S7 refuse the server; S1 and S2 work as before |
| `streamTransfer` | S5 | the staged way with its limits |

All three need `storage`. Go: `state/features.go`; PHP: `DaemonFeature`, `NodeStateField`, `FeatureGate`. Decoding is strict, so a field goes only to servers that announce its feature. A server that has data on an `nfs` storage and loses `networkStorage` gets no new NodeState version, exactly like `DeclaredStorages::blocked()` does for `storage`. The same holds for `storageClaims` while one of its volumes has a claim.

### 0.2 Order

1. The spike for S3 (6.1) comes first, then the claims (1.6). S5 is independent of both.
2. Databases on a share need claims.
3. S6 with a disk needs `storageClaims` for the marker field. S6 on a share, 3.8 and S7 need claims.
4. Dashboard part two of S4 (restores, Replace server, server moves) goes before S6: both change `MovePlanner` and `ReplaceServer`.

### 0.3 What changes in `contract.md`

- §12 S5 "only `TransferStore` and the plan's second check change" isn't enough: the target server also stages the whole file (`transfer.Fetch`).
- §12 S7 put the claim into the volume's folder. It is now a file per server next to the marker, because a service could delete a file in its own folder.
- §2.1 unique index on `uuid` becomes unique on (`uuid`, `owner_server_id`) (3.6).

## 1. S3: network storage launchroom mounts

### 1.1 Protocol

`StorageKind` gains `nfs`. `StorageSpec` gains these fields, only valid for `nfs`, `lr:"feature=networkStorage"`. All are plain values, so the struct stays comparable.

| Field | Type | Rule |
|---|---|---|
| `host` | `NFSHost` | an IPv4 or IPv6 address in canonical form (no brackets, no zone), or a DNS name: lowercase, up to 253 characters, labels `[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?`, one label allowed ("nas"), the last label not all digits. A literal in a refused range (1.2) is invalid |
| `port` | integer | 1 to 65535, always sent, 2049 unless the user chose another |
| `allowPublic` | bool | the user confirmed a public address |
| `exportPath` | `NFSExportPath` | `/`, or `(/[A-Za-z0-9._-]+)+` up to 255 bytes, no `.` or `..` segment, no trailing `/` |
| `nfsVersion` | enum | `4.2`, `4.1` (A2) |

- `filesystem` is `nfs4`. `uuid` and `mountPoint` are invalid. (`host`, `port`, `exportPath`) is unique within a NodeState.
- Both grammars go to `vocabulary.json`, so PHP validates with the same expression.
- `StorageStatus` gains `address` (the literal in use), `addressSince`, and `problem` (`unresolved`, `refused_address`, `public_address`), all optional. `Sharing` of kind `nfs` is always `shared`.
- `StorageSetupRefusal` gains `unreachable`, `denied`, `version`, `address`, `public`, `not_writable`, `owner`, `sync`.
- `StorageSetupResult` gains `checks {xattr, lock: bool, warnings[]}` for `create`, `adopt` and joining, on kinds `nfs` and `mount`.
- `format` with kind `nfs` is invalid.

### 1.2 Guard, addresses and firewall

`storagevol.Shape` gains shape 3. `ParseOptions` stays the strict inverse of `Options`:

```
type=nfs
device=:<exportPath>
o=addr=<literal address>,port=<port>,vers=<4.2|4.1>,proto=<tcp|tcp6>,hard,timeo=600,retrans=2,nosuid,nodev
```

- `proto` follows the address: `tcp6` for IPv6, `tcp` for IPv4. The guard refuses any other pair.
- The guard accepts **only a literal address** in canonical form, never a name. Docker would resolve a name itself at every mount, after the check. Docker also passes an IPv6 literal through its resolver, which returns the same address (read in moby v28.0.0, `volume/local/local_unix.go`; its own test in 6.1).
- The whole export is the volume; containers get only `launchroom/<name>` through `CheckSubpath`, as for the other kinds.
- `checkVolumeMount`: Docker's restart policy must be `no` for `nfs` as for `mount`. `docker.RefOf(...).NoRestart` returns true for both, so `ownRestart` takes over the restarts.
- `judgeProbe`: the probe must report an `nfs4` filesystem; the "same device as the system" rule stays. As for kind `disk`, the guard relies on the probe, because the host's mount table shows nothing before the mount.

**Refused addresses.** One list in Go (`storagevol`), used by guard, launchroomd and, through `vocabulary.json`, by the dashboard for literals:

| | IPv4 | IPv6 |
|---|---|---|
| This server | `0.0.0.0/8`, `127.0.0.0/8` | `::`, `::1` |
| Link-local and cloud metadata | `169.254.0.0/16`, `168.63.129.16` | `fe80::/10`, `fec0::/10`, `fd00:ec2::254` |
| Multicast, reserved | `224.0.0.0/4`, `240.0.0.0/4`, `192.0.0.0/24` | `ff00::/8` |
| launchroom's private network, only while this server is in it (D170 lead, 2026-12-26; always: its own address there, those of the team's servers, and `100.100.100.100`) | `100.64.0.0/10` | `fd7a:115c:a1e0::/48` |
| IPv4 written as IPv6, which would get around the list | | `::ffff:0:0/96`, `64:ff9b::/96`, `64:ff9b:1::/48`, `2002::/16`, `2001::/32` |

The guard has no network, so launchroomd alone also refuses this server's own addresses and the networks of Docker and launchroom, read from the interfaces and Docker at every check.

**Normal setups this blocks**, with the way out named in the refusal:
- A NAS reached through the user's own Tailscale has an address in `100.64.0.0/10`, the range launchroom's private network uses too. **Allowed on a server that isn't in launchroom's private network** (one server is the normal setup), after the checks of 1.3. Refused on one that is, because the address would lead to another launchroom server: use its address in the local network, or mount the share on the server. Joining the private network later, while a storage uses such an address: the join says before it starts which storage becomes unreachable and needs a confirmation; the storage is then `missing`, nothing is stopped. The guard can't see the private network's state reliably, so launchroomd decides this; the guard refuses only the fixed rows. To verify in the spike: a kernel-mode Tailscale of the user next to launchroomd, and that containers can't reach the share there either.
- A share served by the same server, or by a container on it. Add the disk or folder's mount directly.
- `.local` names. launchroomd has no mDNS. Use the address or a DNS name.

**Private or public**: private is `10/8`, `172.16/12`, `192.168/16` and `fc00::/7`. The range of private networks like Tailscale (`100.64.0.0/10`, `fd7a:115c:a1e0::/48`) needs no confirmation either, where it isn't refused. Everything else that isn't refused is public. A home network with global IPv6 addresses therefore counts as public too, and the text says "public address", not "on the internet".

**Firewall.** `ruleset.go` gets drops for tcp and udp to every address of every declared `nfs` storage on its port. First in `egress`, before `established`, so a connection from before the rule ends as well, and before `LR_FIREWALL_ALLOW_PRIVATE`. `egress` covers apps and builds. The server's own mounts don't pass `forward` and aren't affected.
- Addresses covered: the literal or **all** current answers for the name, plus every address in a Docker entry that still exists. So an address that changed stays blocked until its last entry is gone.
- Order: launchroomd applies the rule and gets the kernel's confirmation before it asks Docker for the first mount of an address. If the ruleset can't be applied, no new start: state `error`.
- Not covered: other addresses of the same device that no declared name gives, and the time until launchroomd sees a DNS change (up to 5 minutes). With `LR_FIREWALL=off` there is no rule at all. The public confirmation says so.

### 1.3 launchroomd: mounting and losing the share

Before anything asks Docker to mount an `nfs` storage, `Manager.look` runs three steps, and `Ready` runs them again right before each start: find the address (below), check it against the refused list and `allowPublic`, connect to `address:port` with 3 s timeout. NFS 4 needs only this one port. No connection: state `missing`, Docker isn't asked.

**Finding the address** (new `storage/network.go`)

| Question | Rule |
|---|---|
| Who resolves | launchroomd with the server's resolver, A and AAAA, 5 s, at most 16 answers. The name is absolute, search domains aren't used, except for a single label |
| When | at setup, before a start when the last answer is older than 60 s, and at every storage check (5 min, 30 s while there is a problem) |
| All answers are checked | one refused address refuses the whole name. At setup `address`; later `problem: refused_address`, no new starts, running services stay |
| Which one is used | the address in use, as long as it is among the answers. Otherwise IPv4 before IPv6, each in numeric order, the first that accepts a connection. Changing order in DNS therefore changes nothing. The choice is saved in launchroomd's data folder |
| Address in use is still named but doesn't answer | stay with it for 2 checks at least 30 s apart, then try the others |
| Name doesn't resolve | go on with the saved address: `problem: unresolved` as a hint, starts allowed when the connection and the marker are right |
| A private name becomes public without `allowPublic` | `problem: public_address`, no new starts until someone confirms |

**When the address changes**
1. The firewall gets the new address. The old one stays blocked too.
2. Only the storage's own entry (`lr-st_…`) is removed and created with the new address, and the probe must find **the same marker**. Otherwise `mismatch`, and nothing else changes: a name that suddenly leads to another device starts nothing.
3. Each service's entry (`lr-v_…`) is replaced at the service's next start, only when no container, running or stopped, refers to it. Docker refuses the removal otherwise. The entry holds no data, and removing it leaves the files (`s0.md`). A crash between removing and creating is harmless: `ensureLocked` finds marker and folder and creates the entry.
4. A running service keeps running on the old address. When the old address is dead its file access hangs. **Corrected 2026-12-27:** a restart doesn't help then. The kernel recognizes the NFS server and sends mounts through the new address over its connection to the old one, also after the service was killed (tried for 8 minutes). What helps: bring the old address back, or restart the server (not tested). A planned change works when every service on the storage is stopped first. The page names both addresses and says this; it offers no restart of the service. A container that exited is removed and created again instead of started, because it still refers to the old entry. A deploy with overlap uses the old entry while the old container runs.
5. `docker.CheckVolumePlace` treats an entry that differs only in `addr` and `proto` as outdated, not as foreign. Otherwise the reconciler would report the running service as broken.

| Event | What happens |
|---|---|
| Share unreachable at a start | `missing`, workload `pending` with `storage_missing`, retried every 30 s like today |
| Share lost between the check and the mount | Docker's API can block for minutes (`s0.md`: 2.5 to 4). The probe has its 20 s limit; launchroomd starts no second probe or mount for this storage while one hangs |
| Share lost under a running service | its file access hangs (`hard`) and continues when the share is back. Never stopped, no liveness restart (`livenessRestart` already asks `storageReady`). State `missing`, existing alert |
| Stopping a service while the share is gone | the stop can hang in the kernel. launchroomd gives up after the normal timeout, reports "Waiting for its network storage", and tries again in the next pass. Other workloads go on |
| Backup, measurement, copy, deletion | `lock` refuses up front when not ready. When the share goes away during it, the task ends at its own timeout and counts as failed |
| launchroomd restarts | services keep running. A service that exits meanwhile waits until launchroomd is back (accepted in `s0.md`) |
| Docker or server restarts | nothing starts by itself (policy `no`), launchroomd starts services after the check |
| Share comes back with other content | marker differs: `mismatch`, no new starts |

A task on one storage must not hold the reconcile pass. Builder A checks every Docker call in a pass that touches a container on an `nfs` or `mount` volume for a timeout.

### 1.4 Setup

Reuse `storage_setup` with `create` and `adopt`, `Manager.Setup`, `setupLook`, `setupTar`. New between look and marker: the data helper's verb `check` on a throwaway folder (`Manager.throwawayPlace`, `RemoveThrowaway`).

| Step | On failure |
|---|---|
| create, write, `fsync`, read back, rename, delete a file | `not_writable`, `sync` |
| change the owner to uid 999 and back | `owner` |
| take and test a lock (`fcntl`, two descriptors) | not a refusal: `checks.lock=false` |
| write and read a `user.` attribute | not a refusal: `checks.xattr=false` |

- For kind `nfs` a refusal stops the setup, and the marker isn't written. For a share the server mounted, the same findings are only `warnings`, because such shares must keep working. The check runs there only at a new setup or when the user asks for it.
- **Crash**: the throwaway folder is swept like today. Marker written, result lost: the repeated task finds its own marker and succeeds (existing rule). Setup is idempotent by `storage.id`.
- **Answers say no more than needed**, so the form is no port scanner: a name that doesn't resolve, a refused connection, a timeout and something that isn't NFS all give `unreachable` with one text. `denied` and `version` appear only after an NFS server answered. Docker's own message goes to the server's log, not to the dashboard. The time an answer takes can still give a hint. Adding, retrying and changing an address need the permission for adding storage and share its limit (6 a minute), plus 30 failed tries per team and hour.
- Another folder tree in the export is fine. A folder `launchroom/` without marker is `folder_exists` as today.

Texts (`StorageWords`):

| Refusal | Text |
|---|---|
| `address` | "{host} can’t be used here, because it leads to {server} itself or to a reserved network. Use the address your network storage has in your local network." For an address in `100.64.0.0/10` on a server in launchroom's private network: "This address belongs to a private network like Tailscale. Use the storage’s address in your local network, or mount the share on {server} first." |
| `public` | opens the confirmation of 1.7 |
| `unreachable` | "{server} didn’t find network storage at {host}, port {port}. Check the address and the port, and that NFS is turned on." |
| `denied` | "{host} refuses {server}. Allow {server ip} for this folder in the settings of your network storage." |
| `version` | "This network storage doesn’t offer NFS 4.1 or 4.2. Turn on NFS 4 in its settings." |
| `not_writable` | "{server} may read this folder but not write to it. Allow writing in the settings of your network storage." |
| `owner` | "launchroom can’t set file owners there. Turn off user mapping for {server} (often called no_root_squash or “no mapping”)." |
| `sync` | "This network storage didn’t confirm a write. It isn’t safe for service data." |

### 1.5 Another address, by hand

A storage with data can't be removed, so its host, port, folder and version can be changed. `ChangeStorageAddress`:

1. A `storage_setup` task `adopt` with the new values on one server first: it must find the same marker. Otherwise it is refused and nothing changed.
2. Refused while a move, copy, backup or restore uses the storage. Services on it are held (`HoldKind::StorageAddress`, a new `HoldSource`) until every server reports them gone, because port, folder and version can't differ between entries of one storage.
3. The new values go into the NodeState, the entries are replaced as above, the services start.
4. Way back: enter the old values. No file was touched.

If only the address behind a name changes, none of this is needed.

### 1.6 One file per server: folders and claims

**Problem today**: `Manager.write` reads the marker, adds a volume and writes it back. Two servers on one share can do that at the same time and lose an entry. A lost entry makes the volume `storage_mismatch` at its next start. This already concerns shares used by two servers in S1 and S2.

**Design**: on a storage with `sharing` other than `one_server`, a server with `storageClaims` never rewrites `.storage` after the setup. It writes only its own `launchroom/.server-<hash16(server id)>`:

```json
{"version":1,"storage":"sto_…","server":"srv_…",
 "volumes":[{"volume":"vol_…","name":"lr-v_…"}],
 "claims":[{"volume":"vol_…","name":"lr-v_…","mode":"exclusive","epoch":3,"takeoverFrom":"srv_…"}]}
```

- One writer per file. `known` volumes are the union of `.storage` and all server files. Names are never reused, so a stale entry does no harm: known without folder stays `folderGone`.
- The file is created when a server joins, so every server later opens an existing file and doesn't depend on a cached listing.
- The probe reads up to 64 server files and no longer counts them as `Others`. An unreadable or invalid one makes the storage `mismatch` for exclusive claims, not for running services.
- A server without the feature goes on writing `.storage`. That is why S6 and S7 require the feature on every server of the storage.

**Protocol**: `volumes[].claim {mode: exclusive|shared, epoch: 1…2^31, takeoverFrom?: server id, database?: bool}`, `lr:"feature=storageClaims"`, only with `storage`. The dashboard sends it for every volume on a storage that counts as shared. `takeoverFrom` names the server a person confirmed as off. `database` marks a managed database's data. Both are invalid with `shared`, and `takeoverFrom` can't be the receiving server.

New top-level `goneServers[]` (server ids, ≤ 256, same feature): servers of this team that were removed or replaced and had a claim on a storage this server uses. Their claims don't count, for starts and for the tasks in 4.3. Without it, the file of a dead server would block a deletion or a restore forever. It is not a field of `StorageSpec`, which has to stay comparable.

**Before a start** (in `Ready`, under `lock`):

1. Write the own claim, unless it is there with this epoch and mode.
2. Look again and read all files.
3. Decide against every other server's claim on this name:

| Mine | Other claim | Result |
|---|---|---|
| shared | shared | start |
| exclusive or shared | any with a **higher** epoch | refuse `storage_claimed`, remove the own claim |
| exclusive with `takeoverFrom` | lower epoch, of exactly that server | start; for a `database` after the wait in 3.8 |
| any other pair | | refuse `storage_claimed`, remove the own claim unless own containers still run |

New `WorkloadFailureCode` `storage_claimed`, phase `pending` like `storage_missing`: "Waiting: {server} still uses this data." It resolves by itself when the other claim goes.

**Release**: no container of this server refers to the volume (`VolumeUsers`, stopped ones count) and the volume isn't declared any more: remove the claim. If the share is away, retry. Reported in the new `StorageStatus.claims[] {name, server, mode, epoch}` (≤ 1024), so the dashboard can wait for it.

**Upgrade**: for a workload already running, the watch tick writes the claim. If another server holds one, nothing is stopped; the dashboard shows the conflict alert. The only claim that ever stops a container is the one in 3.8.

**What it is not**: no lock and no lease. Nothing expires, because a clock can't tell a dead server from a disconnected one. It is the second check behind the dashboard's placement, and the only one that works for a server that starts from its saved state while the dashboard is unreachable.

### 1.7 Dashboard

**Data**: `storages` gains `host` (string 253), `port` (integer), `export_path` (string 255), `nfs_version` (string 3), `checks` (json), `public_confirmed_at`, `public_confirmed_by`, all null. Unique on (`team_id`, `host`, `port`, `export_path`) where not removed. The marker, not this index, finds the same share under two names. `storage_servers` gains `kind` (string 16), `address` (string 45), `address_since`, `problem` (string 32) and `claims` (json). The address is per server, because a name can give each server another one. `volumes` gains `claim_epoch` (integer, 1) and `claim_takeover_at`, `claim_takeover_by`, `claim_takeover_from` (null).

The kind is per server: one share can be mounted by the host on one server and by launchroom on another. `DeclaredStorages::spec` takes it from `storage_servers.kind`. The marker says it is the same storage, so `AddStorage::join` connects them. `storages.kind` stays the kind it was created with.

`StorageStatus` and its transitions don't change: `setting_up` to `ready` or `failed`, and so on.

**Actions**: `AddNetworkStorage` (creates the row, starts the task, reuses `FinishStorageSetup`, `RetryStorageSetup`); `marker_exists` with this installation's id offers Join or Adopt. Adding a second server is `AddStorage::join` with an `adopt` task there. `ChangeStorageAddress`. Audit: `storage.network_added`, `storage.address_changed`, `storage.public_confirmed` (host, address, server, whether the firewall was on).

**Public address**: warn, don't block. The setup without `allowPublic` ends with `public` before anything is mounted. The dialog: "{address} is a public address. NFS as launchroom uses it has no password and no encryption: anyone between {server} and the storage can read and change the data. The storage only checks which address a request comes from, and every app on {server} uses the same one. launchroom’s firewall keeps apps away from it. If you use it anyway, allow only {server ip} on the storage." With the firewall off, the sentence about it is: "The firewall on {server} is off, so every app there can reach your files." Button: "Use this storage". The confirmation belongs to the storage. A second server or a later change to another public address asks nothing new; a private one that becomes public does.

**Plan** (`StoragePlanner`): existing `NetworkDatabase` is the warning for databases, never a refusal: "Databases on network storage are slower, and they stop working while the network is away. An attached disk is the better place." New warnings `no_lock` for databases ("This network storage doesn’t support file locks, which databases use to protect their data.") and `firewall_off`. `Unsuitable` for a Bucket when `checks.xattr` is false or the version is 4.1: "Buckets need NFS 4.2 with extended attributes, and this network storage doesn’t offer them."

**Screens**
- *Storage, Add storage*: first choice "Disk on a server" or "Network storage". Network storage asks for name, server, address ("192.168.1.20 or nas.example.com") and folder, with "Port" (2049) and "Version" (4.2) under more options. Below it, what to allow on the storage device: the server's address and no user mapping. One button, "Connect". While it runs: "Checking the connection", "Checking the folder", "Setting up". A refusal stays next to the field it belongs to, and the values stay.
- Under the form: "Using Windows shares (SMB)? Mount the share on the server first, then it shows up here."
- *One storage*: address and folder, the servers that use it, each with its state and, for a name, the address it uses now, "Connect another server", "Change address".

### 1.8 SMB: not in this version

- It needs a user name and password. Docker keeps mount options readable in its volume list and on disk, which breaks the rule that secrets are never stored in the open. A credentials file would need a host path mount and thus a further right.
- Every file gets one fixed owner, so databases fail and app images that switch users can't write.
- A share the server mounted, SMB included, keeps working as kind `mount`, with the existing warnings.

## 2. S5: large copies between servers

### 2.1 Today

An export goes completely onto the dashboard's disk (`TransferStore`), then `transfer.Fetch` stores it completely in launchroomd's data folder on the target before the import. The limits are 100 GiB (`launchroom.transfers.max_bytes`) and 6 hours. `StoreTransferChunk` rewrites a growing JSON list per chunk.

### 2.2 The way

The dashboard passes the data on in a window. Only chunks the target hasn't confirmed are stored, encrypted as today. There is no direct connection between servers: it would need a new open port and trust between servers.

- Only for `volume_export` and `volume_import` in a server move, `MoveItemKind::Files`. Dumps, uploads and downloads stay as they are.
- Used when both servers announce `streamTransfer`, for every file copy of a move, not only for large ones. One path is easier to trust than a threshold.
- Chunks of 8 MiB, window 64 chunks (512 MiB), config `launchroom.transfers.stream_window`.

### 2.3 Protocol

| Type | Change |
|---|---|
| `TransferTarget` (export) | `stream: bool`. The archive is then an uncompressed tar |
| `VolumeImportSpec` | `stream: TransferStreamRef {id, chunkBytes, expectBytes}`; exactly one of `file`, `foreignVolume`, `stream`; requires `replace: true` |
| export result | adds `files`, `contentBytes` next to `sizeBytes`, `chunks`, `sha256` |
| import result | adds `sizeBytes`, `chunks`, `sha256`, `files`, `contentBytes` as received and written, and `verified`: true only after every written file was flushed, dropped from the cache, read back from the target's disk and compared with what arrived |
| `streamRefusal` (both results) | `source_in_use`, `no_space`, `stream_differs` (damage on the way, or a second attempt that read something else), `target_differs` (a file read back from the target's disk isn't what arrived) |

Endpoints under `/daemon/v1/transfers/{id}`, signed as today:

| Call | By | Answers |
|---|---|---|
| `PUT chunks/{n}` | source | 204; 429 with `Retry-After` when the window is full; 409 `{next}` when n isn't the next one; 204 again for the same n with the same digest; 422 for another digest |
| `GET chunks/{n}` | target | signed bytes; 425 with `Retry-After` when not there yet |
| `POST ack {next, attempt}` | target | 204; chunks below `next` are deleted |
| `GET stream` | both | signed `{state: open/complete/failed, next, acked, chunks?, sizeBytes?, sha256?}` |

The target reads `complete` with the totals only after the source's task succeeded. End of data is never guessed from silence. A `401`, `403`, `404` or `410` ends the task; 5xx and connection errors are retried for 30 minutes, longer than an update of the dashboard takes.

### 2.4 Dashboard

- `data_transfers` (the model `DaemonTransfers` reads) gains `mode` (`staged`, `stream`), `next_chunk`, `acked_chunk`, `target_attempt`. A table `transfer_chunk_digests` (`transfer_id`, `n`, `sha256`; primary key both) replaces the JSON list for streams, inserts only.
- `DaemonTransfers::readable` and `writable`: for a stream both are open at once, each only for the server and leased task it belongs to.
- Order: create the import, wait until it is leased, then the export. An import waits at most 15 minutes for the first chunk.
- Task limit for a stream: 24 hours. 1 TiB stays the largest copy.
- `MovePlanner`: the check on the dashboard's disk asks for window plus margin instead of the data's size. The target check is data size plus `Reserve`, on the storage the data goes to. No longer counted: a second copy on the target's own disk.
- `SweepTransfers` deletes a stream's chunks when its move item is settled or rolled back.

### 2.5 Data safety

Existing order of `AdvanceServerMoves`: stopping, exporting, cutover, preparing, importing, starting. For a stream the item goes stopping, **preparing**, **exporting and importing together**, starting. New transitions: `stopping` to `preparing`, and from there the existing `importing`. `exporting` isn't used.

| Question | Answer |
|---|---|
| Who may write | nobody on the source: the service and everything that mounts its data is held (`MoveHolds`) and reported gone (`Holds::released`) before the export task exists. On the target only the import helper |
| Where is it declared | on both servers. `MoveHolds` gets `sourceVolumes($serverId)` next to `preparedVolumes`, since `volumes.server_id` already names the target |
| Is the source still | `ExportVolume` checks that no container uses the volume, at start and again at the end. Otherwise the task fails with `source_in_use` |
| What proves the copy | both tasks succeeded, the import has `verified: true`, and size, chunks, digest, files and content bytes are equal in both results. The dashboard compares, `AdvanceServerMoves` starts nothing before. Docker reports a cut stream as an error, because the tar's end is missing |
| Did it reach the disk | the import reads every written file back with the code of `volume_copy` (`contract.md` 5.2) and reports `verified`. Without it the copy never counts. The archive's sha256 covers the way, not the disk |
| What it doesn't prove | that the disk keeps the data afterwards. So the source copy stays until the user finishes the move (`RetireMovedServer`), as today |
| Way back | existing `rolling_back`: `server_id` returns to the source, whose copy was never touched. The target's half copy becomes a deletion |

**Crashes**

| What | Then |
|---|---|
| Source launchroomd restarts | exports have two attempts today; attempt 2 reads the stopped volume from the start and hashes. Chunks below `next` aren't sent, but each digest must equal the stored one (422 otherwise). Same order each time, since Docker walks folders sorted. A difference fails the attempt, and the stream starts over |
| Target launchroomd restarts | Docker's extraction can't be continued. Attempt 2 raises `target_attempt`: the dashboard deletes the stream's chunks, sets `next` to 0 and cancels the export, then creates a new one. The import empties the volume first (`replace`) |
| Dashboard restarts | chunks and numbers are stored before the answer; both sides retry |
| Target disk full | import fails with `no_space`, item rolls back |
| One side is gone for 30 minutes | both tasks fail, item rolls back |

Three attempts in all, then the item rolls back and is `failed` with the existing Try again.

### 2.6 Databases (B3)

`MovePlanner::kindOf` stays `dump` when the dump fits the dashboard's and the target's disk under the old limits. Otherwise a Postgres, MySQL, MariaDB or MongoDB service becomes `files`, if both servers have the same `ServerPlatform` and the target runs the same image digest. The start on the target is the normal health check, and the engine's recovery runs on a complete copy of a stopped folder.

Refusal: "{service} is too large to pass through the dashboard as a dump ({size}, {free} free), and {source} and {target} have different processors, so its files can’t be copied. Free up space on the dashboard’s server, or restore a backup on {target}."

### 2.7 Extended attributes

A Bucket keeps content type and own metadata in `user.` attributes. A test confirmed that Docker's archive drops them. The server-side builder is adding them to backups, exports and moves through the data helper (`read-attributes`, `write-attributes`, `backup/attributes.go`): the export lists them first and puts them into the tar as PAX records `SCHILY.xattr.user.…`, the import collects them and sets them once the files are there. S5 builds on that:

- **Source**: `ExportVolume` with `stream` writes the same tar, uncompressed. The list is read again on a second attempt. It comes in the archive's order, so the bytes are the same and the digests still match. If a list differs, the digest check fails and the stream starts over.
- **Target**: `attributeCollector` works on the stream as it does on a file. The list is kept on launchroomd's disk, compressed, at most 2 GiB; the target check adds it for Buckets (1 % of the data, at least 100 MB).
- **Order**: extract, remove the import helper, `WriteAttributes`, then the task succeeds. A crash in between repeats the import from the start.
- **Proof**: both results carry `fileDetails`. For a **Bucket** the copy counts only when neither side reports `missing` or `skipped`. Otherwise the item rolls back with "Some files’ details, such as their content types, couldn’t be copied." For other services this stays a line in the log.
- A Bucket uses the stream only when both servers have this change. Until then it keeps the staged way and its limits. The feature flag is the one the builder of that change adds; `streamTransfer` is announced only together with it.
- The target storage must hold attributes (`checks.xattr`), which the plan already refuses otherwise.

### 2.8 Screens

The move plan shows per service size, time and downtime, computed from `BYTES_PER_SECOND`: "About 3 hours. It is stopped during the copy." During the copy: "Copying 41 of 180 GB". No new page.

## 3. S6: bring a disk along

### 3.1 Model

Reuse `ServerMove`, `ServerMoveItem`, `MoveHolds` and `AdvanceServerMoves`.

- `server_moves.scope`: `server` (today), `storage`, `service`. `MovingServers::targets` (which drains the source and redirects allow-lists), the edge role and `RetireMovedServer` only look at `server`. Scopes `storage` and `service` go from `running` straight to `completed`: new `ServerMoveStatus` transition.
- `server_moves` gains `storage_id`, `released_at`, `found_at`, `takeover_confirmed_at`, `takeover_confirmed_by`.
- `MoveItemKind::InPlace`: the data stays where it is.
- In a move of a whole server, a disk can be ticked "Bring along". Its services become `InPlace` items, the rest is copied. Needs the same steps.

Items of kind `InPlace`:

| From | To | When |
|---|---|---|
| `pending` | `building`, `backing_up`, `stopping` | as today; a backup first is offered and preselected |
| `stopping` | `preparing` | every container gone on the source |
| `preparing` | `starting` | the disk is found, taken over and switched (3.2), or the claim is released (3.4) |
| `starting` | `done` | healthy on the target |
| `preparing`, `starting` | `rolling_back` | cancel or failure (3.3) |

### 3.2 A disk, planned

1. **Check** (`MovePlanner`): the refusals of 3.5.
2. **Stop**: all items are held together. `Holds::released`.
3. **Release**: the storage leaves the source's NodeState, `DetachStorage`'s way with `in_use = true` until the report. The volumes leave too. They are **never** put in `deleteVolumes`. `released_at` is set when a report with this NodeState version or newer doesn't name the storage any more, and `found[]` shows the disk without the block `in_use` or not at all. A server that can't say counts as still using it. The source's probe no longer mounts it. Docker's volume entries on the source stay and hold no data; `leave` also removes `lr-v_…` entries that have the label of an undeclared storage and no container.
4. **Wait**: "Detach {storage} from {source} at your provider and attach it to {target}." No time limit. launchroom doesn't call providers.
5. **Find**: `FoundDisks::marked` on the target sees this storage's marker and an open move to this server. The source must report without the disk, or be offline with the confirmation (3.4).
6. **Take over**: `storage_setup` on the target, action `take_over`, `expect` as for `adopt`. Mounts, checks the marker, writes it with `server: <target>`. Result: the marker with its volumes.
7. **Compare**: every volume, retirement and old copy the dashboard has on this storage must be in the marker with the same id and name. Something missing: stop with "These services’ data isn’t on the disk: {names}." and start nothing.
8. **Switch**, one transaction: `storages.owner_server_id`; `storage_servers` row of the source deleted, of the target created; `server_id` of `volumes`, `volume_copies`, `volume_retirements` on this storage; placements of the source deleted. Names and `storage_id` stay.
9. **Start** on the target. `EnsureVolume` finds the volume in the marker with its folder and only creates Docker's entry. `Placer` is pinned through `server_id`.

**Marker field** `server`, `lr:"feature=storageClaims"`: written by `take_over`, and by `create` and `format` from now on for kind `disk`. When it is set and names another server, `judgeMarker` says `mismatch`, so a server that comes back with its saved state doesn't start on this disk through launchroomd. Docker's own restart of a container (kind `disk` has restart policies) doesn't ask launchroomd. An older launchroomd reads the marker but ignores the new field (`ReadMarker` doesn't refuse unknown fields), so on an old source only the missing disk protects. The planned way therefore requires the feature on both servers, the take-over of a dead server's disk only on the new one. For a disk mounted by two servers at once this isn't reliable, since each has its own cache; the conflict alert stays the answer there.

**Data safety**

| Question | Answer |
|---|---|
| Who may write | the source until step 3, nobody until step 6, then the target |
| Proof it is complete | nothing is copied. Same storage id, installation and filesystem UUID, and the compared volume list |
| Way back | 3.3; also the backup from before |

### 3.3 Crashes and cancelling

| When | Then |
|---|---|
| Cancelled before step 5 | the storage goes back into the source's NodeState. Disk still there: services start. Disk already gone: they wait with `storage_missing` and start when it is back |
| Disk never appears | the move stays open with the instruction. Backups of these services are paused and shown as such |
| Step 6 fails or its result is lost | the repeated task finds `server: <target>` and succeeds. Until step 8 the dashboard still names the source |
| Dashboard dies in step 8 | transaction, runs again |
| A service doesn't start on the target | item `failed` with Try again. The others run. Going back means carrying the disk back, a new move in the other direction, and the page says so |
| Cancelled between 6 and 8 | `take_over` on the source once the disk is back there |
| Disk goes to a third server | "This is {storage}, on its way from {source} to {target}." with "Use it here instead", which changes the move's target |

### 3.4 The server is dead, and storage two servers see

**Disk of a dead server**: on the new server the found disk gets `FoundDiskAction::TakeOver` instead of "Only one server can use it".
- Owner online and reports the disk gone (`StorageConflicts::goneFromOwner`): offered directly.
- Owner offline: only after ticking "The disk is detached from {source}, or {source} is turned off". Audit `storage.takeover_confirmed`. Text above it: "If {source} is still running with this disk, both servers write to it and the data is destroyed."
- Owner online and still has it: refused with the existing conflict alert.
- Then steps 6 to 9. Several services at once, only those on this disk.

**Replace server**: `ServerReplacementPlan` gives each service on an extra disk the choice "Bring the disk along" or "Restore the last backup". `ReplaceServer` must no longer set `server_id` for volumes on a disk that isn't there: those with "Bring" follow in the take-over, those with "Restore" get a new name on a storage of the new server and `storage_id` accordingly.

**A service on a storage both servers see** (scope `service`): "Move to another server" on the service.
1. Hold, wait until all containers are gone.
2. Wait until `claims[]` no longer names the source. The volume isn't declared there any more, so launchroomd releases it.
3. Transaction: `server_id` to the target, `claim_epoch` + 1. Start.
4. Source offline: after the confirmation "{source} is turned off", with `claim_takeover_at` and `claim_takeover_from` set and thus `takeoverFrom`. The dialog keeps its warning: "If {source} is still running, both servers write to the same files and the data is destroyed. launchroom can only stop {service} there once {source} reaches the dashboard or the storage again." It stays set until the source has released its claim or is in `goneServers`.
5. Way back: the same move in the other direction, no copy.

A source that comes back sees a higher epoch and starts nothing. A database container that never stopped there is stopped as in 3.8.

### 3.5 Refused

| Case | Text |
|---|---|
| Target can't do it | "Update launchroom on {target} first." |
| Database, other CPU type | "{service} was created on {arch}. Its files don’t work on {target} ({arch}). Move it with a copy instead." |
| App built for another CPU type | not refused: the existing `needsRebuild` |
| Service has other data on the source | "{service} also keeps data on {other storage}. Move that data to {storage} first, or move {service} with a copy." |
| Open move, copy, backup, restore, import, or requested deletion | "Something is still running on {storage}: {what}." |
| Filesystem the target doesn't support, target has 32 storages, no Docker 26 | existing `StorageUnavailable` and block texts |
| Not enough memory on the target | the existing plan result, before anything stops |
| Bucket with a standby on the target | "{service} already keeps its standby copy on {target}. Turn off the standby first." |

### 3.6 "This is a copy"

A provider snapshot has the same marker and the same filesystem UUID. When the owner still has its disk, the found one offers "Use as a separate storage": action `fork`, with `expect` the old marker and a new `storage.id`.
- It writes a marker with the new id, `server`, and an **empty** volume list. The folders stay as files nobody uses, listed with size and "Delete" (existing `folders` without `volume`).
- Requires that the owner currently reports its disk as `ready`. Otherwise it might be the original, and only "Take over" is offered.
- Same UUID twice on one server: Docker mounts by UUID and can't tell them apart. launchroomd sees two disks with one UUID, reports both blocked with the new `StorageBlock` `duplicate`, and the declared storage gets state `mismatch`: no new starts, nothing stopped. Text: "Two disks on {server} are copies of each other. Detach one of them."

### 3.7 Screens

- *One storage*, action "Move to another server": choose the server, list of services with what happens to each, "Everything on this disk moves together", backup first (on). Confirm by typing the storage's name.
- While it runs, one panel with the steps Stop, Detach, Attach, Start. In the middle: "{storage} is safe to detach." and the instruction, then "Waiting for {storage} on {target}". Cancel is there until the disk is taken over.
- *Service settings*: "Move to another server", shown when its storage is available on another server too.
- *Found disk*: "This is {storage} from {source}, with {n} services", with "Take over" or "Use as a separate storage".

### 3.8 Stopping a database that was taken over

The one exception to "a running service is never stopped because of its storage", approved for databases only. Case: a person confirmed that the old server is off and moved a database on **shared** storage to another server. The old server comes back and its container still runs.

**Two ways to learn it.** Each is enough alone.

*Way 1, from the dashboard.* The old server fetches a NodeState. Today it already stops the workload because it is no longer declared, but politely, and a database told to stop writes to its files once more. New, `lr:"feature=storageClaims"`: `takenOver[] {volume, name, storage, epoch, by}` (≤ 256). The dashboard sends an entry for a managed database after a confirmed takeover, until the old server reports no container on that name. All must hold:
1. The NodeState is signed, bound to this server and newer than the last one (existing checks).
2. It doesn't declare this volume. A document with both is invalid as a whole.
3. `by` is another server, and `epoch` is higher than the epoch this server last had for the volume (kept in its data folder).
4. The container has this server's labels and mounts exactly this name on this storage.

*Way 2, from the storage*, when the dashboard can't be reached. launchroomd reads the other servers' files every 60 s while a database runs on a shared storage. All must hold:
1. In its last signed NodeState this server has the volume with `mode: exclusive`, `database: true` and epoch *e*, on a storage that counts as shared.
2. The probe is fresh and the storage `ready`: the right marker, the right installation.
3. Another server's file parses strictly, names this storage, and its file name matches the `server` inside.
4. Its claim has the same volume **and** the same name, `mode: exclusive`, an epoch higher than *e*, and `takeoverFrom` is **this** server.
5. That server isn't in `goneServers`.
6. A second probe at least 5 s later says exactly the same.
7. The container has this server's labels and mounts exactly this name.

**Why it can't fire by mistake**

| Situation | Result |
|---|---|
| File unreadable, cut off, empty, missing, other version | nothing is stopped |
| Old cached copy of a file | shows a lower or no epoch, nothing is stopped; seen a check later |
| Higher epoch without `takeoverFrom` this server (planned move, a move back, use by several servers) | nothing is stopped |
| Leftover claim from an earlier takeover, service moved back since | its epoch is lower than *e* |
| Restored older dashboard | sends lower epochs. The server with the higher claim keeps running, the other one refuses to start |
| Storage away, wrong or read-only | nothing is stopped by way 2 |
| Someone else can write to the share and forges a file | could stop the database. Whoever can write there can already delete its data |

**Stopping.** `RemoveContainer`, which kills without a goodbye, so the database writes no last checkpoint into files another server uses. launchroomd reads the last log lines first (`tailRun`), writes the event to its data folder before the kill, and cancels tasks on this volume. The same goes for launchroomd's own helper containers on it. The Docker entry and all files stay. The own claim is removed only once the container is gone. It isn't started again: 1.6 refuses, phase `pending`, `storage_claimed`. A kill that doesn't end is tried again every pass and reported as still running.

**The new server gives it time.** With `takeoverFrom` and `database`, it writes its claim, then waits 150 s before the first start, or until the old server's claim is gone. An old server that is still there and sees the storage stops in that time. The page shows "Waiting to make sure {source} has stopped". A server in `goneServers` isn't waited for.

**What it can't do.** It works only once the old server reaches the dashboard or the storage. Writes its kernel held back while the storage was away can arrive the moment the storage is back, before launchroomd acts. So the confirmation keeps its warning, and a backup is offered before.

**Everything else stays as it was**

| Case | Running container |
|---|---|
| Taken-over managed database on shared storage, as above | stopped |
| Same case, any other service | way 2 does nothing. Way 1: leaves the desired state and is stopped normally, as every moved service today |
| One-server disk seen by two servers | never stopped, alert, no new starts |
| Storage missing, wrong, read-only, address changed, unclear claims | never stopped |

**Alert and audit.** Event `stopped` with the new reason `taken_over` (volume, by, epoch, way, time), sent once the dashboard is reachable. Alert, critical: "{service} was still running on {source} after {target} took it over. launchroom stopped it there on {time}. Both may have written to its files, so check the data, or restore the backup from {backup time}." It stays until someone closes it. Audit `storage.taken_over_stopped`, actor {source}, with the confirming person's entry linked. If the old container is reported as still running: "{service} is running on two servers. Turn off {source} now."

## 4. S7: one volume on several servers

### 4.1 Rule

Off by default, per app volume. Possible only when:
- its storage counts as shared (`Storage::isShared`, an unknown share only after the user confirmed it);
- every server of the storage announces `storageClaims`;
- the volume belongs to an app. **Never** a database, and never a Bucket (several gateways on one folder are untested).

The check is in three places: the action that turns it on, `NodeStateContent` (leaves the workload out, fail closed), and launchroomd's NodeState validation: `claim.mode = shared` is refused on a volume that a workload with a managed engine or `buckets` mounts.

### 4.2 Data and placement

- `volumes.access`: `one_server` (default), `several_servers`. `volumes.server_id` is **null** for the second, so forgotten code fails visibly instead of using the wrong server.
- `Volume::isOn(Server)`: `server_id` matches, or `several_servers` and the storage is connected there. `Volume::taskServer()`: a server that has the storage `ready`, the one that runs the service first. Every use of `volumes.server_id` is replaced by one of them or stays with a reason. Known: `Placer` (request, plan's pinning update), `MountedVolumes::apart` and `pinnedServerId`, `NodeStateContent` (own volumes, shared volumes, `releaseVolumes`), `VolumeRetirements::retire`, `MovePlanner`, `ReplaceServer`, `EvacuateDeadServer`, backups, restores, exports, `DeclaredStorages::blocked`.
- `ServiceInstance::isStateful()` keeps its meaning "one replica, one server": false when the service is no database and all its volumes are `several_servers`. One `one_server` volume keeps it pinned.
- `Placer::request` gets the allowed servers: those with the storage `ready` and with the feature. None: "{storage} isn’t available on any server that has room for {service}."
- `stopsBeforeStart` doesn't change: a deploy still stops the old version first unless the user turned on overlap. With several replicas that means all of them.
- First start: only one server gets the workload until its report names the folder. So Docker's first copy of the image's files and `initOwner` happen once.
- D73 stays: other services of the environment may mount the volume, now from any server that has the storage.

### 4.3 launchroomd

`claim.mode = shared`, 1.6. Otherwise as for every volume.
- **One server dies**: the others go on. `EvacuateDeadServer` may start its replicas elsewhere without a question, because shared claims don't block each other.
- **The share dies**: all replicas hang or wait, 1.3.

Tasks that need the data at rest check two things: the dashboard waits for all servers (`Holds::released` already spans servers), and launchroomd refuses while another server's file has a claim on the name.

| Task | With several servers |
|---|---|
| Backup | on `taskServer()`, only `live`. Pausing works on one server only, so the setting is off with "Not possible while several servers use this data." |
| Restore, import with replace, copy to another storage | everything held on all servers, then `source_in_use` from launchroomd if a claim is left |
| `StorageMove` to a one-server disk | first turn off use by several servers |
| Deletion | the retirement gets `taskServer()`. `Manager.Delete` refuses while another server claims the name, outcome `refused`, tried again |

### 4.4 Turning it on and off

- **On** (`ShareVolumeAcrossServers`): deployment-neutral. Transaction: `access`, `server_id` null, `claim_epoch` + 1. The running server changes its claim from exclusive to shared in place. No restart, and no second server starts before its report shows `shared`: a second server that is early finds the exclusive claim and waits.
- **Off** (`KeepVolumeOnOneServer`): refused with more than one replica or with services on several servers: "Scale {service} to one instance first." Then `server_id` is the server it runs on, `claim_epoch` + 1, exclusive, once every other claim is gone (a dead server's after the confirmation of 3.4).
- Audit `volume.shared_across_servers`, `volume.kept_on_one_server`.

**Data safety**: launchroom can't make an app safe for this. Who may write: every instance, at any time. File locks across servers depend on the storage. The way back is a backup, so turning it on without backups shows a warning.

### 4.5 Screens and texts

*Volumes settings*, only for data on a shared storage: "Use on several servers". The dialog: "Instances of {service} on different servers read and write the same files at the same time. Uploads and generated files usually work. SQLite files and anything that expects to be the only writer get damaged." Below: "For uploads, a Bucket is the safer choice." Confirm: "Use on several servers".

| Refused | Text |
|---|---|
| Database | "A database’s files can only be used by one server at a time." |
| Bucket | "A Bucket serves all servers over the network already." |
| One-server disk | "{storage} is attached to one server. Move the data to network storage first." |
| Old server | "Update launchroom on {servers} first." |

## 5. Who builds what

Builder A owns `daemon/`, `protocol/`; Builder B owns `dashboard/`, `docs/`, `site/`. A commits the Go types, schema and fixtures of a step first; B builds against the fixtures. B runs the generators (`make gen-types`, `gen-openapi`) after A's `make gen-protocol`.

| Step | A | B |
|---|---|---|
| Claims (1.6) | `state/storage.go`, `state/nodestate.go`, `state/features.go`, `storage/{setup,volumes,watch,storage}.go`, new `storage/claims.go`, `storagetools/probe.go`, `guard/storage.go` | migration, `DeclaredStorages`, `VolumeSpec`, `RecordStorage`, `FeatureGate` |
| S3 | `storagevol/{volume,helper}.go`, new `storagevol/address.go` and `storage/network.go`, `storagetools/check.go`, `guard/storage.go`, `firewall/ruleset.go`, `docker/identity.go` | `AddNetworkStorage`, `ChangeStorageAddress`, `StoragePlanner`, `StorageWords`, `features/storage/add-storage.tsx`, `storage-detail.tsx` |
| S5 | `state/transfer.go`, new `transfer/stream.go`, `controlplane/transfer.go`, `backup/{export,importvolume}.go` | `TransferStore`, `DaemonTransfers`, `StoreTransferChunk`, `TransferChunkController`, `TransferTasks`, `MovePlanner`, `AdvanceServerMoves`, `MoveHolds` |
| S6 | `storage/{task,watch,storage}.go`, marker field, duplicate UUIDs | `ServerMove*`, `StartStorageServerMove`, `FoundDisks`, `StorageConflicts`, `ReplaceServer`, `ServerReplacementPlan`, move panel |
| 3.8 | new `storage/takeover.go`, `state/nodestate.go` (`takenOver`), `reconcile/{reconciler,lifecycle}.go` | `ServerMove*`, `NodeStateContent`, alert, audit, the warning |
| S7 | validation in `state/nodestate.go`, claims in `Delete`, `sourceFree`, restore and import | `volumes.access`, `Volume::isOn`, `taskServer`, `Placer`, `MountedVolumes`, `NodeStateContent`, dialog |

Shared fixtures (A writes, both test): NodeState with an `nfs` storage and claims of both modes; reports with `claims[]`; setup results per new refusal; markers with `server`; server file; stream documents and results; one invalid example per validation rule. A golden test keeps the NodeState of a server without these features byte for byte.

Docs B updates with each step: a new decision in `docs/README.md`, D73, 02 (one replica per volume), 03 §7 and §14, 05 §1.1 and the firewall, 09 §6.7 and R35, 14 §12 and §13, and the user docs for storage.

## 6. Tests

### 6.1 Spike before S3 is built

On a real NFS server (Linux kernel server, 4.1 and 4.2) in the dev setup, with Docker 26 and 29, through a small guard-like caller. Nothing of it was tried yet: `s0.md` used IPv4, port 2049 and 4.2.

| # | Try | If it doesn't work |
|---|---|---|
| 1 | IPv6: `addr=<v6>`, `proto=tcp6`, device `:<path>`, subpath mount, probe reads the marker | leave `proto` out for IPv6 and let the kernel choose; if that fails too, refuse IPv6 for now, names use only A records, and tell the owner |
| 2 | `port=` with another port, 4.1 and 4.2, also after the connection was lost | only port 2049; the field goes. Host-mounted shares cover the rest |
| 3 | `addr=` with a public address and a name's address, seen in the server's mount table as the literal | none needed, refuse on a difference |
| 4 | Remove and create an `lr-v_…` entry with another address while a stopped container refers to it, while none does, and while the old address is dead | replace it only after removing the container; if removal hangs on a dead address, write a **new** entry name for the storage's own entry and report the services as waiting |
| 5 | Both addresses of one NFS server mounted at the same time (IPv4 and IPv6). NFS 4.1 may treat them as one connection | use one family per server and storage: all entries wait until the old address has no user |
| 6 | Same export, two entries with different options: the kernel may share the first mount's options | all entries of a storage change together, services held as in 1.5 |
| 7 | A closed port, a silent address, a port that isn't NFS: how long Docker's API is blocked despite the check before | no mount without a successful NFS `NULL` call by launchroomd, a small fixed request |
| 8 | Stop, kill and remove a container while the share is gone: do other Docker calls go on | S3 stops here and goes back to the lead |
| 9 | Two servers, one share: how soon one sees the other's changed file, and that two reads 5 s apart are enough | longer waits in 3.8, or open the file directly by name |
| 10 | The firewall rule against a container that already had a connection open | end known connections (conntrack) when the rule is added |

### 6.2 Automatic

**Guard**: every option of shape 3 changed, added, removed or reordered is refused; every refused range at its first and last address, IPv4 inside IPv6, names, non-canonical forms, `tcp` with IPv6 and the reverse, port 0 and 65536; restart policy; `.server-` with another name, size or path; `check` with a capability more or another mount.

**launchroomd, unit**: claim table of 1.6 for every pair; two managers on one folder adding volumes at the same time, 1000 rounds, no entry lost; own claim written and lost answer; unreadable server file; release with a stopped container; names: several answers, changing order, one refused among good ones, no answer, a new address with another marker, private to public; every single condition of 3.8 missing, for both ways, stops nothing; take-over and fork repeated after each step; two disks with one UUID; stream: window full, repeated chunk, wrong digest, restart on each side at the start, middle and last chunk, a stream that ends without `complete`.

**Integration** (dind, fake servers, a real NFS server in a container; one Docker-heavy run at a time):
- Setup against a read-only export, `root_squash`, version 3 only, wrong address.
- NFS server stopped under a running service, during start, stop, backup and probe: other services keep deploying, `docker ps` answers.
- Postgres on NFS: write, kill the NFS server, bring it back, check the data.
- Two fake servers on one share: move there and back, forced take-over, the old server restarted **without** the dashboard starts nothing. An old server cut off from both, with Postgres running, then given back only the storage, then only the dashboard: the container is killed, other services there keep running.
- A name whose address changes under a running service and before a restart; a container that tries the share's port on IPv4 and IPv6.
- S5: 20 GB over a dashboard with 2 GB free; checksums of all files; kill each part once.
- S6: a loop device moved between fake servers; cancel at each step; a cloned disk.
- S7: three replicas on two servers; deploy, restore, deletion while the second server is offline.

**Dashboard** (Pest): policies for each action, transition tables, plan refusals with their texts, the switch transaction with a failure in the middle, nothing on `deleteVolumes` in S6 (an explicit test), queries of the pages, NodeState per feature combination.

**By hand before release**: a real NAS with NFS 4.1 and one with 4.2, a cloud disk moved between two servers, one copy above 100 GB.

## 7. Not proven

1. **Everything about databases on NFS**: `s0.md` tested neither a database, nor locks, nor a share lost under a running service.
2. Two launchroom servers on one share, and how fast one sees the other's file. The design assumes that a file opened again shows the last closed write (NFS guarantees that on open) and that files exist before the first claim.
3. How long stopping a container on a dead share blocks Docker for the others. If it blocks the whole engine, S3 needs another answer before release.
4. That Docker's archive export gives the same bytes twice for an unchanged volume. The digests catch a difference, but resuming would then never work.
5. That a large copy keeps all attributes of a Bucket with millions of files, and how long setting them takes (2.7).
6. Which providers let a user move a disk without a restart, and what they call it.
7. Everything in 6.1: IPv6, other ports, replacing an entry, and Docker 26 with `type=nfs` and a subpath.
8. That killing a database on a dead share works, and what the kernel still writes when the share is back (3.8).
