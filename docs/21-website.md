# 21: Public website and user docs

`launchroom.vantezzen.io` is the public face of launchroom: a landing page, feature pages and the **user docs**. It lives in `site/` (D52) and is a **plain Next.js app**: no Dockerfile, no custom server, no special `output`, so it deploys like any Next.js project on any Next.js host, including launchroom itself.

## 1. Two kinds of docs

| | User docs (`site/content/docs`) | Repo docs (`docs/`, this folder) |
|---|---|---|
| Reader | Developers and operators **using** launchroom | Contributors and agents **building** launchroom |
| Covers | Install, servers, projects, builds, databases, backups, observability, teams and security, API/CLI, troubleshooting, and the internals a user benefits from (what launchroomd does, the mesh, the security model) | Decisions, architecture, protocol, data model, conventions, roadmap |
| Never contains | Class/package/table names, decision IDs, phase names, links into `docs/` | Marketing copy |
| URL | `https://launchroom.vantezzen.io/docs/...` | GitHub only |

When a feature changes behaviour users see, update the user docs page in the same change as the repo doc. Facts in user docs must be checked against the code (installer flags, CLI commands, UI labels, defaults).

## 2. Stack

- **Next.js 16** (App Router, TypeScript strict) with **Tailwind 4**; **fumadocs** (`fumadocs-core` 16, `fumadocs-ui` as `@fumadocs/base-ui` 16, `fumadocs-mdx` 15) for the docs; MDX content in `site/content/docs` with `meta.json` files for the sidebar order.
- Standard scripts only: `dev`, `build`, `start`, `lint`, plus `check` (typecheck, ESLint, Prettier). `next.config.mjs` stays minimal: fumadocs' MDX plugin, the cache headers of §3 and `images.qualities` (screenshots use 85). Pages, the sitemap, robots, the OG image and `llms.txt`/per-page Markdown are prerendered at build time; the server renders only what isn't (404s, search, image optimization).
- Search is fumadocs' **server search route**: `/api/search?query=…` answers from an Orama index the server builds in memory; fumadocs-ui's default dialog calls it (no multi-megabyte index download in the browser).
- Look and feel: the dashboard's design tokens (`dashboard/resources/css/app.css`, [design-system](design-system.md)) are **copied** into `site/app/global.css` and fumadocs' `--color-fd-*` variables are mapped onto them. The site never imports from `dashboard/`. Geist via the `geist` package (self-hosted). Light and dark follow the system with a manual switch.
- Marketing pages (`site/app/(home)`): landing page and `/features/{deployments,servers,databases,storage,analytics,security}` (`/features/observability`, the old "Logs and metrics" page, redirects permanently to `/features/analytics` in `next.config.mjs`). Visuals are real screenshots (`<Screenshot>`, optionally cut to a `region` in CSS pixels of the captured page) or static recreations of dashboard components (`components/marketing/*`: mini canvas, deployment steps, server cards with the device art, disks, Buckets and a move between disks, promote diff, architecture diagram, what the edge keeps of a request, the "Action needed" rules). No live demo instance.
- The feature pages share one frame (`feature-page.tsx`) that differs from the landing page on purpose: the hero is left-aligned with a small label, and most capabilities are a `FeatureRow` (text beside the picture, or `wide` with the picture below). After the rows come a grid of short facts, questions, the other features and the install command. Pictures are screenshots, landing page pictures or `feature-visuals.tsx`. Titles and descriptions aim at one search topic (`lib/feature-metadata.ts`), and the questions are also FAQPage structured data. They name limits too (no database failover, no unique visitors, migrations aren't rolled back). Our storage is called launchroom Buckets and described as S3-compatible. S3 alone is Amazon's product name and isn't used as a generic term.
- The demo video slot (`components/marketing/demo-video.tsx`) renders nothing until `demoVideo` in `site/lib/shared.ts` or `NEXT_PUBLIC_LR_DEMO_VIDEO_URL` at build time names a video.
- The one minute overview on YouTube (`overviewVideo` in `site/lib/shared.ts`) opens in a dialog from the button under the hero. No floating video card: visitors read it as a popup, and it covered the page.
- The landing page tells one story (`story.tsx`): after the hero (canvas screenshot) and "Managed, on your own server" with three differences from Coolify (each one backed by the table on `/alternatives/coolify`), it follows acme-store, a made-up shop. Each `Chapter` is one moment: import from Heroku onto the canvas (`canvas-stage.tsx`), first push, pull request, growth (`scaling.tsx`, a picture with a scrubber that goes from one server to edge, app and build servers with block storage), failed release, traffic and attacks, broken server. The text talks about the project, never about an invented owner. A dark card then sets our own server apart from the example and leads to `/case-study`, an article in the changelog's layout. After it: where launchroom runs, setup, walkthrough, FAQ, install command. Motion plays once in view and never loops: things enter with `--lr-out`, move with `--lr-in-out`, only `transform`, `opacity` and `clip-path` are animated, and reduced motion or no JavaScript shows the end state (`global.css`). The hero's second line is set in the signal colour, the one use of colour for emphasis. Titles name the feature a visitor gets ("Automatic rollback"), not how it works. The numbers on `/case-study` are read from our Analytics page and carry their date. The shop's product pictures (`public/marketing/shop`) are our own renders.
- The walkthrough on YouTube (`tutorialVideo` in `site/lib/shared.ts`) sits on the landing page before the setup section and on the docs start page (`<TutorialVideo />` in MDX). `components/youtube-video.tsx` shows a self-hosted poster (`public/video/tutorial.jpg`) and loads the player from youtube-nocookie.com only on click, so a page view contacts no Google server.
- Changelog (`/changelog`, §9): MDX posts in `site/content/changelog`, an RSS feed at `/changelog/rss.xml`.
- SEO: per-page metadata and canonical URLs, a static Open Graph image (`app/og.png`, set in `app/layout.tsx`; a changelog post with an `image` uses that instead), `sitemap.xml`, `robots.txt`, favicons (`app/icon.svg`, `app/favicon.ico`, `app/apple-icon.png`), `llms.txt` / per-page Markdown from fumadocs.

## 3. Files the site serves from the repo

The site serves these repo files verbatim. Copies are **committed** in `site/public`, so a host that only has the `site/` folder (launchroom with root directory `site/` builds that folder alone) still serves them. `site/scripts/sync-public.mjs` runs as `predev`/`prebuild` and refreshes them from the repo files, which stay the source of truth; without the repo around it skips with a note. CI fails when the committed copies are stale.

| URL | Source | Used by |
|---|---|---|
| `/install` | `deploy/install/install.sh` | `curl -fsSL https://launchroom.vantezzen.io/install \| sudo sh`, the recovery kit |
| `/schema/launchroom.v1.json` | `dashboard/resources/schema/launchroom.v1.json` | `$schema` of `launchroom.json` (D45) |
| `/schema/v1/*.json` | `protocol/schema/v1/*.json` | `$id` of the protocol schemas; `vocabulary.json` (grammars, limits, features; no `$id`) is published with them |
| `/devices/manifest.json`, `/devices/<device>.webp` | `dashboard/public/images/devices/manifest.json` and `<device>@2x.webp` (`make device-art`) | the device art of the marketing pages |

Headers (`next.config.mjs`): `/install` is `text/plain; charset=utf-8` with `Cache-Control: public, max-age=0, must-revalidate`, so `curl … | sh` always gets the current script; `/schema/*` is cacheable for an hour and sends `Access-Control-Allow-Origin: *` for browser-based validators.

The installer itself verifies the signed release bundle it downloads, so serving the script from the site adds no trust beyond the HTTPS origin of the site.

## 4. Screenshots

Real dashboard screenshots live in `site/public/screenshots` as **one full-size source per theme** (`<id>-<light|dark>.webp`, lossless WebP from the original PNG capture, about 60–250 KB at 2×) with `site/lib/screenshots.json` (alt text, caption, the capture's `scale`, and per theme the intrinsic size and a 16 px blur placeholder). Captures are taken at **2× device pixels**: a 1440 CSS px viewport stored 2880 px wide, so they stay sharp on retina screens and in close-up cards; a `region` is given in CSS pixels and `<Screenshot>` widens `sizes` by how much a cut-out enlarges the image, so the browser picks a wide enough source. `node site/scripts/import-screenshots.mjs <dir>` imports PNGs plus a `manifest.json` (run inside the site's node container). The capture scripts live in the maintainer's local, git-ignored `dev/screenshots/` (a headless browser against the dev dashboard with seeded data); they are not part of the repository. Screenshots never come from a real instance. Everything goes through the built-in `next/image` optimizer, which resizes and re-encodes on request (WebP, default sizes, cached by the server); width and height keep the layout stable and the blur placeholder shows until the image loads. Device renders (`site/public/devices/<render>.webp`, copied from the dashboard's art, §3) are single 2× files too. Light/dark pairs switch with the theme by CSS only.

## 5. Dashboard links into the docs

Every "Learn more" in the dashboard points at the user docs through **one config value**: `launchroom.docs_url` (`LAUNCHROOM_DOCS_URL`, default `https://launchroom.vantezzen.io/docs`). PHP builds links with `App\Support\DocsUrl::to('servers/high-availability-ingress')`; the frontend gets the base as the `docsUrl` Inertia prop and builds links with `useDocsUrl()` (`components/settings/settings-card.tsx`). Pages are addressed by their docs path, so a renamed page needs a redirect or a dashboard change.

## 6. Analytics

The site counts visits with the owner's self-hosted umami (`a.vantezzen.io`). umami sets no cookies and stores no personal data, so there is no consent banner. The script is loaded in `app/layout.tsx` with `data-domains="launchroom.vantezzen.io"`, so local builds and previews send nothing. Page views, referrers and `utm_*` campaign parameters are recorded by the script; links from posts and campaigns should carry `utm_source` (and `utm_campaign`) to show up per channel.

Events (`lib/analytics.ts`, typed; server-rendered links use `eventAttributes()`, client components `track()`):

| Event | Data | Fired by |
|---|---|---|
| `install-copy` | `placement`: hero, closing, feature, changelog (§9), or a search page family (alternatives, migrate, deploy, self-host, calculator, questions; §8) | the install command's copy button (`CopyCommand`) |
| `docs-code-copy` | `kind`: install, server-join, cli, other; `page` | a docs code block's copy button (`DocsCopyTracker`; the code itself is never sent) |
| `cta-click` | `target` (install-guide, get-a-server, or a feature page path); `placement` | buttons and "more" links on the landing page, header and mobile menu |
| `github-click` | `placement` | links to the repository or the author |
| `outbound-click` | `target` (link label); `placement` | external footer links |
| `video-play` | `page` | the walkthrough video's play button |
| `feed-click` | `placement`: changelog | the RSS feed link on `/changelog` and below each post |
| `not-found` | `path` | the 404 page, so broken links show up |

The installer itself sends nothing anywhere; `curl …/install` downloads are not counted.

## 7. Development and deployment

- The make targets only wrap the npm scripts in a labelled `node` container (named volumes for `node_modules` and `.next`; CPU capped by `LR_TOOL_CPUS`): `make site-install`, `make site-dev` (`npm run dev` on http://127.0.0.1:`LR_DEV_SITE_PORT`, default 3200), `make site-build` (`npm run build`), `make site-preview` (`npm run build && npm run start` on the same port, in the background as `launchroom-dev-site-preview`), `make lint-site` (`npm run check`).
- Deploy like any Next.js app: root directory `site/`, build `npm run build`, start `npm run start`. On launchroom: add the repository and set the root directory to `site/`; launchroom's Next.js detection does the rest (Railpack plus the Next.js preset and deployment adapter, [04](04-build-and-deploy.md) §3, §12.1). Nothing in `site/` is launchroom-specific.

## 8. Search landing pages

Pages written for search and as landing pages for ads (D146). Each family is a data file in `site/lib/seo/` rendered by one template (`components/marketing/seo-page.tsx`, routes in `components/marketing/seo-routes.tsx`), with a hub page, breadcrumb and FAQ JSON-LD, sitemap entries and a "Guides" footer column.

| Family | Path | Data | Facts from |
|---|---|---|---|
| Comparisons | `/alternatives/<slug>` | `lib/seo/alternatives.ts` | the other product's own pages (dated), the user docs |
| Imports | `/migrate/<slug>` | `lib/seo/migrate.ts` | `content/docs/migrate`, [25](25-imports.md) |
| Frameworks | `/deploy/<slug>` | `lib/seo/deploy.ts` | `content/docs/builds/frameworks`, the build presets |
| Templates | `/self-host/<slug>` | `lib/seo/self-host.ts` | the template files in `dashboard/resources/templates` |
| Cost calculator | `/cost-calculator` | `lib/pricing.ts` | vendor price pages, read on the date in the file |
| Questions | `/questions` | `lib/seo/questions.ts` | the user docs and the pages above |

Rules:
- Only claims the docs or a dated source support. An importer that wasn't tested against a live account says so in its FAQ.
- Comparison pages name the other product (the one exception to the design system's "no competitor names", §10 there), compare features factually, never mention another project's security advisories or incidents, and always list where the other product is the better pick.
- When a preset, template or importer changes, update its page in the same change.
- Written for AI search as much as for search engines: every answer starts with the answer, and every page ends with two generated questions (`lib/seo/faq.ts`): one per family, such as "What are open-source alternatives to X?" or "How do I host X on my own server?", and "What is launchroom?", in the page and in its FAQ JSON-LD. The landing page carries `SoftwareApplication` and FAQ JSON-LD. `seoUpdated` in `lib/seo/index.ts` is the date shown on every page; change it when the facts are checked again.
- `/llms.txt` and `/llms-full.txt` start with the site part (`lib/seo/llms.ts`: overview, questions, every search page, in full in the long file) and continue with the docs.
- Every install button on these pages uses the family as its `placement` (§6), so umami shows which family converts. Ads link to these pages with `utm_source` and `utm_campaign`.

## 9. Changelog

`/changelog` lists posts about new features, newest first and grouped by month; `/changelog/<slug>` is one post with its date, topics, the previous and next post and the install command (`placement: changelog`). Posts are MDX files in the repo, no CMS. The collection is defined in `site/lib/changelog.ts` (`fumadocs-mdx/macro`, frontmatter validated with zod at build time); the feed (`/changelog/rss.xml`, RSS 2.0, prerendered) and the sitemap read the same list. The header, the mobile menu and the footer link to it, and both pages advertise the feed in their head.

### How to write a changelog post

1. Add `site/content/changelog/<slug>.mdx`. The file name is the URL: `managed-mariadb.mdx` becomes `/changelog/managed-mariadb`. Never rename a published post.
2. Frontmatter:

   ```yaml
   ---
   title: Managed MariaDB            # required, up to 90 characters
   date: 2026-12-06                  # required, YYYY-MM-DD: the day the feature was merged
   summary: One or two sentences.    # required, up to 300 characters; list, feed and meta description
   screenshot: add-database-mariadb  # lead image: an id from site/lib/screenshots.json
   tags: [Data]                      # optional: Deploy, Data, Security, Imports, Servers, Analytics, CLI
   # image: /images/changelog/x.webp # instead of screenshot, only when no dashboard capture fits; needs imageAlt
   author: vantezzen                 # optional
   ---
   ```

   A new tag goes into `changelogTags` in `site/lib/changelog.ts`. A typo in a date, tag, screenshot id or image path fails the build.
3. Images: every post gets a lead screenshot of the part of the dashboard it is about. It shows on the list (cut to 16:9 from the top, so put the important part at the top of the capture), in full above the post with its manifest caption, and as the post's Open Graph image (the light capture). Use `<Screenshot id="…" />` inline where it helps. Screenshots always show the real dashboard, never a mock: take them like the others (§4; light and dark, 2× for new captures) and import them with `scripts/import-screenshots.mjs` (`--scale=1` for 1× captures). The 2026-12 seed posts use cut-outs of earlier 1× dev captures (`dev/screenshots/changelog/crop.mjs`, local); MariaDB has only a light capture. Retake them at 2× with the next screenshot run. A file in `site/public/images/changelog/` (`image` + `imageAlt`) is only for posts without a dashboard view.
4. Components, on top of the docs' (`Callout`, `Steps`, `Tabs`, `Cards`, code blocks):
   - `<Comparison title="…" rows={[{ label: 'Peak memory', before: 463, after: 85, unit: 'MB' }]} caption="…" />`: before/after bars per metric, the change in words and as a number, a table for screen readers. Row options: `lowerIsBetter` (default true; set false for throughput), `compact` (36000 as 36K), `decimals` (default 1). Override `beforeLabel`/`afterLabel` for named versions.
   - `<Stat value="5.4×" label="less memory at peak" />`, several side by side in `<Stats>…</Stats>`.
   - `<YouTubeVideo id="…" title="…" poster="/video/….jpg" />` (self-hosted poster, loads YouTube on click) and `<TutorialVideo />`.
5. Content: what changed, what you do with it, and links into the user docs. Short paragraphs, "you", no em dashes, no puffery and no competitor comparisons (the import sources may be named). Every number comes from a measurement in the repo (hand-off notes, decision log, benchmarks), with what was measured and where in the caption; without a measurement, no chart.
6. Check with `make lint-site` and look at the post in `make site-dev`.
