package state

// ---- Streams: volume copies that pass through the dashboard (docs/14 §12) ----
//
// The source uploads chunks in order, the target reads and acknowledges
// them, and the dashboard keeps only a window of them:
//
//	PUT  transfers/{id}/chunks/{n}            204; 409 n isn't the next one; 422 n was
//	                                          stored with another digest; 429 the window is full
//	PUT  transfers/{id}/chunks/{n}?sha256=…   without a body: 204 when chunk n was stored
//	                                          with this digest, else 422 (409 not stored)
//	GET  transfers/{id}/chunks/{n}            200 signed bytes; 425 not there yet
//	POST transfers/{id}/ack                   204 (TransferAck)
//	GET  transfers/{id}/stream                200 signed TransferStream

// Kinds of the stream documents.
const (
	KindTransferAck    = "TransferAck"
	KindTransferStream = "TransferStream"
)

// TransferStreamRef is the stream a volume_import reads while the
// volume_export of another server writes it.
type TransferStreamRef struct {
	ID         TransferID `json:"id"`
	ChunkBytes int64      `json:"chunkBytes" jsonschema:"minimum=1048576,maximum=33554432"`
	// ExpectBytes is the size of the source's data as last measured. The
	// import refuses to start without room for it.
	ExpectBytes int64 `json:"expectBytes" jsonschema:"minimum=0,maximum=1099511627776"`
}

func (t *TransferStreamRef) validate(e *errs, p string) {
	e.check(p+".id", t.ID)
	if t.ChunkBytes < MinTransferChunk || t.ChunkBytes > MaxTransferChunk {
		e.addf(p+".chunkBytes", "must be between 1 MiB and 32 MiB")
	}
	if t.ExpectBytes < 0 || t.ExpectBytes > MaxTransferBytes {
		e.addf(p+".expectBytes", "must be between 0 and 1 TiB")
	}
}

// TransferAck says that the target has written every chunk below Next. The
// dashboard deletes them. The first one of an attempt has Next 0: with a
// higher Attempt than before, the stream starts over.
type TransferAck struct {
	TypeMeta
	Next int `json:"next" jsonschema:"minimum=0"`
	// Attempt is the import task's attempt.
	Attempt int `json:"attempt" jsonschema:"minimum=1"`
}

// Validate checks the document.
func (a *TransferAck) Validate() error {
	var e errs
	a.check(&e, KindTransferAck)
	if a.Next < 0 {
		e.addf("next", "must be >= 0")
	}
	if a.Attempt < 1 {
		e.addf("attempt", "must be >= 1")
	}
	return e.err()
}

// TransferStreamState is how far a stream is.
type TransferStreamState string

// Stream states.
const (
	StreamOpen TransferStreamState = "open"
	// StreamComplete: the export succeeded; the totals are its result's.
	StreamComplete TransferStreamState = "complete"
	StreamFailed   TransferStreamState = "failed"
)

var transferStreamStates = []string{string(StreamOpen), string(StreamComplete), string(StreamFailed)}

// ProtocolSchema implements SchemaDescriber.
func (TransferStreamState) ProtocolSchema() ScalarSchema { return enumSchema(transferStreamStates) }

// Validate checks the value.
func (v TransferStreamState) Validate() error {
	return checkEnum("stream state", string(v), transferStreamStates)
}

// TransferStream is how far a stream is, for both sides.
type TransferStream struct {
	TypeMeta
	State TransferStreamState `json:"state"`
	// Next is the chunk the source sends next, Acked the first one the
	// target hasn't written yet.
	Next  int `json:"next" jsonschema:"minimum=0"`
	Acked int `json:"acked" jsonschema:"minimum=0"`
	// Chunks, SizeBytes and SHA256 are the totals, required when complete
	// and only valid then.
	Chunks    *int      `json:"chunks,omitzero" jsonschema:"nullable,minimum=1"`
	SizeBytes *int64    `json:"sizeBytes,omitzero" jsonschema:"nullable,minimum=1,maximum=1099511627776"`
	SHA256    SHA256Hex `json:"sha256,omitzero"`
}

// Validate checks the document.
func (s *TransferStream) Validate() error {
	var e errs
	s.check(&e, KindTransferStream)
	e.check("state", s.State)
	if s.Next < 0 || s.Acked < 0 || s.Acked > s.Next {
		e.addf("acked", "must be between 0 and next")
	}
	if s.State != StreamComplete {
		if s.Chunks != nil || s.SizeBytes != nil || s.SHA256 != "" {
			e.addf("chunks", "the totals are only valid when complete")
		}
		return e.err()
	}
	e.check("sha256", s.SHA256)
	if s.Chunks == nil || *s.Chunks < 1 || *s.Chunks != s.Next {
		e.addf("chunks", "is required when complete and equals next")
	}
	if s.SizeBytes == nil || *s.SizeBytes < 1 || *s.SizeBytes > MaxTransferBytes {
		e.addf("sizeBytes", "is required when complete, at most 1 TiB")
	}
	return e.err()
}

// StreamRefusal is why a copy through a stream didn't run or was stopped. The
// source is unchanged in every case.
type StreamRefusal string

// Stream refusals.
const (
	// StreamSourceInUse: a container had the source volume, before or after
	// it was read.
	StreamSourceInUse StreamRefusal = "source_in_use"
	// StreamNoSpace: the target's disk can't hold the data.
	StreamNoSpace StreamRefusal = "no_space"
	// StreamDiffers: a repeated export read something else than was sent
	// before, so the stream has to start over.
	StreamDiffers StreamRefusal = "stream_differs"
	// StreamTargetDiffers: a file read back from the target's disk wasn't
	// what arrived (like VolumeCopyRefusal target_differs). Damage on the way
	// is stream_differs.
	StreamTargetDiffers StreamRefusal = "target_differs"
)

var streamRefusals = []string{string(StreamSourceInUse), string(StreamNoSpace), string(StreamDiffers), string(StreamTargetDiffers)}

// ProtocolSchema implements SchemaDescriber.
func (StreamRefusal) ProtocolSchema() ScalarSchema { return enumSchema(streamRefusals) }

// Validate checks the value.
func (v StreamRefusal) Validate() error {
	return checkEnum("stream refusal", string(v), streamRefusals)
}
