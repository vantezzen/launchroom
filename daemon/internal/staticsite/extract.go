package staticsite

import (
	"archive/tar"
	"compress/gzip"
	"errors"
	"fmt"
	"io"
	"io/fs"
	"os"
	"path"
	"path/filepath"
	"strings"

	"github.com/klauspost/compress/zstd"

	"github.com/vantezzen/launchroom/daemon/internal/state"
)

// Errors of an extraction; failureOf maps them to a StaticSiteFailure.
var (
	errTooLarge     = errors.New("the build output is larger than 1 GiB")
	errTooManyFiles = errors.New("the build output has more than 100,000 files")
	errDisk         = errors.New("not enough free disk for the files")
	errNoRoot       = errors.New("the image has no such folder")
)

// limits bound one extraction.
type limits struct {
	MaxBytes int64
	MaxFiles int
	// Free is called after every diskCheckEvery bytes written (files and
	// compressed copies); a non-nil error (errDisk) stops the copy.
	Free func() error
}

// diskCheckEvery is how often an extraction looks at the free disk.
const diskCheckEvery = 32 << 20

// counts are what an extraction wrote.
type counts struct {
	Files   int
	Bytes   int64
	Skipped int // symlinks, devices and hidden files left out
	written int64
	checked int64
}

func (c *counts) wrote(n int64, lim limits) error {
	c.written += n
	if lim.Free != nil && c.written-c.checked >= diskCheckEvery {
		c.checked = c.written
		return lim.Free()
	}
	return nil
}

// extract writes the tar stream of a folder (Docker's archive of root:
// every entry starts with root's base name) into dst, which must exist and
// be empty. Only folders and regular files are written, with the archive's
// modification times (so every edge serves the same Last-Modified and ETag);
// symlinks, devices and the files Railpack's own server hides (.git, .env*)
// are left out; hard links become links to the file already written. Every
// name is checked: no absolute paths, no ".." and nothing outside dst.
func extract(r io.Reader, dst string, lim limits) (counts, error) {
	var c counts
	tr := tar.NewReader(r)
	top := ""
	seen := map[string]bool{}
	for {
		hdr, err := tr.Next()
		if errors.Is(err, io.EOF) {
			break
		}
		if err != nil {
			return c, fmt.Errorf("read the archive: %w", err)
		}
		rel, ok := entryPath(hdr.Name, &top)
		if !ok {
			return c, fmt.Errorf("the archive has an unsafe name %q", state.Clip(hdr.Name, 128))
		}
		if rel == "" {
			continue // the folder itself
		}
		if hidden(rel) {
			c.Skipped++
			continue
		}
		target := filepath.Join(dst, filepath.FromSlash(rel))
		switch hdr.Typeflag {
		case tar.TypeDir:
			if err := os.MkdirAll(target, 0o755); err != nil { //nolint:gosec // served by Caddy, readable by design
				return c, err
			}
		case tar.TypeReg:
			if c.Files++; c.Files > lim.MaxFiles {
				return c, errTooManyFiles
			}
			if c.Bytes += hdr.Size; c.Bytes > lim.MaxBytes {
				return c, errTooLarge
			}
			if err := os.MkdirAll(filepath.Dir(target), 0o755); err != nil { //nolint:gosec // see above
				return c, err
			}
			if err := writeFile(target, tr, hdr.Size); err != nil {
				return c, err
			}
			if err := os.Chtimes(target, hdr.ModTime, hdr.ModTime); err != nil {
				return c, err
			}
			seen[rel] = true
			if err := c.wrote(hdr.Size, lim); err != nil {
				return c, err
			}
		case tar.TypeLink:
			linked, ok := entryPath(hdr.Linkname, &top)
			if !ok || !seen[linked] {
				c.Skipped++
				continue
			}
			if c.Files++; c.Files > lim.MaxFiles {
				return c, errTooManyFiles
			}
			if err := os.MkdirAll(filepath.Dir(target), 0o755); err != nil { //nolint:gosec // see above
				return c, err
			}
			if err := os.Link(filepath.Join(dst, filepath.FromSlash(linked)), target); err != nil {
				return c, err
			}
			seen[rel] = true
		default:
			// Symlinks could point anywhere on the edge; devices and pipes
			// are no site content.
			c.Skipped++
		}
	}
	if top == "" {
		return c, errNoRoot
	}
	return c, nil
}

// entryPath strips the archive's top folder from name and checks it. top
// is set from the first entry.
func entryPath(name string, top *string) (string, bool) {
	name = strings.TrimSuffix(name, "/")
	if name == "" || strings.HasPrefix(name, "/") || strings.Contains(name, "\\") {
		return "", false
	}
	for _, seg := range strings.Split(name, "/") {
		if seg == "" || seg == "." || seg == ".." {
			return "", false
		}
	}
	first, rest, _ := strings.Cut(name, "/")
	if *top == "" {
		*top = first
	}
	if first != *top {
		return "", false
	}
	if rest != "" && path.Clean(rest) != rest {
		return "", false
	}
	return rest, true
}

// hidden are the files Railpack's static server hides: .git and .env*.
func hidden(rel string) bool {
	for _, seg := range strings.Split(rel, "/") {
		if seg == ".git" || strings.HasPrefix(seg, ".env") {
			return true
		}
	}
	return false
}

func writeFile(target string, r io.Reader, size int64) error {
	f, err := os.OpenFile(target, os.O_WRONLY|os.O_CREATE|os.O_EXCL, 0o644) //nolint:gosec // served by Caddy, readable by design
	if err != nil {
		return err
	}
	if _, err := io.CopyN(f, r, size); err != nil {
		_ = f.Close()
		return fmt.Errorf("write %s: %w", filepath.Base(target), err)
	}
	return f.Close()
}

// compressible are the file types worth a compressed copy (text and a few
// binary formats browsers fetch uncompressed otherwise).
var compressible = map[string]bool{
	".html": true, ".htm": true, ".css": true, ".js": true, ".mjs": true, ".cjs": true, ".json": true,
	".map": true, ".svg": true, ".xml": true, ".txt": true, ".md": true, ".wasm": true, ".ico": true,
	".webmanifest": true, ".ttf": true, ".otf": true, ".eot": true, ".csv": true, ".rss": true,
	".atom": true, ".yaml": true, ".yml": true,
}

// Compressed copies are made for files of this size; a copy is kept when it
// saves at least a tenth.
const (
	minCompress = 256
	maxCompress = 32 << 20
)

// precompress writes .zst and .gz copies next to the compressible files
// of dir (Caddy's file_server serves them to clients that accept them, with
// the original's type). It never replaces a copy the build brought itself.
func precompress(dir string, c *counts, lim limits) error {
	enc, err := zstd.NewWriter(nil, zstd.WithEncoderLevel(zstd.SpeedBestCompression), zstd.WithEncoderConcurrency(1))
	if err != nil {
		return err
	}
	defer func() { _ = enc.Close() }()
	root, err := os.OpenRoot(dir)
	if err != nil {
		return err
	}
	defer func() { _ = root.Close() }()
	return fs.WalkDir(root.FS(), ".", func(p string, d fs.DirEntry, err error) error {
		if err != nil || d.IsDir() || !compressible[strings.ToLower(path.Ext(p))] {
			return err
		}
		info, err := d.Info()
		if err != nil || !info.Mode().IsRegular() || info.Size() < minCompress || info.Size() > maxCompress {
			return err
		}
		raw, err := root.ReadFile(p)
		if err != nil {
			return err
		}
		for _, v := range []struct {
			ext string
			enc func([]byte) ([]byte, error)
		}{
			{".zst", func(b []byte) ([]byte, error) { return enc.EncodeAll(b, nil), nil }},
			{".gz", gzipBytes},
		} {
			out := p + v.ext
			if _, err := root.Lstat(out); err == nil {
				continue
			}
			z, err := v.enc(raw)
			if err != nil {
				return err
			}
			if int64(len(z)) > info.Size()*9/10 {
				continue
			}
			if err := root.WriteFile(out, z, 0o644); err != nil {
				return err
			}
			if err := root.Chtimes(out, info.ModTime(), info.ModTime()); err != nil {
				return err
			}
			if err := c.wrote(int64(len(z)), lim); err != nil {
				return err
			}
		}
		return nil
	})
}

func gzipBytes(b []byte) ([]byte, error) {
	var buf strings.Builder
	w, err := gzip.NewWriterLevel(&buf, gzip.BestCompression)
	if err != nil {
		return nil, err
	}
	if _, err := w.Write(b); err != nil {
		return nil, err
	}
	if err := w.Close(); err != nil {
		return nil, err
	}
	return []byte(buf.String()), nil
}
