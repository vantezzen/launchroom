# S2b: disk suggestions and provider guides (2026-12-27)

## Open

- **Tried on a made-up server, not on server-2 or server-3.** Both belong to the owner's team, and a suggestion needs an online server, so they would have needed a faked status too. I made a team, user, server and storage of my own instead. Their values were never touched. The disk figures, the storage and its speed were set by hand; no real disk was involved.
- **Three audit entries stay** in the dev database (`project.created`, `service.created`, `environment.deployed`, team id 12). `audit_events` is append-only.
- **Add storage found no disk to offer**, because the made-up server reports none. The dialog was limited to that server; choosing a disk there was not tried.
- **Settings panel**: opening a database's Volumes settings takes up to 115 queries in the test, over the 88 the general budget test allows for an image service. A crowded disk adds 11, all from the disk warnings (D169), none from the suggestion.
- **Scrolling can't always help**: if the whole page fits on the screen, there is nothing to scroll, and what follows the suggestion moves down.
- **Cost**: each crowded disk still takes about 50 queries, each further storage 2 more. They now run after the page.
- **OVHcloud contradicts itself** about resizing: the FAQ says detach first, the Linux guide says unmount. The page says so and describes detaching.
- **Vultr** doesn't document whether attaching in the Console restarts the instance. The page says so.
- **Growing a filesystem** (`growpart`, `resize2fs`, `xfs_growfs`) comes from the manuals and the providers. Nobody ran it on a disk launchroom uses.
- The test that every guide link has a page is skipped in the test container, because `site/` isn't mounted there. I compared the names by hand and checked all links and headings with a script.

## Decisions to check

- Thresholds: 80 % full, a fifth of what is used, 30 days of growth, a quarter unused, 7 days. Reasons are at the constants in `CrowdedDisks` and `StorageSuggestions`.
- All growth of a disk counts as growth of the service. That is cautious: it can ask for a larger disk than needed.
- An untested disk isn't suggested for a database. The text says to test it first.
- The size to get leaves the new disk under 80 % full, so it isn't the next one with a suggestion.
- Only people who may move data (owner, admin) see suggestions. A dismissal counts for the whole team and removes the sentence from the alert.
- A dedicated server gets the general guide, also at Hetzner or OVHcloud.
- The guides are flat pages, `servers/storage-hetzner` and so on, so `storage.mdx` could stay where it is. They recommend the provider's manual option, so the disk arrives blank and launchroom formats and connects it. The drafts' commands for formatting, mounting and `/etc/fstab` are gone.

## Built

- Dashboard: `Queries/Storage/CrowdedDisks`, `Queries/Storage/StorageSuggestions`, `Support/Storage/SuggestionWords`, `Actions/Storage/DismissStorageSuggestion`, its controller, route, model and table, `HostingProvider::storageGuide()`. One sentence in the `disk_full` and `disk_filling` alerts.
- Interface: `features/storage/suggestion.tsx` on the Storage page, the server's Disk section and the service's Volumes settings. The move dialog takes a target and volumes to start with.
- Site: eight pages `servers/storage-*.mdx`, the sidebar, and in `storage.mdx` the links and "When a disk fills up".
- Docs: 07 (table), 08 §27, 14 §19.10. §19.6 "Not here yet" only named this step and is removed.
- Follow-up: deferred loading, `GET services/{serviceInstance}/storage-suggestion`, `components/patterns/keep-place.tsx`, the sentence about unused space, `StorageWords::aboutRange()` and `aboutRange()` in `features/storage/format.ts` (also the move dialog).
- Shared files with small edits: `StorageController`, `routes/storage.php`, `ServerPages`, `ServiceSettings`, `ServiceSettingsData`, `volumes-section.tsx`, `pages/storage/index.tsx`, `pages/servers/show.tsx`, `server-disk.tsx`, `move-dialog.tsx`, `storage-live.tsx`, `storage-states.tsx`, `storage.mdx`, `meta.json`. `make gen-types` ran.

## Seen

- **In the dev dashboard** with made-up figures (`real-*.png`, `real.py`): the suggestion on all three pages in light, dark and at 390 px. Move to fast-disk opens the dialog with fast-disk picked, also with a second storage (closed again, no move started). Add storage lists only the crowded server, though the team had two. The guide link has the Hetzner address and a new tab. Open Maintenance opens Maintenance. Dismiss removes it on all pages and after a reload; a little more data keeps it away, half of the free space gone brings it back.
- **Place kept**: with the answer held back and the pointer below, "In your servers" and "At a glance" moved by 0 px when the suggestion arrived.
- **Only in the gallery** (`suggestions-*.png`): cleaning up, a disk that is too slow, and the other states.
- **Only in tests**: the limits, the order, roles and other teams, the alert, the query counts, a measurement that is too old.
- **Site** in its dev container, light and at 390 px (`site-*.png`): Hetzner, AWS and `storage.mdx`. Long source links were cut off at 390 px; `site/app/global.css` now wraps links. No production build.

## Checked again on 2026-12-27

Hetzner (FAQ, creating a Volume), Azure (size in the portal, rescan), OVHcloud (resize guide, FAQ), Vultr (resize, attach), Lightsail (detach) and the manuals of `resize2fs` and `xfs_growfs`. For everything else the date is the drafts', 2026-12-26. Pages with a source read again name both dates.
