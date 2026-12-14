package objectcopy

import (
	"context"
	"errors"
	"fmt"
	"sync"
	"sync/atomic"

	"github.com/vantezzen/launchroom/daemon/internal/s3"
)

// One pass of a bucket mirror (D160): the primary's buckets are copied to
// the copy's buckets of the same names. Both sides are listed, new and
// changed objects copied (streamed, multipart above a part, the source's
// size and ETag recorded like object_copy), and keys only the copy holds
// deleted unless the delete guard holds them back. A pass needs no saved
// state to continue where an earlier one stopped; MirrorIndex only saves
// HEAD requests.

// MirrorInput is one pass's two sides.
type MirrorInput struct {
	Primary, Copy *s3.Client
	// Buckets exist on the primary; the pass creates missing ones on the copy.
	Buckets []string
	Region  string
	// Reclaim first copies objects only the copy holds to the primary
	// (never overwriting, never deleting).
	Reclaim bool
	// ApprovedDeletes lets the pass delete up to this many objects although
	// the guard would hold them back.
	ApprovedDeletes int64
}

// MirrorProgress is the pass's progress while it copies.
type MirrorProgress struct {
	Objects, Bytes             int64 // the primary's totals
	ObjectsBehind, BytesBehind int64
}

// MirrorResult is how a pass went.
type MirrorResult struct {
	MirrorProgress
	// CopyObjects is what the copy held when listed.
	CopyObjects         int64
	Copied, CopiedBytes int64
	Deleted             int64
	// PendingDeletes are deletions the guard held back.
	PendingDeletes int64
	Guard          bool
	// Reclaimed objects were copied from the copy to the primary.
	Reclaimed int64
	// Failed objects couldn't be copied or deleted (first: FirstFailure).
	Failed       int64
	FirstFailure string
}

// Complete reports a pass that left nothing behind it could have done.
func (r MirrorResult) Complete() bool { return r.Failed == 0 }

// Mirror runs passes with o's parallelism, retries, part size and limit.
type Mirror struct {
	o Options
	// OnProgress is called whenever the counters move.
	OnProgress func(MirrorProgress)
}

// NewMirror returns a mirror (Parallel defaults to 2: a mirror is a
// background job).
func NewMirror(o Options) *Mirror {
	if o.Parallel <= 0 {
		o.Parallel = 2
	}
	o.defaults()
	return &Mirror{o: o}
}

// Pass runs one pass. An error means the pass couldn't run (a side
// unreachable, a listing refused); object failures are counted in the
// result instead.
func (m *Mirror) Pass(ctx context.Context, in MirrorInput, idx MirrorIndex) (MirrorResult, MirrorIndex, error) {
	var res MirrorResult
	keep := MirrorIndex{}
	for _, b := range in.Buckets {
		if err := in.Copy.HeadBucket(ctx, b); err != nil {
			if !s3.IsNotFound(err) {
				return res, idx, fmt.Errorf("the copy's bucket %s: %w", b, err)
			}
			if err := in.Copy.CreateBucket(ctx, b, in.Region); err != nil {
				return res, idx, fmt.Errorf("creating the copy's bucket %s: %w", b, err)
			}
		}
	}
	type plan struct {
		bucket string
		diff   bucketDiff
	}
	plans := make([]plan, 0, len(in.Buckets))
	var fails failures
	for _, b := range in.Buckets {
		primary, err := m.list(ctx, in.Primary, b, "the primary")
		if err != nil {
			return res, idx, err
		}
		copyList, err := m.list(ctx, in.Copy, b, "the copy")
		if err != nil {
			return res, idx, err
		}
		if in.Reclaim {
			n, err := m.reclaim(ctx, in, b, onlyOn(copyList, primary), &fails)
			res.Reclaimed += n
			if err != nil {
				return res, idx, err
			}
			if n > 0 {
				if primary, err = m.list(ctx, in.Primary, b, "the primary"); err != nil {
					return res, idx, err
				}
			}
		}
		d := diffBucket(b, primary, copyList, idx, keep)
		for _, o := range primary {
			res.Objects++
			res.Bytes += max(o.Size, 0)
		}
		res.CopyObjects += int64(len(copyList))
		if len(d.verify) > 0 {
			if err := m.verify(ctx, in.Copy, b, &d, keep); err != nil {
				return res, idx, err
			}
		}
		for _, o := range d.copy {
			res.ObjectsBehind++
			res.BytesBehind += max(o.Size, 0)
		}
		res.PendingDeletes += int64(len(d.deletes))
		plans = append(plans, plan{b, d})
	}
	m.progress(res.MirrorProgress)

	var behind, behindBytes, copied, copiedBytes atomic.Int64
	behind.Store(res.ObjectsBehind)
	behindBytes.Store(res.BytesBehind)
	for _, p := range plans {
		tg := &target{c: in.Copy, bucket: p.bucket}
		err := m.each(ctx, p.diff.copy, func(obj s3.Object) error {
			if err := validKey(obj.Key); err != nil {
				fails.add(obj.Key, err)
				return nil
			}
			var n int64
			err := retry(ctx, m.o, transient, func() error {
				var err error
				n, err = copyObject(ctx, m.o, in.Primary, p.bucket, obj, tg, obj.Key)
				return err
			})
			switch {
			case err != nil && ctx.Err() != nil:
				return ctx.Err()
			case s3.IsNotFound(err):
				// Deleted on the primary since the listing: the next pass sees it.
			case err != nil:
				fails.add(obj.Key, err)
				return nil
			default:
				copied.Add(1)
				copiedBytes.Add(n)
			}
			m.progress(MirrorProgress{Objects: res.Objects, Bytes: res.Bytes, ObjectsBehind: behind.Add(-1), BytesBehind: behindBytes.Add(-max(obj.Size, 0))})
			return nil
		})
		if err != nil {
			return res, idx, err
		}
	}
	res.Copied, res.CopiedBytes = copied.Load(), copiedBytes.Load()
	// What failed is still behind.
	res.ObjectsBehind, res.BytesBehind = behind.Load(), behindBytes.Load()

	if res.PendingDeletes > 0 {
		if !DeletesAllowed(res.PendingDeletes, res.CopyObjects, in.ApprovedDeletes) {
			res.Guard = true
		} else {
			for _, p := range plans {
				for _, key := range p.diff.deletes {
					err := retry(ctx, m.o, transient, func() error { return in.Copy.DeleteObject(ctx, p.bucket, key) })
					if err != nil {
						if ctx.Err() != nil {
							return res, idx, ctx.Err()
						}
						fails.add(key, err)
						continue
					}
					res.Deleted++
				}
			}
			res.PendingDeletes -= res.Deleted
		}
	}
	res.Failed = fails.n
	if fails.n > 0 {
		res.FirstFailure = fails.items[0].Key + ": " + fails.items[0].Reason
	}
	return res, keep, nil
}

func (m *Mirror) progress(p MirrorProgress) {
	if m.OnProgress != nil {
		m.OnProgress(p)
	}
}

// list reads a whole bucket.
func (m *Mirror) list(ctx context.Context, c *s3.Client, bucket, side string) ([]s3.Object, error) {
	var out []s3.Object
	token := ""
	for {
		var page s3.Page
		err := retry(ctx, m.o, s3.Transient, func() error {
			var err error
			page, err = c.ListObjects(ctx, bucket, "", token, listPage)
			return err
		})
		if err != nil {
			return nil, fmt.Errorf("listing %s's bucket %s: %w", side, bucket, err)
		}
		out = append(out, page.Objects...)
		if int64(len(out)) > maxMirrorObjects {
			return nil, fmt.Errorf("%s's bucket %s holds more than %d files, more than a copy keeps in sync", side, bucket, maxMirrorObjects)
		}
		if page.Next == "" {
			return out, nil
		}
		token = page.Next
	}
}

// maxMirrorObjects bounds one bucket of a mirror (the listings are held in
// memory; the object_copy cap).
const maxMirrorObjects = 1_000_000

// verify HEADs the copy's objects whose ETag differs from the primary's:
// one that recorded the primary's ETag as its source is in sync (and goes
// into the index), the others are copied again.
func (m *Mirror) verify(ctx context.Context, c *s3.Client, bucket string, d *bucketDiff, keep MirrorIndex) error {
	var mu sync.Mutex
	return m.each(ctx, d.verify, func(obj s3.Object) error {
		var in s3.Info
		err := retry(ctx, m.o, transient, func() error {
			var err error
			in, err = c.HeadObject(ctx, bucket, obj.Key)
			return err
		})
		mu.Lock()
		defer mu.Unlock()
		switch {
		case err != nil && ctx.Err() != nil:
			return ctx.Err()
		case err == nil && in.Size == obj.Size && obj.ETag != "" && in.Meta[MetaSourceETag] == obj.ETag:
			keep[indexKey(bucket, obj.Key)] = IndexEntry{Source: obj.ETag, Copy: in.ETag}
			d.inSync++
		default:
			d.copy = append(d.copy, obj)
		}
		return nil
	})
}

// reclaim copies objects only the copy holds to the primary (after a
// failover, files the old primary got just before it went away). It never
// overwrites: an object that appeared on the primary since the listing
// keeps the primary's version.
func (m *Mirror) reclaim(ctx context.Context, in MirrorInput, bucket string, only []s3.Object, fails *failures) (int64, error) {
	var n atomic.Int64
	tg := &target{c: in.Primary, bucket: bucket}
	err := m.each(ctx, only, func(obj s3.Object) error {
		if err := validKey(obj.Key); err != nil {
			fails.add(obj.Key, err)
			return nil
		}
		err := retry(ctx, m.o, transient, func() error {
			if _, err := in.Primary.HeadObject(ctx, bucket, obj.Key); err == nil {
				return errExists
			} else if !s3.IsNotFound(err) {
				return err
			}
			_, err := copyObject(ctx, m.o, in.Copy, bucket, obj, tg, obj.Key)
			return err
		})
		switch {
		case errors.Is(err, errExists):
		case err != nil && ctx.Err() != nil:
			return ctx.Err()
		case err != nil:
			fails.add(obj.Key, err)
		default:
			n.Add(1)
		}
		return nil
	})
	return n.Load(), err
}

var errExists = errors.New("exists")

// each runs work on objs with o.Parallel in flight; the first error work
// returns stops it.
func (m *Mirror) each(ctx context.Context, objs []s3.Object, work func(s3.Object) error) error {
	if len(objs) == 0 {
		return ctx.Err()
	}
	ctx, cancel := context.WithCancel(ctx)
	defer cancel()
	jobs := make(chan s3.Object)
	var wg sync.WaitGroup
	var once sync.Once
	var firstErr error
	for range m.o.Parallel {
		wg.Go(func() {
			for obj := range jobs {
				if err := work(obj); err != nil {
					once.Do(func() { firstErr = err; cancel() })
				}
			}
		})
	}
feed:
	for _, obj := range objs {
		select {
		case jobs <- obj:
		case <-ctx.Done():
			break feed
		}
	}
	close(jobs)
	wg.Wait()
	if firstErr != nil {
		return firstErr
	}
	return ctx.Err()
}
