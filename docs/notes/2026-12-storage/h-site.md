# S8: storage on the website

## Open

- **Changelog date**: `site/content/changelog/storage.mdx` has 2026-12-27 as a placeholder. Set `date` at the release and remove the two OPEN comments. Entries carry no version, like the earlier ones.
- Next.js on the site was updated from 16.4.2 to 16.5.3 on 2026-12-27 (security fixes, owner decision), with `eslint-config-next`.
- The site says nothing about a provider being tested. The changelog says that the provider steps follow each provider's documentation.

## Built

- Feature page `/features/storage`, rewritten after the owner rejected the first version. It covers storage as a whole in five parts: hero, Buckets, disks and network storage, moving, what you need. Side features stay in the docs.
- `components/marketing/storage-visuals.tsx` has the compositions, made of device renders (`<Device render="disk">` for the hard drive) and rebuilt dashboard pieces. The Bucket and move moments use `Moment` from `moments.tsx`; their timelines are in `app/global.css` (`.lr-b-*`, `.lr-m-*`), off with reduced motion.
- Entry in `lib/features.ts` (header, mobile menu, footer, sitemap and "More of launchroom" read it), icon `disk`.
- Changelog entry `/changelog/storage`.
- The names and figures in the compositions match the demo data of the screenshots (`data-disk`, `nas`, `web-1`, `web-2`, `umami-db`). Change both together.
- **Logos**: `StorageServiceData`, `StorageStepServiceData` and `VolumeDoubtData` carry `logo` from `ServiceGlyph::forInstance`, like the canvas. Test in `StorageUseTest`.
- **`FeatureRow reverse`** gives the picture the wide column.

## Screenshots

Four, light and dark: `storage` and `storage-move` (changelog), `storage-topology` and `storage-topology-mobile` (feature page; phones get the phone layout). The eight others were deleted.

`dev/screenshots/storage-site/` (git-ignored) has the tooling. The servers, disks and figures are made up; the dashboard is the real one.

`all.sh` makes every picture in one run (about 15 minutes) and imports them: the four above, then `servers`, `server-topology`, `server-detail`, `scaling`, `private-network`, `public-entry-add`, `add-server` and `add-server-roles`. `all.sh keep` stops before the import, so you can look at `raw/` first. Then run `import.sh` and `demo.php` with `STEP=delete`.

- `STEP=servers` adds a third server, locations, a day of load and link measurements, and gives web-1 more free space so the server pages are healthy. The storage pictures come first and don't have that.
- `STEP=network` makes the demo user an installation owner, only for Settings, Network. That page lists servers of every team and the public address of the dev machine, so `shoot.py` keeps the demo team's servers and replaces the address in the page's data. It also turns on the shared certificate storage there and hides an error of the dev setup.
- `shoot.py` replaces the version (`0.0.0-dev` becomes `0.1.0-dev`), the address `http://localhost:8000` (becomes `https://launchroom.example.com`) and the time of the last report in the text before each picture.
- The import writes `site/lib/screenshots.json` at its end. Don't edit that file meanwhile.
- The audit rows of the demo team stay, since `audit_events` is append-only.
