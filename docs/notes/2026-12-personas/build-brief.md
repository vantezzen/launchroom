# Build brief, wave 1

Read `AGENTS.md`, the docs of your area, [01-summary.md](01-summary.md) and your findings in [02-checked-findings.md](02-checked-findings.md) (facts, code locations, smallest fix). Findings come from reading code: confirm each before changing it, and say so if one is wrong.

## Shared working tree

Five workstreams edit this checkout at the same time.

- Stay inside your area. If you need a change in another area, message the lead, don't edit it. Re-read a file right before editing it.
- No git writes (no commit, stash, checkout, reset, add). Never revert changes you didn't make. `site/lib/seo/llms.ts` and `site/lib/seo/questions.ts` belong to someone else: don't touch them.
- Generated files: run `make gen-types` / `gen-protocol` when your source changes, never edit the output.
- Decision numbers are assigned: use only yours in `docs/README.md` (append one row).
- Migrations are additive. Never `migrate:fresh` on the dev database; run your own new migration there only once it is final.
- `CHANGELOG.md`: don't create it. Hand the lead your entries instead.

## Tests

- Write tests with the change. Run only what you touched, with your own `TEST_DB` and `ITEST` name.
- Five streams at once exhaust the machine's memory. Wrap every run of PHPStan, Pest, tsc or Go tests in the shared queue: `dev/bin/heavy-lock.sh <name> make check-dashboard ...`. Collect changes, then check once, instead of after every edit.
- No full suites; the lead runs them once at the end. Report real exit codes and output.
- Never restart Docker or OrbStack. Look at your change in the running dashboard (http://localhost:8000) at 1440, 1024 and 390 px wide when it has a visible part, in your own browser tab. If you need an account, create `<stream>@example.com` through the factory and delete it afterwards. Name test projects `e2e-<stream>-*` and delete them. Send nothing to outside services.

## Quality

- Design matters: follow `docs/design-system.md`, reuse existing patterns, put actions near the work, no tables of raw data.
- UI text: short, neutral, natural. No em dashes, no "·" separators, no "just/easy/simple/quick", no rhetorical questions, never "agent" or "daemon", lowercase launchroom, titles are nouns.
- Maintainable code: extend what exists, no parallel second mechanism, comments only for reasons.
- A change that contradicts a doc updates that doc in the same change. User docs in `site/content/docs` for your feature are yours, unless the texts stream has them.
- Security rules in `docs/09-security.md` are not negotiable. If a finding needs one relaxed, stop and ask the lead.

## Hand-off

What changed and why, files, findings that were wrong, tests with exit codes, what you could not test, leftovers, changelog entries.
