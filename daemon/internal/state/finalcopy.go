package state

// ---- The final copy of an import (D145, docs/25 §6.5, docs/14 §12.3) ----
//
// Copy latest data replaces an imported database with what the old
// platform holds now, while the launchroom apps that use it are held. Three
// typed pieces make that window shorter and visible:
//
//   - DbImportSpec.parallel: a large Postgres source (url or same_host) is
//     dumped in the directory format with several jobs into a staging
//     volume and restored with several jobs, instead of one stream;
//   - DataImportResult.rows and .jobs: what the copy brought and how many
//     jobs it used, so the dashboard can say how long the next copy takes;
//   - RouteSpec.maintenance: the held apps' domains answer with the edge's
//     maintenance page (503, Retry-After, refreshing) until the copy ended.

// FeatureFinalCopy announces DbImportSpec.parallel, DataImportResult.rows
// and .jobs, and RouteSpec.maintenance.
const FeatureFinalCopy DaemonFeature = "finalCopy"

// MaxImportJobs bounds the jobs of a parallel copy, whatever the server's
// configuration says (each job is one connection at the source and one at
// the target; the import relay allows 8 per session).
const MaxImportJobs = 6
