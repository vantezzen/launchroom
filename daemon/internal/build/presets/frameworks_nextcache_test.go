package presets

import (
	"slices"
	"testing"
)

// A Next.js cache connection (D155) sets LAUNCHROOM_NEXT_CACHE at build: the
// adapter then installs its shared handlers, so the multi-replica ISR
// warning goes away. Without the adapter (Next < 15.4) it stays.
func TestNextSharedCacheDropsTheISRWarning(t *testing.T) {
	info := nodeInfo
	plain := resolveJS(t, repo(t, "nextjs-adapter"), info, "nextjs")
	if !slices.Contains(warningCodes(plain), "isr-cache-warning") {
		t.Fatalf("warnings = %v", warningCodes(plain))
	}
	shared := resolveJS(t, repo(t, "nextjs-adapter", NextCacheVariable), info, "nextjs")
	if slices.Contains(warningCodes(shared), "isr-cache-warning") {
		t.Fatalf("warnings with %s = %v", NextCacheVariable, warningCodes(shared))
	}
	if !slices.Contains(decisionIDs(shared), NextAdapterDecision) {
		t.Fatalf("decisions = %v", decisionIDs(shared))
	}
	oldShared := mapRepoEnv(map[string]string{"package.json": `{"dependencies":{"next":"14.2.3","react":"18.3.1"}}`}, NextCacheVariable)
	if r := resolveJS(t, oldShared, info, "nextjs"); !slices.Contains(warningCodes(r), "isr-cache-warning") {
		t.Fatalf("Next 14 has no adapter, the warning stays: %v", warningCodes(r))
	}
}

func mapRepoEnv(files map[string]string, buildEnv ...string) Facts {
	f := mapRepo(files)
	f.BuildEnv = buildEnv
	return f
}
