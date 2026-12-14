package objectcopy

import (
	"slices"

	"github.com/vantezzen/launchroom/daemon/internal/s3"
)

// GuardFloor is the delete guard's floor (D160): a pass deletes on the
// copy what the primary no longer holds, unless that is more than a tenth
// of the copy's objects and more than GuardFloor objects. Then it deletes
// nothing and reports the guard: a mass deletion on the primary is a job
// for backups, not something to mirror at once. The user can confirm the
// deletions (ApprovedDeletes).
const GuardFloor = 10

// DeletesAllowed reports whether a pass may delete n of the copy's total
// objects, with approved deletions confirmed by the user.
func DeletesAllowed(n, total, approved int64) bool {
	if n <= 0 || n <= approved {
		return true
	}
	return n <= GuardFloor || n*10 <= total
}

// MirrorIndex remembers copies whose ETag differs from their source's (a
// multipart source copied in other parts, or the other way round), so a
// pass compares listings only and HEADs an object once, not every pass.
// Keyed by bucket and key; rebuilt by every pass from what it saw.
type MirrorIndex map[string]IndexEntry

// IndexEntry is the source ETag a copy carries and the copy's own ETag.
type IndexEntry struct {
	Source, Copy string
}

func indexKey(bucket, key string) string { return bucket + "\x00" + key }

// bucketDiff is what one bucket needs.
type bucketDiff struct {
	// copy are primary objects the copy lacks or holds in another version.
	copy []s3.Object
	// verify are primary objects the copy holds with the same size but
	// another ETag the index doesn't explain: a HEAD reads the copy's
	// recorded source ETag.
	verify []s3.Object
	// deletes are keys only the copy holds.
	deletes []string
	// inSync counts objects both sides hold in the same version.
	inSync int64
}

// diffBucket compares a bucket's listings (pure). An object is in sync
// when both sides hold it with the same size and either the same ETag or
// the pair of ETags the index recorded; equal sizes with unexplained
// ETags go to verify, everything else is copied. Keys only the copy holds
// are deletions. keep receives the index entries still valid.
func diffBucket(bucket string, primary, copyList []s3.Object, idx, keep MirrorIndex) bucketDiff {
	have := make(map[string]s3.Object, len(copyList))
	for _, o := range copyList {
		have[o.Key] = o
	}
	var d bucketDiff
	for _, p := range primary {
		c, ok := have[p.Key]
		if !ok {
			d.copy = append(d.copy, p)
			continue
		}
		delete(have, p.Key)
		switch {
		case c.Size != p.Size:
			d.copy = append(d.copy, p)
		case p.ETag != "" && c.ETag == p.ETag:
			d.inSync++
		case idx[indexKey(bucket, p.Key)] == (IndexEntry{Source: p.ETag, Copy: c.ETag}):
			keep[indexKey(bucket, p.Key)] = IndexEntry{Source: p.ETag, Copy: c.ETag}
			d.inSync++
		default:
			d.verify = append(d.verify, p)
		}
	}
	for k := range have {
		d.deletes = append(d.deletes, k)
	}
	slices.Sort(d.deletes)
	return d
}

// onlyOn lists the objects of a that b doesn't hold by key (pure; the
// reclaim step after a failover).
func onlyOn(a, b []s3.Object) []s3.Object {
	inB := make(map[string]bool, len(b))
	for _, o := range b {
		inB[o.Key] = true
	}
	var out []s3.Object
	for _, o := range a {
		if !inB[o.Key] {
			out = append(out, o)
		}
	}
	return out
}
