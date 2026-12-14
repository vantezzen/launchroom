# Hand-off EX2: external service presets as files, detection in variables (D162)

Owner decisions on D159: presets become data files (a provider is one small file), and outside services hiding in variables are found and moved into nodes with one click, also in imports and new projects. A new decision, **D162** (D160 is BS, D161 MS), because it changes how presets exist and adds a flow; it extends D159 rather than replacing it. R60 extended. Nothing committed.

## What changed

- **Preset files**: `dashboard/resources/external-services/*.yaml` (44), format `launchroom.external-service/v1`, schema `dashboard/resources/schema/launchroom.external-service.v1.json`. `App\Support\External\ExternalCatalog` (static, parses, `lint()` = schema + rules: check URL fixed https without `{VAR}`, signals name real variables, patterns compile, no name claimed twice). Spec classes `ExternalPresetDefinition`, `ExternalVariableSpec`, `ExternalSmtpTemplate`, `ExternalCheckSpec`/`ExternalCheckOutcome`, `ExternalDetectSpec`, enum `ExternalPresetKind` (api, email, database, values).
- **`ExternalPreset` enum removed**; `ExternalSource.preset` is the id string, `->definition()` resolves it (stored JSON unchanged). `AddServiceData.preset` is `?string`; `assertUsable` refuses unknown ids. Note: MS had added `Meilisearch => null` to the old enum's `forEngine` while I worked; the enum is gone, `ExternalCatalog::forEngine` has a `default => null`.
- `ExternalPresetVariables` and `ExternalServiceCheck` are generic over definitions: email SMTP rows from templates (SES builtin kept), api presets inject key + aliases (Provider names) or `laravel` names; checks are builtin `ses`/`smtp` or one GET from the file. The nine D159 presets behave as before (their tests pass unchanged except enum → id; injected-name order for SES differs, not observable).
- **Detection**: `ExternalMatcher` (pure) + `ExternalMatch`. `Queries\External\ExternalSuggestions` (+ `ExternalSuggestion`): per app and lasting environment, grouped per provider, split per service on conflicting values, complete somewhere, not dismissed.
- **Move**: `Actions\External\MoveVariablesToExternalService` (node in all lasting envs, values where complete, check after commit, connection per app in the best-covering style, app rows → config reference rows, rows shared with non-moving envs keep their value, node placed right of the first app where it has a saved spot), `DismissExternalSuggestion` (`projects.settings.dismissedExternalSuggestions`, no migration), `ExternalSuggestionController`, routes `projects.external-suggestions.move|dismiss`, `ProjectPolicy::moveExternal` (manage projects + write variables), audit `service.external_from_variables` (names only). Canvas deferred prop `externalSuggestions`.
- **Imports**: `ImportPlanner::externalServices` uses the matcher (every complete match; Neon now gets the `neon` preset).
- **New project**: `RepositoryInspector` adds `InspectedAppData.externals` (matcher on `.env.example` names); `ImportAppData.externals` (kept preset ids); `ImportRepository` creates one node per preset, connects the apps, puts values filled on the page into it and creates reference rows on the app instead of literals.
- **Frontend**: Add sheet catalog by category with search and choice selects (`features/add-service/external-form.tsx`), settings hero uses `provider` and choice selects (`external-source.tsx`), `features/external/outside-services-banner.tsx` (banner + review sheet) on the canvas, `features/new-project/outside-services.tsx` on New project, 25 simple-icons marks in `components/logo.tsx` (Mollie, Groq, Axiom, WorkOS, Neon, Ably draw a monogram).
- Config file schema (`launchroom.v1.json`, dashboard + site copy): preset enum = catalog ids (a test keeps them equal). Generated types regenerated (`make gen-types`).

## Presets (verified by a research fork against provider docs)

Email: Postmark, Resend, SES, SendGrid, Mailgun, Brevo, SMTP. Payments: Stripe (Cashier names), Paddle, Lemon Squeezy, Mollie. AI: OpenAI, Anthropic, Gemini, Mistral, OpenRouter, Groq. Monitoring: Sentry, PostHog, Axiom, Better Stack. Auth: Clerk, Auth0, WorkOS. Databases: Neon, Supabase + Supabase API, Turso (api kind, libSQL), PlanetScale (MySQL) + PlanetScale Postgres, MongoDB Atlas, Upstash, generic Postgres/MySQL/MongoDB/Redis. Messaging: Twilio, Pusher, Ably, Slack webhook. CMS/search: Sanity, Contentful, Algolia. Keys and values.

Checks: Stripe `/v1/balance` (403 = restricted key, valid), Lemon Squeezy `/v1/users/me`, Mollie `/v2/methods`, OpenAI/Anthropic/Mistral/Groq model lists, Gemini `/v1beta/models`, OpenRouter `/api/v1/key`, Clerk `/v1/jwks`, WorkOS `/organizations?limit=1`, Postmark/Resend as before, SES builtin, SendGrid/Mailgun/Brevo/SMTP by SMTP login. Not checked: value-dependent hosts (Paddle, Auth0, Twilio, Pusher, Sanity, Contentful, Algolia), ingest/public keys (PostHog, Axiom, Better Stack), Sentry/Slack (save-time pattern only), Ably, Turso, databases.

Unverified from memory (worth a second look): SendGrid/Mailgun/Brevo SMTP hosts and Brevo key prefixes; Mailgun `MAILGUN_SECRET` alias (no `MAILGUN_ENDPOINT`); Lemon Squeezy Laravel names and the `/v1/users/me` path; Paddle Next.js starter names; `VITE_*` aliases for Clerk/Pusher; `SENTRY_AUTH_TOKEN`; next-axiom names; Contentful preview/env names; Gemini 400 for a bad key. Prefix collisions handled by "names decide": `sk_live_` (Stripe vs Clerk/WorkOS: only Stripe has the value pattern), `pk_`, `live_`/`test_` (Mollie has no value pattern), `.supabase.co`.

## Checks run

- Pest (TEST_DB `launchroom_test_ex2`, dropped): `tests/Unit/External` (catalog schema+rules over all files, rows/styles per preset, matcher table with true and false positives, collisions, names-only), `tests/Feature/External` (new `ExternalSuggestionsTest`: names only in props, split accounts, move per environment with references/config type/connections/audit, shared row keeps staging, viewer forbidden, dismiss, stale id), `ImportPlannerExternalTest`, `ImportRepositoryTest` (new case), Arch, Unit/Imports, Canvas, ConfigAsCode, Blueprints, Unit/Templates: green except below.
- Failures not from EX2: `RouteCoverageTest` (`POST dns/plan`, `dns/apply`, DNS, already in h-ex) and `CanvasQueryBudgetTest` (+1 query on canvas and panel). I removed my canvas prop and the budget still failed; my other changes add no queries (catalog is files), so it comes from a parallel workstream (BS or MS). Please confirm at integration.
- PHPStan, Pint, Rector on all changed PHP: green. tsc green; `vp check` on the changed TS/TSX green; `make lint-site` green. Policy matrix tests not run (new `ProjectPolicy::moveExternal` ability).
- Dev: one small e2e project `e2e-outside` (no deploy), screenshots looked at in `dev/screenshots/ex2-d162/` (banner and review sheet desk/dark/phone, Add catalog, search, Mailgun form with region select, canvas after moving SendGrid), project deleted through `DeleteProject`. The first move run showed new nodes could land on an existing unplaced node; the move now saves a spot next to the first app when it has one (apps with no saved spots still use the canvas's free-spot logic, as before). No Docker-heavy work; `make dev-status`: no optional parts running.

## Docs

README D162, 06 §3.9, 09 R60, 25 §4.7. Site: `projects/external-services.mdx` (detection section, provider table with checks), changelog draft `content/changelog/outside-services-in-variables.mdx` with a real screenshot `outside-services` (`public/screenshots`, `lib/screenshots.json`, imported with `scripts/import-screenshots.mjs`).

## Not built / follow-ups

- Suggestions are computed on each canvas load (deferred) by decrypting the apps' literal rows; fine for normal projects, maybe cache per environment revision if projects with hundreds of rows feel slow.
- Two URLs of one engine in one app become two suggestions (Prisma `DATABASE_URL` + `DIRECT_URL` at Neon's pooler and direct host): two nodes.
- The New project flow creates the node in production only (like the rest of that flow) and doesn't move values on the page for incomplete presets (they stay app variables, the node starts empty).
- D150 follow-up: branded databases (Neon, Upstash, …) should eventually be an "at a provider" backing of the Database kind; they stay external services for now.
- The public API/CLI have no endpoints for suggestions.
