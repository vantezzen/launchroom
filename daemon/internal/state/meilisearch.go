package state

import "regexp"

// ---- WorkloadSpec.meilisearch (feature meilisearch, D161) ----

// MeilisearchSpec makes launchroomd create a Meilisearch service's API keys
// through the keys API on the container's own address once it runs (and
// again after every start: a restored dump may lack them). Meilisearch
// derives a key's value from the master key and the key's uid, so the
// dashboard knows the values without asking; launchroomd only makes sure a
// key with each uid exists with exactly its access. The master key comes
// from the workload's own sealed env and is only ever sent to that
// container. Other keys are never touched.
type MeilisearchSpec struct {
	// Port is the HTTP port inside the container (7700).
	Port Port `json:"port"`
	// MasterKeyEnv names the workload env variable holding the master key
	// (MEILI_MASTER_KEY).
	MasterKeyEnv EnvName `json:"masterKeyEnv"`
	// Keys are created when missing and recreated when their access differs
	// (1..4, unique uids).
	Keys []MeilisearchKey `json:"keys" jsonschema:"minItems=1,maxItems=4"`
}

// IssueSearchKeys means launchroomd couldn't create a Meilisearch service's
// API keys for a minute or more (D161).
const IssueSearchKeys WorkloadIssueKind = "search_keys"

// MaxMeilisearchKeys bounds MeilisearchSpec.keys.
const MaxMeilisearchKeys = 4

// MeilisearchKey is one API key of a Meilisearch service.
type MeilisearchKey struct {
	UID    KeyUID            `json:"uid"`
	Access MeilisearchAccess `json:"access"`
}

// KeyUID is a lowercase UUID (a Meilisearch API key's uid).
type KeyUID string

var reKeyUID = regexp.MustCompile(`^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$`)

// ProtocolSchema implements SchemaDescriber.
func (KeyUID) ProtocolSchema() ScalarSchema { return strSchema(reKeyUID, 0) }

// Validate checks the grammar.
func (v KeyUID) Validate() error { return checkPattern("key uid", string(v), reKeyUID, 0) }

// MeilisearchAccess is what a key may do.
type MeilisearchAccess string

// Key access.
const (
	// AccessSearch: the search action on every index (safe in a browser).
	AccessSearch MeilisearchAccess = "search"
	// AccessAdmin: every action on every index.
	AccessAdmin MeilisearchAccess = "admin"
)

var meilisearchAccess = []string{string(AccessSearch), string(AccessAdmin)}

// ProtocolSchema implements SchemaDescriber.
func (MeilisearchAccess) ProtocolSchema() ScalarSchema { return enumSchema(meilisearchAccess) }

// Validate checks the value.
func (v MeilisearchAccess) Validate() error {
	return checkEnum("key access", string(v), meilisearchAccess)
}

// Actions are the Meilisearch actions of the access.
func (v MeilisearchAccess) Actions() []string {
	if v == AccessSearch {
		return []string{"search"}
	}
	return []string{"*"}
}

func (m *MeilisearchSpec) validate(e *errs, p string) {
	e.check(p+".port", m.Port)
	e.check(p+".masterKeyEnv", m.MasterKeyEnv)
	checkCount(e, p+".keys", len(m.Keys), 1, MaxMeilisearchKeys)
	seen := map[KeyUID]bool{}
	for i, k := range m.Keys {
		e.check(idx(p+".keys", i)+".uid", k.UID)
		e.check(idx(p+".keys", i)+".access", k.Access)
		if seen[k.UID] {
			e.addf(idx(p+".keys", i)+".uid", "is not unique")
		}
		seen[k.UID] = true
	}
}
