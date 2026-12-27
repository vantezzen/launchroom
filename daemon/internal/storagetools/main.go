//go:build linux

// Package storagetools is what runs inside the storage helpers (D170):
// probing, formatting and identifying disks, and copying, emptying and
// measuring volume folders. Data on a storage was written by services or, on
// a share, by other machines: nothing here follows a link or trusts a name.
package storagetools

import (
	"bufio"
	"context"
	"encoding/json"
	"errors"
	"io"
	"sync"

	"github.com/vantezzen/launchroom/daemon/internal/storagevol"
)

// output prints result lines (progress comes from another goroutine).
type output struct {
	mu sync.Mutex
	w  io.Writer
}

func (o *output) line(l storagevol.Line) {
	b, err := json.Marshal(l)
	if err != nil {
		return
	}
	o.mu.Lock()
	defer o.mu.Unlock()
	_, _ = o.w.Write(append(b, '\n'))
}

// Main runs one helper command and returns the exit code. A refusal is a
// result with exit code 0; an error is a line of its own with 1.
func Main(ctx context.Context, args []string, in io.Reader, w io.Writer) int {
	out := &output{w: w}
	l, err := run(ctx, args, in, out)
	if err != nil {
		out.line(storagevol.Line{Error: err.Error()})
		return 1
	}
	out.line(l)
	return 0
}

func run(ctx context.Context, args []string, in io.Reader, out *output) (storagevol.Line, error) {
	cmd, err := storagevol.ParseCommand(args)
	if err != nil {
		return storagevol.Line{}, err
	}
	switch cmd.Verb {
	case storagevol.VerbProbe:
		p, err := ProbeStorage(storagevol.Root)
		return storagevol.Line{Probe: p}, err
	case storagevol.VerbFormat:
		f, err := FormatDisk(ctx, storagevol.Device, cmd)
		return storagevol.Line{Format: f}, err
	case storagevol.VerbIdentify:
		id, err := IdentifyDisk(storagevol.Device, cmd.Disk)
		return storagevol.Line{Identity: id}, err
	case storagevol.VerbCopy:
		c, err := (&Copier{Source: storagevol.SourceMount, Target: storagevol.TargetMount, Pass: cmd.Pass, Fence: cmd.Fence, Progress: out.progress}).Run(ctx)
		return storagevol.Line{Copy: c}, err
	case storagevol.VerbEmpty:
		return storagevol.Line{Size: &storagevol.Size{}}, Empty(ctx, storagevol.TargetMount)
	case storagevol.VerbMeasure:
		s, err := Measure(ctx, storagevol.SourceMount)
		return storagevol.Line{Size: s}, err
	case storagevol.VerbSpeed:
		s, err := Speed(ctx, storagevol.TargetMount)
		return storagevol.Line{Speed: s}, err
	case storagevol.VerbReadAttributes:
		// Many short lines: buffered, and written out before the result.
		w := bufio.NewWriterSize(out.w, 256<<10)
		enc := json.NewEncoder(w)
		a, err := ReadAttributes(ctx, storagevol.SourceMount, func(f storagevol.FileAttributes) error {
			return enc.Encode(storagevol.Line{File: &f})
		})
		return storagevol.Line{Attributes: a}, errors.Join(err, w.Flush())
	case storagevol.VerbWriteAttributes:
		a, err := WriteAttributes(ctx, storagevol.TargetMount, in)
		return storagevol.Line{Attributes: a}, err
	case storagevol.VerbVerify:
		v, err := Verify(ctx, storagevol.SourceMount, in, out.progress)
		return storagevol.Line{Verified: v}, err
	case storagevol.VerbCheck:
		return storagevol.Line{Check: CheckShare(storagevol.TargetMount)}, nil
	case storagevol.VerbNone:
	}
	return storagevol.Line{}, errors.New("no command")
}
