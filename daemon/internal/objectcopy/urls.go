package objectcopy

import (
	"context"
	"errors"
	"fmt"
	"net/http"
	"net/url"
	"strconv"
	"strings"
	"sync"
	"sync/atomic"

	"github.com/vantezzen/launchroom/daemon/internal/backup"
	"github.com/vantezzen/launchroom/daemon/internal/s3"
	"github.com/vantezzen/launchroom/daemon/internal/state"
)

// Public files by URL (D144): Vercel Blob has no documented listing API,
// but its public files are plain https objects. The URLs come from the
// imported database (launchroom's copy, never the source); each is
// downloaded with the remote file rules and stored under the part of its
// path after the prefix.

// statusError is an answer of a file's server other than 200.
type statusError struct{ code int }

func (e *statusError) Error() string {
	if e.code == http.StatusForbidden || e.code == http.StatusNotFound || e.code == http.StatusGone {
		return fmt.Sprintf("the file's server answered HTTP %d: the file is gone or not public", e.code)
	}
	return fmt.Sprintf("the file's server answered HTTP %d", e.code)
}

// fetchError is a download that got no answer (tried again).
type fetchError struct{ err error }

func (e *fetchError) Error() string { return e.err.Error() }
func (e *fetchError) Unwrap() error { return e.err }

// gone: the URL leads nowhere (counted, not fatal).
func gone(err error) bool {
	var se *statusError
	return errors.As(err, &se) && (se.code == http.StatusForbidden || se.code == http.StatusNotFound || se.code == http.StatusGone)
}

// urlKey is the object key of value: its path after the prefix, without
// query or fragment, percent-decoded.
func urlKey(value string, prefixes []state.URLPrefix) (string, error) {
	for _, p := range prefixes {
		rest, ok := strings.CutPrefix(value, string(p))
		if !ok {
			continue
		}
		if i := strings.IndexAny(rest, "?#"); i >= 0 {
			rest = rest[:i]
		}
		key, err := url.PathUnescape(rest)
		if err != nil {
			return "", errors.New("the link's path isn't valid")
		}
		key = strings.TrimLeft(key, "/")
		if err := validKey(key); err != nil {
			return "", err
		}
		return key, nil
	}
	return "", errors.New("the link starts with none of the prefixes")
}

func copyURLs(ctx context.Context, o Options, task state.TaskID, spec *state.ObjectCopySpec, p *progress) (*state.ObjectCopyResult, error) {
	src := spec.Source
	s, err := openScan(ctx, o, *src.Database)
	if err != nil {
		return nil, err
	}
	_, matched, _, _, err := scanColumns(ctx, s, src.Prefixes, p)
	if err != nil {
		return nil, err
	}
	values, err := distinctValues(ctx, s, matched, src.Prefixes, spec.ObjectLimit())
	if err != nil {
		return nil, err
	}
	res := &state.ObjectCopyResult{Objects: int64(len(values))}
	if int64(len(values)) > spec.ObjectLimit() {
		if spec.Mode == state.ObjectInspect {
			res.Objects, res.OverLimit = spec.ObjectLimit(), true
			return res, nil
		}
		return nil, fmt.Errorf("the database links more than the %d files this copy allows", spec.ObjectLimit())
	}
	if spec.Mode == state.ObjectInspect {
		for _, v := range values {
			if len(res.SampleKeys) == state.MaxObjectSampleKeys {
				break
			}
			if k, err := urlKey(v, src.Prefixes); err == nil {
				res.SampleKeys = append(res.SampleKeys, displayKey(k))
			}
		}
		return res, nil
	}
	dk := diskOptions(o, spec.Target)
	if err := checkDisk(dk, diskMargin, "the copy needs room"); err != nil {
		return nil, err
	}
	tg, err := openTarget(ctx, o, task, spec.Target)
	if err != nil {
		return nil, err
	}
	p.set(PhaseCopying, int64(len(values)), 0)
	var present, copied, copiedBytes, failed, total atomic.Int64
	var fails failures
	disk := &diskWatch{o: dk}
	jobs := make(chan string)
	ctx, cancel := context.WithCancel(ctx)
	defer cancel()
	var wg sync.WaitGroup
	var once sync.Once
	var firstErr error
	stop := func(err error) { once.Do(func() { firstErr = err; cancel() }) }
	for range o.Parallel {
		wg.Go(func() {
			for v := range jobs {
				key, err := urlKey(v, src.Prefixes)
				if err != nil {
					failed.Add(1)
					fails.add(v, err)
					continue
				}
				key = tg.prefix + key
				var n int64
				var skipped bool
				err = retry(ctx, o, transient, func() error {
					ok, err := tg.presentByURL(ctx, key)
					if err != nil || ok {
						skipped = ok
						return err
					}
					n, err = downloadInto(ctx, o, v, tg, key)
					return err
				})
				switch {
				case err != nil && ctx.Err() != nil:
					return
				case gone(err):
					failed.Add(1)
					fails.add(key, err)
				case err != nil:
					fails.add(key, err)
				case skipped:
					present.Add(1)
					p.add(1, 0)
				default:
					copied.Add(1)
					copiedBytes.Add(n)
					p.add(1, n)
					if total.Add(n) > spec.MaxBytes {
						stop(fmt.Errorf("the linked files are more than the %s you allowed", humanBytes(spec.MaxBytes)))
						return
					}
					if err := disk.wrote(n); err != nil {
						stop(err)
						return
					}
				}
			}
		})
	}
feed:
	for _, v := range values {
		select {
		case jobs <- v:
		case <-ctx.Done():
			break feed
		}
	}
	close(jobs)
	wg.Wait()
	if firstErr != nil {
		return nil, firstErr
	}
	if err := ctx.Err(); err != nil {
		return nil, err
	}
	res.Present, res.Copied, res.CopiedBytes, res.Bytes, res.Failed, res.Failures = present.Load(), copied.Load(), copiedBytes.Load(), copiedBytes.Load(), failed.Load(), fails.items
	if hard := fails.n - failed.Load(); hard > 0 {
		return nil, fmt.Errorf("%d of %d files couldn't be copied (first: %s: %s). Run the copy again to continue where it stopped", hard, len(values), fails.items[0].Key, fails.items[0].Reason)
	}
	return res, nil
}

// presentByURL: a file a copy stored already (its recorded size matches).
func (t *target) presentByURL(ctx context.Context, key string) (bool, error) {
	in, err := t.c.HeadObject(ctx, t.bucket, key)
	if s3.IsNotFound(err) {
		return false, nil
	}
	if err != nil {
		return false, err
	}
	return in.Meta[MetaSourceSize] != "" && in.Meta[MetaSourceSize] == strconv.FormatInt(in.Size, 10), nil
}

// downloadInto downloads raw with the remote file rules into key.
func downloadInto(ctx context.Context, o Options, raw string, tg *target, key string) (int64, error) {
	scheme, host, port, err := o.Remote.CheckURL(raw)
	if err != nil {
		return 0, err
	}
	client := &http.Client{
		Transport: o.Remote.Transport(scheme),
		CheckRedirect: func(req *http.Request, via []*http.Request) error {
			if len(via) > 3 || !strings.EqualFold(req.URL.Scheme, scheme) || !strings.EqualFold(req.URL.Hostname(), host) || effectivePort(req.URL) != port {
				return errors.New("the file's server redirected to another address, which copies don't follow")
			}
			return nil
		},
	}
	req, err := http.NewRequestWithContext(ctx, http.MethodGet, raw, nil)
	if err != nil {
		return 0, errors.New("the link isn't a valid URL")
	}
	req.Header.Set("User-Agent", "launchroomd")
	res, err := client.Do(req)
	if err != nil {
		return 0, &fetchError{err: backup.RemoteReason(err)}
	}
	defer func() { _ = res.Body.Close() }()
	if res.StatusCode != http.StatusOK {
		return 0, &statusError{code: res.StatusCode}
	}
	in := s3.Info{
		ContentType: res.Header.Get("Content-Type"), CacheControl: res.Header.Get("Cache-Control"),
		ContentDisposition: res.Header.Get("Content-Disposition"), ContentEncoding: res.Header.Get("Content-Encoding"),
	}
	size := res.ContentLength
	etag := s3.TrimETag(res.Header.Get("ETag"))
	if size < 0 {
		// Without a Content-Length the size isn't known up front, so no size
		// is recorded and a later run downloads the file again.
		return tg.upload(ctx, key, res.Body, -1, o.PartSize, keptInfo(in, etag, -1))
	}
	return tg.upload(ctx, key, &countReader{r: res.Body, want: size}, size, o.PartSize, keptInfo(in, etag, size))
}

func effectivePort(u *url.URL) string {
	if p := u.Port(); p != "" {
		return p
	}
	if strings.EqualFold(u.Scheme, "http") {
		return "80"
	}
	return "443"
}
