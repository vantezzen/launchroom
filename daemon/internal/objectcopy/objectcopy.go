// Package objectcopy runs the object_copy task (D144, docs/03 §7): it
// copies a bucket from an S3-compatible source, or the public files whose
// URLs a database on this server holds, into a bucket of a workload on
// this server, and scans a database for such URLs. launchroomd does the
// copy in its own process: sources are dialled only through the remote
// file rules (public addresses, private ones only through
// LR_FIREWALL_ALLOW_PRIVATE, plain http only to those), the target only on
// its own container address with the keys from its own sealed env. Copies
// never delete anything; an object the target already holds with the
// source's size and ETag is skipped, so a copy needs no saved state to
// continue where an earlier attempt stopped.
package objectcopy

import (
	"context"
	"crypto/ecdh"
	"errors"
	"fmt"
	"io"
	"net/netip"
	"slices"
	"sort"
	"time"

	"github.com/vantezzen/launchroom/daemon/internal/backup"
	"github.com/vantezzen/launchroom/daemon/internal/s3"
	"github.com/vantezzen/launchroom/daemon/internal/sealed"
	"github.com/vantezzen/launchroom/daemon/internal/secret"
	"github.com/vantezzen/launchroom/daemon/internal/state"
	"github.com/vantezzen/launchroom/daemon/internal/tasks"
)

// Names in a source's sealed credentials.
const (
	EnvAccessKey    = "SOURCE_ACCESS_KEY_ID"
	EnvSecretKey    = "SOURCE_SECRET_ACCESS_KEY"
	EnvSessionToken = "SOURCE_SESSION_TOKEN"
)

const (
	defaultPartSize    = 64 << 20
	defaultParallel    = 4
	defaultTries       = 3
	listPage           = 1000
	diskMargin         = 1 << 30
	diskEvery          = 1 << 30
	maxKeyBytes        = 1024
	defaultProgressGap = 2 * time.Second
)

// Runtime finds workload containers and runs fixed commands in them
// (*backup.Engine).
type Runtime interface {
	WorkloadAddress(ctx context.Context, wl state.WorkloadID) (string, netip.Addr, error)
	ExecTo(ctx context.Context, id string, stdin io.Reader, env, argv []string, w io.Writer) error
}

// Options configures the copier and its task handler.
type Options struct {
	ServerID   state.ServerID
	SealingKey *ecdh.PrivateKey
	Client     tasks.Client
	// Slots is the server's heavy-work slot shared with backups and
	// imports; copies take it, inspections and scans don't.
	Slots chan struct{}
	// Remote are the address rules for sources (LR_FIREWALL_ALLOW_PRIVATE).
	Remote backup.RemoteOptions
	// WorkloadEnv opens a workload's env from the verified NodeState.
	WorkloadEnv func(state.WorkloadID) (map[string]secret.Secret, error)
	Runtime     Runtime
	// Free returns the free bytes where Docker keeps volumes (nil: not checked).
	Free func() (int64, bool)
	Now  func() time.Time
	// Limit caps the bytes per second copies read (nil: unlimited; bucket
	// mirrors, D160).
	Limit *Limiter
	// PartSize, Parallel, Tries and RetryDelay tune the copy (tests).
	PartSize    int64
	Parallel    int
	Tries       int
	RetryDelay  time.Duration
	ProgressGap time.Duration
}

func (o *Options) defaults() {
	if o.Now == nil {
		o.Now = time.Now
	}
	if o.PartSize <= 0 {
		o.PartSize = defaultPartSize
	}
	if o.Parallel <= 0 {
		o.Parallel = defaultParallel
	}
	if o.Tries <= 0 {
		o.Tries = defaultTries
	}
	if o.RetryDelay <= 0 {
		o.RetryDelay = time.Second
	}
	if o.ProgressGap <= 0 {
		o.ProgressGap = defaultProgressGap
	}
	if o.Slots == nil {
		o.Slots = make(chan struct{}, 1)
	}
}

// Logf receives the task log's lines.
type Logf func(format string, args ...any)

// Handler returns the "object_copy" task handler.
func Handler(o Options) tasks.Handler {
	o.defaults()
	return func(ctx context.Context, t state.Task) (state.TaskResults, error) {
		spec, ok := t.Spec.(*state.ObjectCopySpec)
		if !ok {
			return state.TaskResults{}, errors.New("object copy handler got another spec")
		}
		step := "object_copy"
		logs := tasks.NewTaskLogShipper(ctx, o.Client, t.ID, t.Attempt)
		defer logs.Close()
		logf := func(format string, args ...any) { //nolint:contextcheck // logs ship on the shipper's own context
			text, stream := fmt.Sprintf(format, args...), state.StreamStdout
			if backup.IsProgress(text) {
				stream = state.StreamSystem
			}
			logs.Line(step, stream, text)
		}
		if spec.Mode == state.ObjectCopy {
			select {
			case o.Slots <- struct{}{}:
			default:
				logf("Waiting for another backup, restore, import or copy on this server to finish")
				tasks.SetProgress(ctx, "Waiting for another backup or import on this server")
				select {
				case o.Slots <- struct{}{}:
				case <-ctx.Done():
					return state.TaskResults{}, ctx.Err()
				}
			}
			defer func() { <-o.Slots }()
		}
		res, err := Run(ctx, o, t.ID, spec, logf)
		if err != nil {
			logs.Line(step, state.StreamStderr, err.Error()) //nolint:contextcheck // see above
			return state.TaskResults{}, err
		}
		return state.TaskResults{ObjectCopy: res}, nil
	}
}

// Run executes one object_copy spec.
func Run(ctx context.Context, o Options, task state.TaskID, spec *state.ObjectCopySpec, logf Logf) (*state.ObjectCopyResult, error) {
	o.defaults()
	if logf == nil {
		logf = func(string, ...any) {}
	}
	start := o.Now()
	p := newProgress(ctx, o, logf)
	defer p.stop()
	var res *state.ObjectCopyResult
	var err error
	switch {
	case spec.Mode == state.ObjectScan:
		res, err = scan(ctx, o, spec.Scan, p)
	case spec.Source != nil && spec.Source.Kind == state.ObjectSourceURLs:
		res, err = copyURLs(ctx, o, task, spec, p)
	case spec.Source != nil:
		var c *s3.Client
		if c, err = openSource(ctx, o, task, spec.Source); err == nil {
			res, err = copyS3(ctx, o, task, spec, c, p)
		}
	default:
		err = errors.New("object copy: the spec has no source")
	}
	if err != nil {
		return nil, err
	}
	res.Mode = spec.Mode
	res.DurationMs = max(o.Now().Sub(start).Milliseconds(), 0)
	p.done(res)
	return res, nil
}

// credentials of an s3 source (zero: anonymous).
type credentials struct {
	access, secretKey, token secret.Secret
}

// openCredentials opens the source keys sealed to this server and task:
// exactly the access key and secret, optionally a session token.
func openCredentials(o Options, task state.TaskID, s *state.Sealed) (credentials, error) {
	if s == nil {
		return credentials{}, nil
	}
	env, err := sealed.OpenTaskEnv(*s, o.SealingKey, o.ServerID, task)
	if err != nil {
		return credentials{}, fmt.Errorf("source credentials: %w", err)
	}
	names := make([]string, 0, len(env))
	for k := range env {
		names = append(names, k)
	}
	sort.Strings(names)
	ok := slices.Equal(names, []string{EnvAccessKey, EnvSecretKey}) || slices.Equal(names, []string{EnvAccessKey, EnvSecretKey, EnvSessionToken})
	if !ok || env[EnvAccessKey].IsZero() || env[EnvSecretKey].IsZero() {
		return credentials{}, fmt.Errorf("source credentials: the sealed env must hold %s and %s (and optionally %s)", EnvAccessKey, EnvSecretKey, EnvSessionToken)
	}
	return credentials{access: env[EnvAccessKey], secretKey: env[EnvSecretKey], token: env[EnvSessionToken]}, nil
}

func humanBytes(n int64) string {
	const unit = 1024
	if n < unit {
		return fmt.Sprintf("%d B", n)
	}
	div, exp := int64(unit), 0
	for m := n / unit; m >= unit; m /= unit {
		div *= unit
		exp++
	}
	return fmt.Sprintf("%.1f %ciB", float64(n)/float64(div), "KMGTPE"[exp])
}
