package storage

import (
	"context"
	"errors"
	"io"
	"time"

	"github.com/vantezzen/launchroom/daemon/internal/docker"
	"github.com/vantezzen/launchroom/daemon/internal/storagevol"
)

// Extended attributes of a volume's files, for backups, restores, exports
// and imports (docs/14 §9.12). They work for every service volume, also on
// Docker's own disk and on a server that can't have storages.

const (
	attributesPrepare = 2 * time.Minute
	attributesTimeout = time.Hour
)

// PrepareAttributes makes sure the helper can run, before a service is
// paused for it.
func (m *Manager) PrepareAttributes(ctx context.Context) error {
	r, ok := m.o.Tools.(interface{ Prepare(context.Context) error })
	if !ok {
		return nil
	}
	ctx, cancel := context.WithTimeout(ctx, attributesPrepare)
	defer cancel()
	done := make(chan error, 1)
	go func() { done <- r.Prepare(ctx) }()
	select {
	case err := <-done:
		return err
	case <-ctx.Done(): // another pull may hold the lock for longer
		return errors.New("the storage tools image isn't here yet")
	}
}

// ReadAttributes calls file with the attributes of the volume's files, in
// the order of its archive.
func (m *Manager) ReadAttributes(ctx context.Context, v docker.Volume, file func(storagevol.FileAttributes) error) (storagevol.AttributesDone, error) {
	ctx, cancel := context.WithTimeout(ctx, attributesTimeout)
	defer cancel()
	return m.attributes(ctx, storagevol.Helper{
		Command: storagevol.Command{Verb: storagevol.VerbReadAttributes}, Source: &storagevol.Place{Name: v.Name, Storage: v.Storage()},
	}, nil, func(l storagevol.Line) error {
		if l.File == nil {
			return storagevol.ErrNoResult
		}
		if err := l.File.Validate(); err != nil {
			return err
		}
		return file(*l.File)
	})
}

func noLines(storagevol.Line) error { return storagevol.ErrNoResult }

func (m *Manager) attributes(ctx context.Context, h storagevol.Helper, in io.Reader, each func(storagevol.Line) error) (storagevol.AttributesDone, error) {
	l, err := m.attached(ctx, h, in, each)
	if err != nil {
		return storagevol.AttributesDone{}, err
	}
	if l.Attributes == nil {
		return storagevol.AttributesDone{}, storagevol.ErrNoResult
	}
	return *l.Attributes, nil
}

// WriteAttributes sets the attributes of a list on the volume's files.
// Nothing else may use the volume.
func (m *Manager) WriteAttributes(ctx context.Context, v docker.Volume, list io.Reader) (storagevol.AttributesDone, error) {
	if !m.take(v.Name) {
		return storagevol.AttributesDone{}, errBeingWritten
	}
	defer m.released(v.Name)
	defer m.writeInto(v.Name)()
	ctx, cancel := context.WithTimeout(ctx, attributesTimeout)
	defer cancel()
	return m.attributes(ctx, storagevol.Helper{
		Command: storagevol.Command{Verb: storagevol.VerbWriteAttributes}, Target: &storagevol.Place{Name: v.Name, Storage: v.Storage()},
	}, list, noLines)
}

// VerifyVolume reads the files of a list (storagevol.FileContent, one JSON
// entry per line) back from the volume's disk. progress gets the bytes read.
func (m *Manager) VerifyVolume(ctx context.Context, v docker.Volume, list io.Reader, progress func(int64)) (storagevol.Verified, error) {
	l, err := m.attached(ctx, storagevol.Helper{
		Command: storagevol.Command{Verb: storagevol.VerbVerify}, Source: &storagevol.Place{Name: v.Name, Storage: v.Storage()},
	}, list, func(l storagevol.Line) error {
		if l.Progress == nil {
			return storagevol.ErrNoResult
		}
		progress(l.Progress.DoneBytes)
		return nil
	})
	if err != nil {
		return storagevol.Verified{}, err
	}
	if l.Verified == nil {
		return storagevol.Verified{}, storagevol.ErrNoResult
	}
	return *l.Verified, nil
}
