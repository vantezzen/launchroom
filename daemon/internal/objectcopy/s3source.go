package objectcopy

import (
	"context"
	"errors"
	"fmt"
	"io"
	"net/netip"
	"net/url"
	"sync"
	"sync/atomic"

	"github.com/vantezzen/launchroom/daemon/internal/s3"
	"github.com/vantezzen/launchroom/daemon/internal/secret"
	"github.com/vantezzen/launchroom/daemon/internal/state"
)

// openSource connects to the source bucket: an s3 endpoint through the
// remote file rules with the keys sealed to this server and task, or
// (kind workload, D150) a workload's own S3 API on its container address.
func openSource(ctx context.Context, o Options, task state.TaskID, src *state.ObjectSource) (*s3.Client, error) {
	if src.Kind == state.ObjectSourceWorkload {
		return dialWorkload(ctx, o, src.Workload, src.Port, src.Path, src.Region, src.AccessKeyEnv, src.SecretKeyEnv, "source")
	}
	creds, err := openCredentials(o, task, src.Credentials)
	if err != nil {
		return nil, err
	}
	return remoteClient(o, string(src.Endpoint), string(src.Path), string(src.Region), src.Bucket, src.PathStyle, creds.access, creds.secretKey, creds.token, "source")
}

// remoteClient connects to an S3 endpoint through the remote file rules.
func remoteClient(o Options, endpoint, path, region string, bucket state.ObjectBucket, pathStyle bool, access, secretKey, token secret.Secret, role string) (*s3.Client, error) {
	u, err := url.Parse(endpoint)
	if err != nil {
		return nil, fmt.Errorf("object copy: the %s endpoint isn't a URL", role)
	}
	if u.Scheme == "http" && !o.Remote.AllowsHTTP() {
		return nil, errors.New("plain http is only allowed to addresses in LR_FIREWALL_ALLOW_PRIVATE; use an https:// endpoint")
	}
	return s3.New(s3.Config{
		Endpoint: endpoint, Path: path, Region: region,
		PathStyle: pathStyle || path != "" || !bucket.DNSSafe() || isIP(u.Hostname()),
		Access:    access, Secret: secretKey, SessionToken: token,
		Transport: o.Remote.Transport(u.Scheme),
	})
}

func isIP(host string) bool {
	_, err := netip.ParseAddr(host)
	return err == nil
}

// listing is what the counting pass found.
type listing struct {
	objects, bytes, largest int64
	sample                  []string
	over                    bool
}

// count lists the whole source once (nothing kept but totals and five
// keys), stopping as soon as it passes a limit.
func count(ctx context.Context, o Options, c *s3.Client, src *state.ObjectSource, maxBytes, maxObjects int64, p *progress) (listing, error) {
	var l listing
	p.set(PhaseListing, 0, 0)
	token := ""
	for {
		page, err := listPageRetry(ctx, o, c, src, token)
		if err != nil {
			return l, err
		}
		for _, obj := range page.Objects {
			l.objects++
			l.bytes += max(obj.Size, 0)
			l.largest = max(l.largest, obj.Size)
			if len(l.sample) < state.MaxObjectSampleKeys {
				l.sample = append(l.sample, displayKey(obj.Key))
			}
		}
		p.add(int64(len(page.Objects)), 0)
		if l.bytes > maxBytes || l.objects > maxObjects {
			l.over = true
			return l, nil
		}
		if page.Next == "" {
			return l, nil
		}
		token = page.Next
	}
}

func listPageRetry(ctx context.Context, o Options, c *s3.Client, src *state.ObjectSource, token string) (s3.Page, error) {
	var page s3.Page
	err := retry(ctx, o, s3.Transient, func() error {
		var err error
		page, err = c.ListObjects(ctx, string(src.Bucket), string(src.Prefix), token, listPage)
		return err
	})
	if err != nil {
		return s3.Page{}, fmt.Errorf("listing the source bucket: %w", err)
	}
	return page, nil
}

func copyS3(ctx context.Context, o Options, task state.TaskID, spec *state.ObjectCopySpec, c *s3.Client, p *progress) (*state.ObjectCopyResult, error) {
	src := spec.Source
	l, err := count(ctx, o, c, src, spec.MaxBytes, spec.ObjectLimit(), p)
	if err != nil {
		return nil, err
	}
	res := &state.ObjectCopyResult{Objects: l.objects, Bytes: l.bytes, Largest: l.largest}
	if spec.Mode == state.ObjectInspect {
		res.SampleKeys, res.OverLimit = l.sample, l.over
		if spec.Target != nil && !l.over {
			if err := inspectTarget(ctx, o, task, spec, c, res, p); err != nil {
				return nil, err
			}
		}
		return res, nil
	}
	if l.over {
		if l.objects > spec.ObjectLimit() {
			return nil, fmt.Errorf("the bucket holds more than the %d files this copy allows", spec.ObjectLimit())
		}
		return nil, fmt.Errorf("the bucket holds more than the %s you allowed", humanBytes(spec.MaxBytes))
	}
	dk := diskOptions(o, spec.Target)
	if err := checkDisk(dk, l.bytes+l.bytes/10+diskMargin, "the copy needs "+humanBytes(l.bytes)); err != nil {
		return nil, err
	}
	tg, err := openTarget(ctx, o, task, spec.Target)
	if err != nil {
		return nil, err
	}
	p.set(PhaseCopying, l.objects, l.bytes)
	var present, copied, copiedBytes atomic.Int64
	var fails failures
	disk := &diskWatch{o: dk}
	work := func(obj s3.Object) error {
		if err := validKey(obj.Key); err != nil {
			fails.add(obj.Key, err)
			return nil
		}
		key := tg.key(obj.Key, string(src.Prefix))
		if err := validKey(key); err != nil {
			fails.add(obj.Key, err)
			return nil
		}
		var skipped bool
		var n int64
		err := retry(ctx, o, transient, func() error {
			ok, err := tg.present(ctx, key, obj.Size, obj.ETag)
			if err != nil || ok {
				skipped = ok
				return err
			}
			n, err = copyObject(ctx, o, c, string(src.Bucket), obj, tg, key)
			return err
		})
		switch {
		case err != nil && ctx.Err() != nil:
			return ctx.Err()
		case err != nil:
			fails.add(obj.Key, err)
		case skipped:
			present.Add(1)
			p.add(1, obj.Size)
		default:
			copied.Add(1)
			copiedBytes.Add(n)
			p.add(1, n)
			if err := disk.wrote(n); err != nil {
				return err
			}
		}
		return nil
	}
	if err := eachObject(ctx, o, c, src, work); err != nil {
		return nil, err
	}
	res.Present, res.Copied, res.CopiedBytes = present.Load(), copied.Load(), copiedBytes.Load()
	if fails.n > 0 {
		first := fails.items[0]
		return nil, fmt.Errorf("%d of %d files couldn't be copied (first: %s: %s). Run the copy again to continue where it stopped", fails.n, l.objects, first.Key, first.Reason)
	}
	return res, nil
}

// eachObject lists the source page by page and runs work on each object
// with o.Parallel in flight; the first error work returns stops it.
func eachObject(ctx context.Context, o Options, c *s3.Client, src *state.ObjectSource, work func(s3.Object) error) error {
	ctx, cancel := context.WithCancel(ctx)
	defer cancel()
	jobs := make(chan s3.Object)
	var wg sync.WaitGroup
	var once sync.Once
	var firstErr error
	for range o.Parallel {
		wg.Go(func() {
			for obj := range jobs {
				if err := work(obj); err != nil {
					once.Do(func() { firstErr = err; cancel() })
				}
			}
		})
	}
	token := ""
	var listErr error
feed:
	for {
		page, err := listPageRetry(ctx, o, c, src, token)
		if err != nil {
			listErr = err
			break
		}
		for _, obj := range page.Objects {
			select {
			case jobs <- obj:
			case <-ctx.Done():
				break feed
			}
		}
		if page.Next == "" {
			break
		}
		token = page.Next
	}
	close(jobs)
	wg.Wait()
	if firstErr != nil {
		return firstErr
	}
	if listErr != nil {
		return listErr
	}
	return ctx.Err()
}

// copyObject streams one object from the source into the target.
func copyObject(ctx context.Context, o Options, c *s3.Client, bucket string, obj s3.Object, tg *target, key string) (int64, error) {
	body, in, err := c.GetObject(ctx, bucket, obj.Key)
	if err != nil {
		return 0, err
	}
	defer func() { _ = body.Close() }()
	size := in.Size
	if size < 0 {
		size = obj.Size
	}
	etag := in.ETag
	if etag == "" {
		etag = obj.ETag
	}
	return tg.upload(ctx, key, &countReader{r: o.Limit.Reader(ctx, body), want: size}, size, o.PartSize, keptInfo(in, etag, size))
}

// inspectTarget counts the objects the target holds already.
func inspectTarget(ctx context.Context, o Options, task state.TaskID, spec *state.ObjectCopySpec, c *s3.Client, res *state.ObjectCopyResult, p *progress) error {
	t := *spec.Target
	t.CreateBucket = false // an inspection never writes
	tg, err := openTarget(ctx, o, task, &t)
	if err != nil {
		// A target bucket that doesn't exist yet holds nothing.
		if s3.IsNotFound(errors.Unwrap(err)) || s3.IsNotFound(err) {
			return nil
		}
		return err
	}
	var present atomic.Int64
	return func() error {
		defer func() { res.Present = present.Load() }()
		return eachObject(ctx, o, c, spec.Source, func(obj s3.Object) error {
			ok, err := tg.present(ctx, tg.key(obj.Key, string(spec.Source.Prefix)), obj.Size, obj.ETag)
			if err != nil {
				return err
			}
			if ok {
				present.Add(1)
			}
			p.add(1, 0)
			return nil
		})
	}()
}

// countReader fails a body that ends before its announced size.
type countReader struct {
	r    io.Reader
	n    int64
	want int64
}

func (c *countReader) Read(b []byte) (int, error) {
	n, err := c.r.Read(b)
	c.n += int64(n)
	if errors.Is(err, io.EOF) && c.want >= 0 && c.n < c.want {
		return n, io.ErrUnexpectedEOF
	}
	return n, err
}

// transient: worth another try (S3 throttles and server errors, broken
// connections, a body cut short).
func transient(err error) bool {
	if errors.Is(err, context.Canceled) {
		return false
	}
	return s3.Transient(err) || errors.Is(err, io.ErrUnexpectedEOF) || isRemoteTransient(err)
}
