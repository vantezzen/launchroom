package backup

import (
	"archive/tar"
	"bufio"
	"compress/gzip"
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"maps"
	"os"
	"slices"
	"strings"

	"github.com/vantezzen/launchroom/daemon/internal/docker"
	"github.com/vantezzen/launchroom/daemon/internal/state"
	"github.com/vantezzen/launchroom/daemon/internal/storagevol"
)

// Extended attributes (docs/14 §9.12). Docker's archives leave them out, so a
// helper lists them and they join the tar as the usual PAX records
// (SCHILY.xattr.user.…): a snapshot stays one volume.tar that any launchroomd
// can restore. On the way back they are set after the files are there.

// Attributes reads and sets the extended attributes of a volume's files.
type Attributes interface {
	// PrepareAttributes makes sure it can, before a service is paused.
	PrepareAttributes(ctx context.Context) error
	// ReadAttributes calls file in the order of the volume's archive.
	ReadAttributes(ctx context.Context, v docker.Volume, file func(storagevol.FileAttributes) error) (storagevol.AttributesDone, error)
	// WriteAttributes sets a list, one JSON entry per line.
	WriteAttributes(ctx context.Context, v docker.Volume, list io.Reader) (storagevol.AttributesDone, error)
	// VerifyVolume reads the files of a list (storagevol.FileContent) back
	// from the disk and compares them.
	VerifyVolume(ctx context.Context, v docker.Volume, list io.Reader, progress func(int64)) (storagevol.Verified, error)
}

// detailsTag marks snapshots whose attributes were read, also when no file
// had any.
const detailsTag state.BackupTag = "details:v1"

const (
	xattrRecord = "SCHILY.xattr."
	// maxFileList bounds the list on launchroomd's disk (compressed).
	maxFileList = 2 << 30
)

var (
	errNoAttributes = errors.New("this server has no storage tools")
	errFileList     = errors.New("the list of file details is too long")
)

// fileList is a list about a volume's files on disk, compressed and without
// a name: a million objects don't fit into memory, and nothing is left behind.
type fileList struct {
	f     *os.File
	buf   *bufio.Writer
	gz    *gzip.Writer
	enc   *json.Encoder
	files int64
	size  int64
}

func (e *Engine) newFileList() (*fileList, error) {
	if err := os.MkdirAll(e.o.TransferDir, 0o700); err != nil {
		return nil, err
	}
	f, err := os.CreateTemp(e.o.TransferDir, "details-*")
	if err != nil {
		return nil, err
	}
	if err := os.Remove(f.Name()); err != nil {
		_ = f.Close()
		return nil, err
	}
	l := &fileList{f: f}
	l.buf = bufio.NewWriterSize(writerFunc(func(p []byte) (int, error) {
		if l.size += int64(len(p)); l.size > maxFileList {
			return 0, errFileList
		}
		return f.Write(p)
	}), 64<<10)
	l.gz, _ = gzip.NewWriterLevel(l.buf, gzip.BestSpeed) // the level is valid
	l.enc = json.NewEncoder(l.gz)
	return l, nil
}

type writerFunc func([]byte) (int, error)

func (f writerFunc) Write(p []byte) (int, error) { return f(p) }

func (l *fileList) add(entry any) error {
	l.files++
	return l.enc.Encode(entry)
}

// reader ends the writing and reads the list from its start.
func (l *fileList) reader() (io.Reader, error) {
	if l.gz != nil {
		if err := errors.Join(l.gz.Close(), l.buf.Flush()); err != nil {
			return nil, err
		}
		l.gz = nil
	}
	if _, err := l.f.Seek(0, io.SeekStart); err != nil {
		return nil, err
	}
	return gzip.NewReader(bufio.NewReaderSize(l.f, 64<<10))
}

func (l *fileList) close() {
	if l != nil {
		_ = l.f.Close()
	}
}

// prepareDetails says whether details can be read or set, and logs why not.
// A backup never fails because of it.
func (e *Engine) prepareDetails(ctx context.Context) error {
	if e.o.Attributes == nil {
		return errNoAttributes
	}
	return e.o.Attributes.PrepareAttributes(ctx)
}

// readDetails lists the attributes of a volume that is about to be read.
// Without them it returns no list and says so in the log and the result.
func (e *Engine) readDetails(ctx context.Context, vol docker.Volume, prepared error, logf Logf) (*fileList, *state.FileDetails) {
	without := func(err error) (*fileList, *state.FileDetails) {
		logf("Continuing without file details (content types and other data programs attach to files): %v", err)
		return nil, &state.FileDetails{Missing: state.DetailsUnavailable}
	}
	if prepared != nil {
		return without(prepared)
	}
	l, err := e.newFileList()
	if err != nil {
		return without(err)
	}
	done, err := e.o.Attributes.ReadAttributes(ctx, vol, func(f storagevol.FileAttributes) error { return l.add(f) })
	if err != nil {
		l.close()
		return without(err)
	}
	return l, &state.FileDetails{Skipped: done.Skipped}
}

// writeDetails sets the attributes a restored or imported volume had. The
// files are there already, so trouble is reported and fails nothing. No
// container may use the volume, launchroom's own helper included.
func (e *Engine) writeDetails(ctx context.Context, vol docker.Volume, c *attributeCollector, logf Logf) (*state.FileDetails, error) {
	if c.valid == 0 {
		d := &state.FileDetails{Skipped: c.skipped}
		logDetails(d, logf)
		return d, nil
	}
	without := func(err error) (*state.FileDetails, error) {
		if ctx.Err() != nil {
			return nil, ctx.Err()
		}
		logf("The files are restored, but not their details (content types and other data programs attach to files): %v", err)
		return &state.FileDetails{Skipped: c.skipped + c.valid, Missing: state.DetailsUnavailable}, nil
	}
	if c.err != nil {
		return without(c.err)
	}
	if err := e.prepareDetails(ctx); err != nil {
		return without(err)
	}
	r, err := c.list.reader()
	if err != nil {
		return without(err)
	}
	done, err := e.o.Attributes.WriteAttributes(ctx, vol, r)
	if err != nil {
		return without(err)
	}
	d := &state.FileDetails{Files: done.Files, Skipped: c.skipped + done.Skipped}
	logDetails(d, logf)
	return d, nil
}

func logDetails(d *state.FileDetails, logf Logf) {
	if d.Files > 0 {
		logf("Kept the details of %d files", d.Files)
	}
	if d.Skipped > 0 {
		logf("The details of %d files weren't kept: they changed meanwhile, or the disk can't hold them", d.Skipped)
	}
}

// attributeCollector takes the attributes out of a tar that is being
// restored or imported, which is untrusted. A nil collector ignores them.
type attributeCollector struct {
	list    *fileList // nil: only counted
	valid   int64
	skipped int64
	err     error // the list couldn't be kept
}

func (e *Engine) collectAttributes() *attributeCollector {
	l, err := e.newFileList()
	return &attributeCollector{list: l, err: err}
}

func (c *attributeCollector) close() { c.list.close() }

// take keeps the valid user.* attributes of one entry; rel is its clean path
// in the volume.
func (c *attributeCollector) take(rel string, h *tar.Header) {
	if c == nil {
		return
	}
	as := userAttributes(h)
	if len(as) == 0 {
		return
	}
	f := storagevol.FileAttributes{Path: []byte(rel), Folder: h.Typeflag == tar.TypeDir, Attributes: as}
	if f.Validate() != nil {
		c.skipped++
		return
	}
	c.valid++
	if c.list != nil && c.err == nil {
		c.err = c.list.add(f)
	}
}

// userAttributes are the user.* attributes a tar entry carries, sorted.
func userAttributes(h *tar.Header) []storagevol.Attribute {
	var out []storagevol.Attribute
	for _, k := range slices.Sorted(maps.Keys(h.PAXRecords)) {
		if n, ok := strings.CutPrefix(k, xattrRecord); ok && storagevol.KeepsAttribute(n) {
			out = append(out, storagevol.Attribute{Name: []byte(n), Value: []byte(h.PAXRecords[k])})
		}
	}
	return out
}

func setUserAttributes(h *tar.Header, as []storagevol.Attribute) {
	if len(as) == 0 {
		return
	}
	h.Format = tar.FormatPAX
	if h.PAXRecords = maps.Clone(h.PAXRecords); h.PAXRecords == nil {
		h.PAXRecords = map[string]string{}
	}
	for _, a := range as {
		h.PAXRecords[xattrRecord+string(a.Name)] = string(a.Value)
	}
}

// attributeJoin gives the entries of a volume's tar their attributes. Both
// are sorted the same way, so one pass is enough.
type attributeJoin struct {
	dec     *json.Decoder
	next    *storagevol.FileAttributes
	ended   bool
	joined  int64
	skipped int64
}

func newAttributeJoin(l *fileList) (*attributeJoin, error) {
	r, err := l.reader()
	if err != nil {
		return nil, err
	}
	return &attributeJoin{dec: json.NewDecoder(r)}, nil
}

func (j *attributeJoin) peek() (*storagevol.FileAttributes, error) {
	if j.next == nil && !j.ended {
		f := &storagevol.FileAttributes{}
		switch err := j.dec.Decode(f); {
		case errors.Is(err, io.EOF):
			j.ended = true
		case err != nil:
			return nil, fmt.Errorf("backup: reading the file details: %w", err)
		default:
			j.next = f
		}
	}
	return j.next, nil
}

// of returns the attributes of an entry ("data/…"). A file that changed
// since the list was read gets none: an old ETag on new content is wrong.
func (j *attributeJoin) of(name string, h *tar.Header) ([]storagevol.Attribute, error) {
	rel := []byte(inVolume(name))
	for {
		f, err := j.peek()
		if err != nil || f == nil {
			return nil, err
		}
		c := storagevol.ComparePaths(f.Path, rel)
		if c > 0 {
			return nil, nil
		}
		j.next = nil
		if c < 0 {
			j.skipped++ // deleted since
			continue
		}
		switch h.Typeflag {
		case tar.TypeLink: // the attributes came with the file's first name
			return nil, nil
		case tar.TypeDir:
			if f.Folder {
				j.joined++
				return f.Attributes, nil
			}
		case tar.TypeReg:
			if !f.Folder && f.Size == h.Size && f.Modified == h.ModTime.Unix() {
				j.joined++
				return f.Attributes, nil
			}
		}
		j.skipped++
		return nil, nil
	}
}

// finish counts what is left of the list and completes the result.
func (j *attributeJoin) finish(d *state.FileDetails, logf Logf) error {
	for {
		f, err := j.peek()
		if err != nil {
			return err
		}
		if f == nil {
			break
		}
		j.next = nil
		j.skipped++
	}
	d.Files, d.Skipped = j.joined, d.Skipped+j.skipped
	logDetails(d, logf)
	return nil
}

// inVolume is an archive name ("data", "data/a") relative to the volume.
func inVolume(clean string) string {
	if clean == "data" {
		return "."
	}
	return strings.TrimPrefix(clean, "data/")
}

// copyVolumeTar copies a volume's tar with the attributes of list. Without
// any, the stream stays as Docker wrote it.
func copyVolumeTar(dst io.Writer, src io.Reader, list *fileList, d *state.FileDetails, logf Logf) error {
	if list == nil || list.files == 0 {
		_, err := io.Copy(dst, src)
		return err
	}
	j, err := newAttributeJoin(list)
	if err != nil {
		return err
	}
	if err := joinVolumeTar(dst, src, j); err != nil {
		return err
	}
	return j.finish(d, logf)
}

// joinVolumeTar copies a volume's tar and adds the attributes.
func joinVolumeTar(dst io.Writer, src io.Reader, j *attributeJoin) error {
	tr, tw := tar.NewReader(src), tar.NewWriter(dst)
	for {
		h, err := tr.Next()
		if errors.Is(err, io.EOF) {
			break
		}
		if err != nil {
			return err
		}
		name, ok := volumeEntryName(h.Name)
		if !ok {
			return fmt.Errorf("unexpected entry %q", state.Clip(h.Name, 96))
		}
		as, err := j.of(name, h)
		if err != nil {
			return err
		}
		setUserAttributes(h, as)
		if err := tw.WriteHeader(h); err != nil {
			return err
		}
		if _, err := io.Copy(tw, tr); err != nil { //nolint:gosec // a volume's own files, not an archive bomb
			return err
		}
	}
	if err := tw.Close(); err != nil {
		return err
	}
	_, err := io.Copy(io.Discard, src)
	return err
}
