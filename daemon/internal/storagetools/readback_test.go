//go:build linux

package storagetools

import (
	"bytes"
	"context"
	"crypto/rand"
	"fmt"
	"os"
	"path/filepath"
	"strings"
	"testing"
	"time"

	"golang.org/x/sys/unix"

	"github.com/vantezzen/launchroom/daemon/internal/state"
	"github.com/vantezzen/launchroom/daemon/internal/storagevol"
)

func (p *pair) copier(pass state.VolumeCopyPass) *Copier {
	zero := int64(0)
	return &Copier{Source: p.src, Target: p.dst, Pass: pass, Reserve: &zero}
}

func randomBytes(n int) []byte {
	b := make([]byte, n)
	_, _ = rand.Read(b)
	return b
}

// leftovers are names in the target that were never put in place.
func (p *pair) leftovers() (out []string) {
	must(p.t, filepath.WalkDir(p.dst, func(f string, _ os.DirEntry, err error) error {
		if strings.HasPrefix(filepath.Base(f), tempPrefix) {
			out = append(out, f)
		}
		return err
	}))
	return out
}

const holeBytes = 4 << 20

// TestReadBackNotices damages the copy on the disk after it was written.
func TestReadBackNotices(t *testing.T) {
	open := func(path string, f func(*os.File, int64) error) error {
		file, err := os.OpenFile(path, os.O_RDWR, 0)
		if err != nil {
			return err
		}
		defer func() { _ = file.Close() }()
		st, err := file.Stat()
		if err != nil {
			return err
		}
		return f(file, st.Size())
	}
	for name, damage := range map[string]func(path string) error{
		"zeroed end": func(p string) error {
			return open(p, func(f *os.File, size int64) error {
				_, err := f.WriteAt(make([]byte, size-holeBytes)[:(size-holeBytes)/2], (size-holeBytes)/2)
				return err
			})
		},
		"end is a hole": func(p string) error {
			return open(p, func(f *os.File, size int64) error {
				if err := f.Truncate((size - holeBytes) / 2); err != nil {
					return err
				}
				return f.Truncate(size)
			})
		},
		"hole": func(p string) error {
			return open(p, func(f *os.File, size int64) error {
				return unix.Fallocate(int(f.Fd()), unix.FALLOC_FL_PUNCH_HOLE|unix.FALLOC_FL_KEEP_SIZE, 4096, (size-holeBytes)/2)
			})
		},
		"one bit": func(p string) error {
			return open(p, func(f *os.File, size int64) error {
				b := make([]byte, 1)
				at := (size - holeBytes) / 2
				if _, err := f.ReadAt(b, at); err != nil {
					return err
				}
				b[0] ^= 1
				_, err := f.WriteAt(b, at)
				return err
			})
		},
		"one byte in a hole": func(p string) error {
			return open(p, func(f *os.File, size int64) error {
				_, err := f.WriteAt([]byte{1}, size-holeBytes/2)
				return err
			})
		},
		"cut off": func(p string) error { return os.Truncate(p, 10) },
	} {
		for _, size := range []int{20_000, 40 << 20} {
			for _, pass := range []state.VolumeCopyPass{state.CopyLive, state.CopyFinal} {
				for _, always := range []bool{false, true} {
					t.Run(fmt.Sprintf("%s/%d/%s/always=%t", name, size, pass, always), func(t *testing.T) {
						p := newPair(t)
						want := randomBytes(size)
						f := p.write("db/file", string(want))
						// The end is a hole in every source.
						must(t, os.Truncate(f, int64(size+holeBytes)))
						want = append(want, make([]byte, holeBytes)...)
						p.damaged(t, pass, always, damage, want)
					})
				}
			}
		}
	}
}

func (p *pair) damaged(t *testing.T, pass state.VolumeCopyPass, always bool, damage func(string) error, want []byte) {
	t.Helper()
	for i := range 30 {
		p.write(fmt.Sprintf("db/other-%d", i), "fine")
	}
	c, done := p.copier(pass), 0
	c.wrote = func(dir int, name string) {
		path := fmt.Sprintf("/proc/self/fd/%d/%s", dir, name)
		if st, err := os.Stat(path); err != nil || st.Size() < 100 || done > 0 && !always {
			return
		}
		done++
		must(t, damage(path))
	}
	out, err := c.Run(context.Background())
	must(t, err)
	if left := p.leftovers(); len(left) != 0 {
		t.Errorf("left behind: %v", left)
	}
	if always {
		if done != 2 || out.Verified || out.Refusal != state.CopyTargetDiffers {
			t.Fatalf("damaged %d times: %+v", done, out)
		}
		if _, err := os.Stat(filepath.Join(p.dst, "db/file")); err == nil {
			t.Error("the damaged copy got its name")
		}
		return
	}
	if done != 1 || out.Refusal != "" || out.Verified != (pass == state.CopyFinal) || len(out.Details) != 1 {
		t.Fatalf("damaged %d times: %+v", done, out)
	}
	if p.read("db/file") != string(want) {
		t.Fatal("the second copy differs too")
	}
}

// A copy that ends at any moment leaves nothing under a real name whose
// content wasn't read back.
func TestReadBackInterrupted(t *testing.T) {
	for stop := range 20 {
		p := newPair(t)
		for i := range 60 {
			p.write(fmt.Sprintf("d%d/f%d", i%7, i), strings.Repeat("x", 1+i*997))
		}
		ctx, cancel := context.WithCancel(context.Background())
		c, n := p.copier(state.CopyLive), 0
		c.wrote = func(dir int, name string) {
			if n++; n < stop {
				return
			}
			// Everything from here on would be lost.
			_ = os.Truncate(fmt.Sprintf("/proc/self/fd/%d/%s", dir, name), 0)
			cancel()
		}
		if _, err := c.Run(ctx); err == nil {
			t.Fatal("went on")
		}
		cancel()
		must(t, filepath.WalkDir(p.dst, func(f string, d os.DirEntry, err error) error {
			if err != nil || d.IsDir() {
				return err
			}
			rel, _ := filepath.Rel(p.dst, f)
			want, err := os.ReadFile(filepath.Join(p.src, rel)) //nolint:gosec // test folder
			if err != nil || p.read(rel) != string(want) {
				t.Errorf("%s is in place and wrong (%v)", rel, err)
			}
			return nil
		}))
		p.verified(p.run(state.CopyFinal, time.Time{}))
	}
}

// Hard links, folder times and the order of a batch survive a file that had
// to be copied again.
func TestReadBackHardLinks(t *testing.T) {
	p := newPair(t)
	one := p.write("a/one", string(randomBytes(5000)))
	old := time.Date(2003, 1, 1, 0, 0, 0, 0, time.UTC)
	for i := range 40 {
		f := filepath.Join(p.src, fmt.Sprintf("b%d/link", i))
		must(t, os.MkdirAll(filepath.Dir(f), 0o750), os.Link(one, f), os.Chtimes(filepath.Dir(f), old, old))
	}
	c, done := p.copier(state.CopyFinal), false
	c.wrote = func(dir int, name string) {
		if !done {
			done = true
			must(t, os.Truncate(fmt.Sprintf("/proc/self/fd/%d/%s", dir, name), 0))
		}
	}
	out, err := c.Run(context.Background())
	must(t, err)
	p.verified(out)
	a, err := os.Stat(filepath.Join(p.dst, "a/one"))
	must(t, err)
	for i := range 40 {
		b, err := os.Stat(filepath.Join(p.dst, fmt.Sprintf("b%d/link", i)))
		must(t, err)
		if !os.SameFile(a, b) {
			t.Fatal("a hard link became a file")
		}
	}
}

// More files, folders and bytes than one batch holds, and the progress ends
// at the size of the source.
func TestReadBackBatches(t *testing.T) {
	p := newPair(t)
	for i := range 2500 {
		p.write(fmt.Sprintf("d%d/e%d/f%d", i%3, i%400, i), strings.Repeat("y", i%5000))
	}
	p.write("big", string(randomBytes(90<<20)))
	c := p.copier(state.CopyFinal)
	var last state.CopyProgress
	c.Progress = func(s state.CopyProgress) { last = s }
	out, err := c.Run(context.Background())
	must(t, err)
	p.verified(out)
	if c.done > out.SourceBytes || c.done < out.SourceBytes*99/100 {
		t.Errorf("progress ends at %d of %d", c.done, out.SourceBytes)
	}
	if last.DoneBytes > last.TotalBytes {
		t.Errorf("%+v", last)
	}
	for _, f := range []string{"big", "d1/e1/f1", "d0/e99/f2499"} {
		want, err := os.ReadFile(filepath.Join(p.src, f)) //nolint:gosec // test folder
		must(t, err)
		if !bytes.Equal([]byte(p.read(f)), want) {
			t.Errorf("%s differs", f)
		}
	}
}

func TestContentDigest(t *testing.T) {
	c := storagevol.NewContent()
	sum := func(size int64, parts ...any) [32]byte {
		c.Reset()
		for i := 0; i < len(parts); i += 2 {
			c.Add(int64(parts[i].(int)), parts[i+1].([]byte))
		}
		return c.Sum(size)
	}
	b := randomBytes(3 << 20)
	copy(b[1<<20:2<<20], make([]byte, 1<<20))
	whole := sum(3<<20, 0, b)
	if whole != sum(3<<20, 0, b[:1<<20], 2<<20, b[2<<20:]) {
		t.Error("a hole isn't the same as zeros")
	}
	if whole != sum(3<<20, 0, b[:777], 777, b[777:]) {
		t.Error("the size of the reads counts")
	}
	if whole == sum(3<<20, 0, b[:1<<20], (2<<20)-4096, b[2<<20:]) || whole == sum(3<<20, 0, b[:1<<20]) || whole == sum(3<<20+1, 0, b) {
		t.Error("a difference isn't seen")
	}
}
