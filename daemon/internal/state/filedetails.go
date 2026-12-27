package state

// FileDetails says what happened to the extended attributes of a volume's
// files in a backup, restore, export, import or verification (docs/14 §9.12).
// Programs keep their own data there: a Bucket its content types, ETags and
// object metadata. The interface calls them file details.
type FileDetails struct {
	// Files are the files and folders whose details were kept.
	Files int64 `json:"files" jsonschema:"minimum=0"`
	// Skipped are files whose details weren't: the file changed or was
	// deleted meanwhile, or the disk can't hold them.
	Skipped int64 `json:"skipped,omitzero" jsonschema:"minimum=0"`
	// Missing: no details were kept at all, and why.
	Missing FileDetailsMissing `json:"missing,omitzero"`
}

func (d *FileDetails) validate(e *errs, p string) {
	if d == nil {
		return
	}
	if d.Files < 0 || d.Skipped < 0 {
		e.addf(p, "files and skipped must be >= 0")
	}
	if d.Missing != "" {
		e.check(p+".missing", d.Missing)
	}
}

// FileDetailsMissing is why a backup or copy has no file details.
type FileDetailsMissing string

// Reasons.
const (
	// DetailsUnavailable: this server couldn't read or set them.
	DetailsUnavailable FileDetailsMissing = "unavailable"
	// DetailsNotInBackup: the backup was made without them.
	DetailsNotInBackup FileDetailsMissing = "not_in_backup"
	// DetailsNotCopied: a copy of another platform's volume takes the files
	// without them.
	DetailsNotCopied FileDetailsMissing = "not_copied"
)

var fileDetailsMissing = []string{string(DetailsUnavailable), string(DetailsNotInBackup), string(DetailsNotCopied)}

// ProtocolSchema implements SchemaDescriber.
func (FileDetailsMissing) ProtocolSchema() ScalarSchema { return enumSchema(fileDetailsMissing) }

// Validate checks the value.
func (v FileDetailsMissing) Validate() error {
	return checkEnum("missing file details", string(v), fileDetailsMissing)
}
