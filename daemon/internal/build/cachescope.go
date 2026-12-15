package build

import (
	"fmt"
	"strings"

	"github.com/vantezzen/launchroom/daemon/internal/state"
)

// Build caches per trust domain (docs/04 §5, docs/09 §2): what a build
// writes into a cache must only be read by builds at least as trusted.
// Mount caches are never part of a step's cache key, so a fork preview that
// shared them with production could plant files production then uses.
//
//   - lasting environments (production, persistent ones): mount caches
//     `<service>`, registry cache `cache/<service>:buildcache`;
//   - same-repository previews: mount caches `<service>.preview`, registry
//     cache `cache/<service>:preview`;
//   - fork previews: mount caches `<service>.fork.<environment>` (one PR's
//     builds only) and no registry cache at all, neither imported nor
//     exported (production's cache could hold layers built with secrets).
//
// The key is checked against the scope here as well, whatever the dashboard
// sent: a mismatch fails the build with a config error.

// cacheTag is the registry cache tag of a lasting environment's builds.
const cacheTag = "buildcache"

// cacheScopeKey is the mount cache key of scope for the inputs' service
// and environment. "." separates it from Railpack's `<key>-<cache>` ids and
// the Dockerfile frontend's `<key>/<id>`, so no scope's ids are a prefix of
// another's.
func cacheScopeKey(in state.BuildInputs) (state.CacheKey, error) {
	svc := state.LowerID(in.Service)
	switch in.CacheScope {
	case "":
		return state.CacheKey(svc), nil
	case state.CacheScopePreview:
		return state.CacheKey(svc + ".preview"), nil
	case state.CacheScopeFork:
		return state.CacheKey(svc + ".fork." + state.LowerID(in.Environment)), nil
	}
	return "", fmt.Errorf("cache scope %q is not one launchroom knows", in.CacheScope)
}

// mountCacheKey is the namespace of the build's cache mounts (Railpack's
// cache-key, the Dockerfile frontend's BUILDKIT_CACHE_MOUNT_NS). A rebuild
// without cache gets a key of its own, so its mounts start empty.
func mountCacheKey(in state.BuildInputs) (state.CacheKey, error) {
	want, err := cacheScopeKey(in)
	if err != nil {
		return "", err
	}
	if in.CacheKey != want {
		return "", fmt.Errorf("cache key %s does not belong to this build's service and trust domain (want %s)", in.CacheKey, want)
	}
	if in.NoCache {
		return want + state.CacheKey("-nocache-"+state.LowerID(in.Deployment)), nil
	}
	return want, nil
}

// registryCacheRef is the registry cache a build imports and exports
// ("" = none: fork previews).
func registryCacheRef(host string, in state.BuildInputs) string {
	repo := host + "/" + string(state.CacheRepository(in.Service))
	switch in.CacheScope {
	case "":
		return repo + ":" + cacheTag
	case state.CacheScopePreview:
		return repo + ":" + string(state.CacheScopePreview)
	}
	return ""
}

// frontendBuildArg reports whether a build variable may become a Dockerfile
// build arg: BUILDKIT_* args configure the frontend itself (another
// frontend image, the cache mount namespace) and are launchroom's.
func frontendBuildArg(name string) bool {
	return !strings.HasPrefix(strings.ToUpper(name), "BUILDKIT_")
}
