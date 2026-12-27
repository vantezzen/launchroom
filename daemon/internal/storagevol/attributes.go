package storagevol

import (
	"bytes"
	"cmp"
	"errors"
	"strings"
)

// Extended attributes of a volume's files (docs/14 §9.12). Docker's archives
// leave them out, so the data helper reads and writes them next to the file
// stream, one line per file, in the order of the archive.

// Limits of one file's attributes. What a filesystem holds is mostly far
// less (ext4: 4 KiB); a file above them is counted as skipped.
const (
	MaxAttributes     = 256
	MaxAttributeBytes = 512 << 10
	maxAttributeName  = 255
	maxPath           = 4096
	maxPathPart       = 255
)

// Attribute is one extended attribute. Names and values are bytes, which
// JSON keeps as base64.
type Attribute struct {
	Name  []byte `json:"n"`
	Value []byte `json:"v,omitempty"`
}

// FileAttributes are the user.* attributes of one regular file or folder.
type FileAttributes struct {
	// Path is relative to the volume; "." is its own folder.
	Path   []byte `json:"p"`
	Folder bool   `json:"d,omitempty"`
	// Size and Modified (Unix seconds) tell whether the archive has the
	// same version of a file. A folder changes with every file in it.
	Size       int64       `json:"s,omitempty"`
	Modified   int64       `json:"t,omitempty"`
	Attributes []Attribute `json:"a"`
}

// AttributesDone is the result of reading or writing attributes.
type AttributesDone struct {
	// Files are the files and folders whose attributes were read or written.
	Files int64 `json:"files"`
	// Skipped are files that were gone or changed, or can't hold them.
	Skipped int64 `json:"skipped,omitempty"`
}

// KeepsAttribute reports whether an attribute belongs to the data: only what
// a program set itself. security.* and trusted.* grant rights.
func KeepsAttribute(name string) bool {
	return strings.HasPrefix(name, "user.") && len(name) > len("user.") && len(name) <= maxAttributeName && !strings.ContainsAny(name, "\x00=")
}

var errAttributes = errors.New("invalid file attributes")

// Validate checks one entry: a backup or an upload is untrusted input.
func (f FileAttributes) Validate() error {
	if !validPath(string(f.Path)) || f.Size < 0 || len(f.Attributes) == 0 || len(f.Attributes) > MaxAttributes {
		return errAttributes
	}
	total := 0
	seen := make(map[string]bool, len(f.Attributes))
	for _, a := range f.Attributes {
		if !KeepsAttribute(string(a.Name)) || seen[string(a.Name)] {
			return errAttributes
		}
		seen[string(a.Name)] = true
		total += len(a.Name) + len(a.Value)
	}
	if total > MaxAttributeBytes {
		return errAttributes
	}
	return nil
}

func validPath(p string) bool {
	if p == "." {
		return true
	}
	if p == "" || len(p) > maxPath || strings.ContainsRune(p, 0) {
		return false
	}
	for part := range strings.SplitSeq(p, "/") {
		if part == "" || part == "." || part == ".." || len(part) > maxPathPart {
			return false
		}
	}
	return true
}

// ComparePaths orders paths like a walk that sorts every folder by name:
// "a", "a/b", "a.b".
func ComparePaths(a, b []byte) int {
	if string(a) == "." || string(b) == "." {
		return cmp.Compare(boolInt(string(a) != "."), boolInt(string(b) != "."))
	}
	for {
		pa, ra, moreA := bytes.Cut(a, []byte("/"))
		pb, rb, moreB := bytes.Cut(b, []byte("/"))
		if c := bytes.Compare(pa, pb); c != 0 {
			return c
		}
		if !moreA || !moreB {
			return cmp.Compare(boolInt(moreA), boolInt(moreB))
		}
		a, b = ra, rb
	}
}

func boolInt(b bool) int {
	if b {
		return 1
	}
	return 0
}
