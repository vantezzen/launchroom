# Carry-over for the integration pass

- CF: rate-limit counts show on the service's Web firewall page but not on the team Security page yet.
- CF: not verified: PHP/SvelteKit/Django apps end to end with the rewritten forwarding headers; what Cloudflare Workers send as their address.
- CF: `EnumContractTest` fails on DBU's `ImportSourceKind.workload` (check after DBU lands).
- Changelog: lead screenshots were cut from earlier 1x captures; retake at 2x in the next capture run (list in the backfill hand-off).
- Docs: the GitHub Action is referenced as `@v0.2.0` in site deploy-from-ci.mdx and preview-in-ci.mdx, but the latest release is v0.1.6: confirm whether the release process bumps it, or fix the tag.
- ST: not verified: install/update e2e with the new `lr-system-static` volume (Caddy is recreated once on update), a multi-edge static rollout, a static service in a protected preview. Workspace (monorepo) SPAs keep their container for now (`staticKept: workspace`).
- ST: TTFB edge vs container was within noise on the dev laptop; repeat `h-st.md`'s load script on a quiet machine for the changelog graph.
- ND: not verified on a real VPS + home box (enroll entry, move, HTTP-01 on the entry); Domains-section notice only in the gallery (no dev project with domains). sslip.io names made before a move keep the home IP.
