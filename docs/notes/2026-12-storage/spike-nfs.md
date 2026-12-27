# Spike: NFS mounted by Docker (contract-2 §6.1)

2026-12-26. Kernel NFS server in one container, Docker 29.9.1 and 26.1.4 in two others, kernel 7.0.5 (arm64). Mount options `vers=4.2,hard,timeo=600,retrans=2,nosuid,nodev`, services on subpaths of one entry. "Silent" means that a firewall rule drops everything to port 2049.

**Result: S3 can be built.** A silent share doesn't block Docker for other services.

| # | Question | Result |
|---|---|---|
| 8 | Share goes silent | Listing, starting, restarting, logs, exec and creating volumes for other containers took as long as before (at most 1.7 s), on both engines, also while containers on the share were stopped, killed and removed |
| 8 | Containers on the share | A process waiting for the share can't be killed. `stop` fails after 19 s, `kill` and `rm -f` after 12 s, with "did not receive an exit event". A container that wasn't waiting stops normally |
| 8 | Start on the silent share | Only this start hangs, also when it needs a new mount. No answer within 60 s on 29. **`inspect` and `rm` of that container hang as well**, `ps -a` doesn't. On 26 one start succeeded, because the mount was still there |
| 8 | Share comes back | Everything stuck ends by itself: about 9 s later on 29, about 26 s later on 26. **Calls that had timed out for the caller are still carried out then**: a container was removed whose `rm -f` had been given up |
| 1 | IPv6 | Works, 4.1 and 4.2, with and without `proto=tcp6` |
| 2 | Other port | Works, 4.1 and 4.2. Not tried after a lost connection |
| 3 | Address in the mount table | The literal one, except in 5. A public address wasn't tried |
| 4 | Replace an entry | Refused while a stopped container refers to it, works after removing that container. Not tried with a dead old address |
| 5 | Two addresses of one server at the same time | The kernel joins them: an IPv6 entry mounted while the IPv4 one was in use shows `addr=<IPv4>`. So one address per NFS server at a time, and a comparison with the mount table fails otherwise |
| 6 | Same export, other options | Both entries keep their own (`hard`/`soft`, `timeo`, `noexec`) |
| 7 | Closed port | Refused after 0.2 s |
| 7 | A port that answers but isn't NFS | This start hangs for **180 s**. The check with an NFS `NULL` call before a mount is needed |
| 9 | Two servers, one share | A renamed file and one written in place were at most 1 s old for the other server, over 30 s of reading twice a second |
| 10 | Firewall rule and open connections | Not tried |

## What follows for launchroomd

- Every Docker call about a container on a network storage needs its own timeout, and one that hangs must not stop the reconcile or the report of the others. Lists come from `ps`, not from inspecting each container.
- A timed-out call isn't a failed one. Read the state again before doing something else, and never assume that a removal didn't happen.
- `NULL` call before every mount, not only at setup.
- One address per NFS server. A second storage on the same server uses the same address.
- After the share is back, allow at least 30 s before anything counts as stuck.
