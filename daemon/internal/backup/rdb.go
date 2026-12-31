package backup

import (
	"bufio"
	"bytes"
	"encoding/binary"
	"errors"
	"fmt"
	"hash/crc64"
	"io"
	"strconv"

	"github.com/vantezzen/launchroom/daemon/internal/state"
)

// RDB files (docs/14 §12.3). launchroomd reads an RDB file key by key and
// turns every key into the payload of a RESTORE: the value's bytes exactly
// as the file stores them (RDB values and DUMP payloads share one
// encoding), the target's own RDB version and a CRC64. Nothing is
// decoded beyond what is needed to find where a value ends, so the target
// server parses every value itself, as it would load its own file.

const (
	rdbMagicRedis  = "REDIS"
	rdbMagicValkey = "VALKEY"
	// rdbMaxValue bounds one key's value (Redis' proto-max-bulk-len).
	rdbMaxValue = 512 << 20
	// rdbMaxKey bounds a key name.
	rdbMaxKey = 64 << 20
)

// RDB opcodes (rdb.h).
const (
	rdbOpSlotInfo      = 244
	rdbOpFunction2     = 245
	rdbOpFunctionPreGA = 246
	rdbOpModuleAux     = 247
	rdbOpIdle          = 248
	rdbOpFreq          = 249
	rdbOpAux           = 250
	rdbOpResizeDB      = 251
	rdbOpExpireMs      = 252
	rdbOpExpire        = 253
	rdbOpSelectDB      = 254
	rdbOpEOF           = 255
)

// rdbKind is what launchroom knows about one RDB value type.
type rdbKind struct {
	name string
	// since is the first RDB version with this type.
	since int
	// redisOnly: Redis 7.4's hash field expirations, which Valkey doesn't have.
	redisOnly bool
}

// rdbKinds are the value types launchroom can carry (rdb.h); module types
// (6, 7) are refused.
var rdbKinds = map[byte]rdbKind{
	0: {"string", 1, false}, 1: {"list", 1, false}, 2: {"set", 1, false}, 3: {"sorted set", 1, false}, 4: {"hash", 1, false}, 5: {"sorted set", 8, false},
	9: {"hash", 2, false}, 10: {"list", 2, false}, 11: {"set", 2, false}, 12: {"sorted set", 2, false}, 13: {"hash", 2, false}, 14: {"list", 7, false},
	15: {"stream", 9, false}, 16: {"hash", 10, false}, 17: {"sorted set", 10, false}, 18: {"list", 10, false}, 19: {"stream", 10, false},
	20: {"set", 11, false}, 21: {"stream", 11, false},
	22: {"hash with field expirations", 12, true}, 23: {"hash with field expirations", 12, true},
	24: {"hash with field expirations", 12, true}, 25: {"hash with field expirations", 12, true},
}

// rdbTarget is the server keys are restored into: its RDB version (from a
// DUMP of its own) and whether it is Valkey.
type rdbTarget struct {
	version int
	valkey  bool
}

func (t rdbTarget) family() string {
	if t.valkey {
		return familyValkey
	}
	return familyRedis
}

// accepts reports whether the target can load a value of type typ, and
// why not.
func (t rdbTarget) accepts(typ byte) error {
	k, ok := rdbKinds[typ]
	switch {
	case typ == 6 || typ == 7:
		return errors.New("it uses a Redis module's data type, which launchroom can't import")
	case !ok:
		return fmt.Errorf("it uses a data type launchroom doesn't know (RDB type %d), probably from a newer server", typ)
	case k.redisOnly && t.valkey:
		return fmt.Errorf("it has a %s (Redis 7.4 and later), which Valkey doesn't have. Import it into a Redis database, or remove the field expirations first", k.name)
	case k.since > t.version:
		return fmt.Errorf("it has a %s stored as RDB %d, but this %s writes RDB %d. Pick a newer version for the database", k.name, k.since, t.family(), t.version)
	}
	return nil
}

// redisFamily names a key-value engine ("Redis", "Valkey").
func redisFamily(e state.DatabaseEngine) string {
	if e == state.EngineValkey {
		return familyValkey
	}
	return familyRedis
}

// redisCRC is Redis' CRC64 (Jones polynomial, reflected, no inversions).
var redisCRCTable = crc64.MakeTable(0x95ac9329ac4bc9b5)

func redisCRC(crc uint64, p []byte) uint64 { return ^crc64.Update(^crc, redisCRCTable, p) }

// dumpPayload is a RESTORE payload: type, value, RDB version, CRC64.
func dumpPayload(typ byte, value []byte, version int) []byte {
	out := make([]byte, 0, len(value)+11)
	out = append(out, typ)
	out = append(out, value...)
	out = binary.LittleEndian.AppendUint16(out, uint16(version)) //nolint:gosec // RDB versions are small
	return binary.LittleEndian.AppendUint64(out, redisCRC(0, out))
}

// restamp re-labels a DUMP payload of another server with the target's RDB
// version when the target knows its type (the value's encoding depends
// only on its type).
func restamp(payload []byte, t rdbTarget) ([]byte, error) {
	if len(payload) < 11 {
		return nil, errors.New("the source sent a DUMP payload launchroom can't read")
	}
	body := payload[:len(payload)-10]
	if err := t.accepts(body[0]); err != nil {
		return nil, err
	}
	return dumpPayload(body[0], body[1:], t.version), nil
}

// rdbEntry is one key of an RDB file.
type rdbEntry struct {
	db  int
	key []byte
	typ byte
	// value is the value's encoded bytes (without the type byte).
	value []byte
	// expireAt is the key's expiry in Unix milliseconds (0: none).
	expireAt int64
}

// rdbHeader is what an RDB file's start says.
type rdbHeader struct {
	version int
	// family and server come from the redis-ver / valkey-ver aux fields.
	family string
	server Version
}

// sniffRDB reads an RDB file's header and the aux fields that name its server.
func sniffRDB(head []byte) (Sniffed, error) {
	r, h, err := newRDBReader(bytes.NewReader(head))
	if err != nil {
		return Sniffed{}, err
	}
	if err := r.readAux(); err != nil && !errors.Is(err, io.ErrUnexpectedEOF) && !errors.Is(err, io.EOF) {
		return Sniffed{}, err
	}
	h = r.header
	return Sniffed{Format: state.FormatRedisRDB, Family: h.family, Server: h.server, RDB: h.version}, nil
}

// rdbReader reads an RDB file. Every byte read goes into the file's
// running CRC; while a value is read its bytes are also kept.
type rdbReader struct {
	r       *bufio.Reader
	crc     uint64
	n       int64
	capture *bytes.Buffer
	header  rdbHeader
	db      int
	// pending is an opcode read by readAux that starts the next entry.
	pending   int
	functions [][]byte
	done      bool
}

var errRDBNotRDB = errors.New("this isn't an RDB file")

func newRDBReader(src io.Reader) (*rdbReader, rdbHeader, error) {
	r := &rdbReader{r: bufio.NewReaderSize(src, 256<<10), pending: -1}
	magic, err := r.r.Peek(len(rdbMagicValkey))
	if err != nil && len(magic) < len(rdbMagicRedis) {
		return nil, rdbHeader{}, errRDBNotRDB
	}
	var digits int
	switch {
	case bytes.HasPrefix(magic, []byte(rdbMagicValkey)):
		if _, err := r.bytes(len(rdbMagicValkey)); err != nil {
			return nil, rdbHeader{}, errRDBNotRDB
		}
		digits = -1 // as many as there are (Valkey 9 writes VALKEY080)
		r.header.family = familyValkey
	case bytes.HasPrefix(magic, []byte(rdbMagicRedis)):
		if _, err := r.bytes(len(rdbMagicRedis)); err != nil {
			return nil, rdbHeader{}, errRDBNotRDB
		}
		digits = 4
	default:
		return nil, rdbHeader{}, errRDBNotRDB
	}
	var ver []byte
	for digits < 0 || len(ver) < digits {
		b, err := r.r.Peek(1)
		if err != nil || b[0] < '0' || b[0] > '9' || len(ver) == 4 {
			break
		}
		c, _ := r.byte()
		ver = append(ver, c)
	}
	if len(ver) == 0 || digits > 0 && len(ver) != digits {
		return nil, rdbHeader{}, errors.New("this RDB file's header is damaged (no version)")
	}
	v, _ := strconv.Atoi(string(ver))
	if v < 1 {
		return nil, rdbHeader{}, errors.New("this RDB file's header is damaged (no version)")
	}
	r.header.version = v
	return r, r.header, nil
}

func (r *rdbReader) read(p []byte) error {
	if _, err := io.ReadFull(r.r, p); err != nil {
		if errors.Is(err, io.EOF) {
			return io.ErrUnexpectedEOF
		}
		return err
	}
	r.crc = redisCRC(r.crc, p)
	r.n += int64(len(p))
	if r.capture != nil {
		r.capture.Write(p)
	}
	return nil
}

func (r *rdbReader) byte() (byte, error) {
	var b [1]byte
	err := r.read(b[:])
	return b[0], err
}

// bytes reads n bytes (n is bounded by the callers).
func (r *rdbReader) bytes(n int) ([]byte, error) {
	if n < 0 || n > rdbMaxValue {
		return nil, errRDBDamaged
	}
	p := make([]byte, n)
	return p, r.read(p)
}

// skip reads n bytes without keeping them (beyond the capture).
func (r *rdbReader) skip(n uint64) error {
	if r.capture != nil && uint64(r.capture.Len())+n > rdbMaxValue { //nolint:gosec // a buffer length is never negative
		return errRDBTooLarge
	}
	var buf [32 << 10]byte
	for n > 0 {
		c := min(n, uint64(len(buf)))
		if err := r.read(buf[:c]); err != nil {
			return err
		}
		n -= c
	}
	return nil
}

var (
	errRDBDamaged  = errors.New("this RDB file is damaged or cut off")
	errRDBTooLarge = errors.New("this RDB file has a key larger than 512 MiB, which can't be restored")
)

// length reads an RDB length; encoded reports a special string encoding
// (its type in the low bits).
func (r *rdbReader) length() (n uint64, encoded bool, err error) {
	b, err := r.byte()
	if err != nil {
		return 0, false, err
	}
	switch b >> 6 {
	case 0:
		return uint64(b & 0x3f), false, nil
	case 1:
		c, err := r.byte()
		return uint64(b&0x3f)<<8 | uint64(c), false, err
	case 2:
		switch b {
		case 0x80:
			var p [4]byte
			err := r.read(p[:])
			return uint64(binary.BigEndian.Uint32(p[:])), false, err
		case 0x81:
			var p [8]byte
			err := r.read(p[:])
			return binary.BigEndian.Uint64(p[:]), false, err
		}
		return 0, false, errRDBDamaged
	}
	return uint64(b & 0x3f), true, nil
}

func (r *rdbReader) plainLength() (uint64, error) {
	n, enc, err := r.length()
	if err == nil && enc {
		err = errRDBDamaged
	}
	return n, err
}

// str reads a string and returns its bytes (integers as decimal text, LZF
// decompressed); bounded by limit.
func (r *rdbReader) str(limit uint64) ([]byte, error) {
	n, enc, err := r.length()
	if err != nil {
		return nil, err
	}
	if !enc {
		if n > limit {
			return nil, errRDBTooLarge
		}
		return r.bytes(int(n)) //nolint:gosec // n <= limit <= rdbMaxValue
	}
	switch n {
	case 0, 1, 2:
		p, err := r.bytes(1 << n)
		if err != nil {
			return nil, err
		}
		var v int64
		switch n {
		case 0:
			v = int64(int8(p[0])) //nolint:gosec // the stored bits are a signed integer
		case 1:
			v = int64(int16(binary.LittleEndian.Uint16(p))) //nolint:gosec // likewise
		default:
			v = int64(int32(binary.LittleEndian.Uint32(p))) //nolint:gosec // likewise
		}
		return strconv.AppendInt(nil, v, 10), nil
	case 3:
		clen, err := r.plainLength()
		if err != nil {
			return nil, err
		}
		ulen, err := r.plainLength()
		if err != nil {
			return nil, err
		}
		if clen > limit || ulen > limit {
			return nil, errRDBTooLarge
		}
		c, err := r.bytes(int(clen)) //nolint:gosec // clen <= limit <= rdbMaxValue
		if err != nil {
			return nil, err
		}
		return lzfDecompress(c, int(ulen)) //nolint:gosec // ulen <= limit <= rdbMaxValue
	}
	return nil, errRDBDamaged
}

// skipStr skips a string in any encoding.
func (r *rdbReader) skipStr() error {
	n, enc, err := r.length()
	if err != nil {
		return err
	}
	if !enc {
		return r.skip(n)
	}
	switch n {
	case 0, 1, 2:
		return r.skip(1 << n)
	case 3:
		clen, err := r.plainLength()
		if err != nil {
			return err
		}
		if _, err := r.plainLength(); err != nil {
			return err
		}
		return r.skip(clen)
	}
	return errRDBDamaged
}

func (r *rdbReader) skipLen() error {
	_, err := r.plainLength()
	return err
}

// times runs f n times (n read from the file).
func (r *rdbReader) times(f func() error) error {
	n, err := r.plainLength()
	if err != nil {
		return err
	}
	for ; n > 0; n-- {
		if err := f(); err != nil {
			return err
		}
	}
	return nil
}

func (r *rdbReader) skipStrs(k int) func() error {
	return func() error {
		for range k {
			if err := r.skipStr(); err != nil {
				return err
			}
		}
		return nil
	}
}

// skipValue reads one value of type typ (into the capture).
func (r *rdbReader) skipValue(typ byte) error {
	switch typ {
	case 0, 9, 10, 11, 12, 13, 16, 17, 20, 23:
		return r.skipStr()
	case 1, 2, 14:
		return r.times(r.skipStrs(1))
	case 4:
		return r.times(r.skipStrs(2))
	case 3:
		return r.times(func() error {
			if err := r.skipStr(); err != nil {
				return err
			}
			l, err := r.byte()
			if err != nil || l >= 253 {
				return err
			}
			return r.skip(uint64(l))
		})
	case 5:
		return r.times(func() error {
			if err := r.skipStr(); err != nil {
				return err
			}
			return r.skip(8)
		})
	case 18:
		return r.times(func() error {
			if err := r.skipLen(); err != nil {
				return err
			}
			return r.skipStr()
		})
	case 15, 19, 21:
		return r.skipStream(typ)
	case 22, 24:
		if typ == 24 {
			if err := r.skip(8); err != nil {
				return err
			}
		}
		return r.times(func() error {
			if err := r.skipLen(); err != nil {
				return err
			}
			return r.skipStrs(2)()
		})
	case 25:
		if err := r.skip(8); err != nil {
			return err
		}
		return r.skipStr()
	}
	return errRDBDamaged
}

// skipStream reads a stream value (rdb.c rdbSaveObject, OBJ_STREAM).
func (r *rdbReader) skipStream(typ byte) error {
	lens := func(n int) error {
		for range n {
			if err := r.skipLen(); err != nil {
				return err
			}
		}
		return nil
	}
	// Listpacks: node key and listpack.
	if err := r.times(r.skipStrs(2)); err != nil {
		return err
	}
	// Length and last id; v2+: first id, max deleted id, entries added.
	header := 3
	if typ >= 19 {
		header += 5
	}
	if err := lens(header); err != nil {
		return err
	}
	pel := func(nack bool) func() error {
		return func() error {
			if err := r.skip(16); err != nil {
				return err
			}
			if !nack {
				return nil
			}
			if err := r.skip(8); err != nil {
				return err
			}
			return r.skipLen()
		}
	}
	return r.times(func() error { // consumer groups
		if err := r.skipStr(); err != nil {
			return err
		}
		n := 2
		if typ >= 19 {
			n = 3 // entries read
		}
		if err := lens(n); err != nil {
			return err
		}
		if err := r.times(pel(true)); err != nil {
			return err
		}
		return r.times(func() error { // consumers
			if err := r.skipStr(); err != nil {
				return err
			}
			times := uint64(8)
			if typ >= 21 {
				times = 16 // seen and active time
			}
			if err := r.skip(times); err != nil {
				return err
			}
			return r.times(pel(false))
		})
	})
}

// readAux reads the aux fields at the file's start (they name the server).
func (r *rdbReader) readAux() error {
	for {
		op, err := r.byte()
		if err != nil {
			return err
		}
		if op != rdbOpAux {
			r.pending = int(op)
			return nil
		}
		k, err := r.str(4096)
		if err != nil {
			return err
		}
		v, err := r.str(1 << 20)
		if err != nil {
			return err
		}
		switch string(k) {
		case "redis-ver":
			if r.header.family == "" {
				r.header.family, r.header.server = familyRedis, ParseVersion(string(v))
			}
		case "valkey-ver":
			r.header.family, r.header.server = familyValkey, ParseVersion(string(v))
		}
	}
}

// next returns the next key, or io.EOF after the file's end marker (with
// its checksum checked).
func (r *rdbReader) next() (rdbEntry, error) {
	if r.done {
		return rdbEntry{}, io.EOF
	}
	var expireAt int64
	for {
		var op byte
		if r.pending >= 0 {
			op, r.pending = byte(r.pending), -1 //nolint:gosec // an opcode byte read before
		} else {
			var err error
			if op, err = r.byte(); err != nil {
				return rdbEntry{}, r.damaged(err)
			}
		}
		switch op {
		case rdbOpEOF:
			return rdbEntry{}, r.end()
		case rdbOpSelectDB:
			n, err := r.plainLength()
			if err != nil {
				return rdbEntry{}, r.damaged(err)
			}
			if n > 1<<20 {
				return rdbEntry{}, errRDBDamaged
			}
			r.db = int(n)
		case rdbOpResizeDB:
			if err := r.skipLens(2); err != nil {
				return rdbEntry{}, r.damaged(err)
			}
		case rdbOpSlotInfo:
			if err := r.skipLens(3); err != nil {
				return rdbEntry{}, r.damaged(err)
			}
		case rdbOpAux:
			if err := r.skipStrs(2)(); err != nil {
				return rdbEntry{}, r.damaged(err)
			}
		case rdbOpExpireMs:
			var p [8]byte
			if err := r.read(p[:]); err != nil {
				return rdbEntry{}, r.damaged(err)
			}
			expireAt = int64(binary.LittleEndian.Uint64(p[:])) //nolint:gosec // a Unix time in ms
		case rdbOpExpire:
			var p [4]byte
			if err := r.read(p[:]); err != nil {
				return rdbEntry{}, r.damaged(err)
			}
			expireAt = int64(binary.LittleEndian.Uint32(p[:])) * 1000
		case rdbOpIdle:
			if err := r.skipLen(); err != nil {
				return rdbEntry{}, r.damaged(err)
			}
		case rdbOpFreq:
			if _, err := r.byte(); err != nil {
				return rdbEntry{}, r.damaged(err)
			}
		case rdbOpFunction2:
			library, err := r.str(rdbMaxKey)
			if err != nil {
				return rdbEntry{}, r.damaged(err)
			}
			r.functions = append(r.functions, library)
		case rdbOpFunctionPreGA, rdbOpModuleAux:
			return rdbEntry{}, errors.New("this RDB file holds Redis module data or functions of a pre-release Redis 7, which launchroom can't import")
		default:
			return r.entry(op, expireAt)
		}
	}
}

func (r *rdbReader) skipLens(n int) error {
	for range n {
		if err := r.skipLen(); err != nil {
			return err
		}
	}
	return nil
}

func (r *rdbReader) entry(typ byte, expireAt int64) (rdbEntry, error) {
	if typ == 6 || typ == 7 {
		return rdbEntry{}, errors.New("this RDB file has keys of a Redis module's data type, which launchroom can't import")
	}
	if _, ok := rdbKinds[typ]; !ok {
		return rdbEntry{}, fmt.Errorf("this RDB file uses a data type launchroom doesn't know (RDB type %d), probably from a newer server", typ)
	}
	key, err := r.str(rdbMaxKey)
	if err != nil {
		return rdbEntry{}, r.damaged(err)
	}
	var buf bytes.Buffer
	r.capture = &buf
	err = r.skipValue(typ)
	r.capture = nil
	if err != nil {
		return rdbEntry{}, r.damaged(err)
	}
	return rdbEntry{db: r.db, key: key, typ: typ, value: buf.Bytes(), expireAt: expireAt}, nil
}

// end checks the trailing CRC64 (RDB 5 and later; 0 means none was written).
func (r *rdbReader) end() error {
	r.done = true
	if r.header.version < 5 {
		return io.EOF
	}
	want := r.crc
	var p [8]byte
	if _, err := io.ReadFull(r.r, p[:]); err != nil {
		return errRDBDamaged
	}
	if got := binary.LittleEndian.Uint64(p[:]); got != 0 && got != want {
		return errors.New("this RDB file's checksum doesn't match: it is damaged")
	}
	return io.EOF
}

func (r *rdbReader) damaged(err error) error {
	if errors.Is(err, io.ErrUnexpectedEOF) || errors.Is(err, io.EOF) {
		return errRDBDamaged
	}
	return err
}

// lzfDecompress expands LZF data (liblzf) into exactly n bytes.
func lzfDecompress(in []byte, n int) ([]byte, error) {
	out := make([]byte, 0, n)
	for i := 0; i < len(in); {
		ctrl := int(in[i])
		i++
		if ctrl < 32 {
			ctrl++
			if i+ctrl > len(in) || len(out)+ctrl > n {
				return nil, errRDBDamaged
			}
			out = append(out, in[i:i+ctrl]...)
			i += ctrl
			continue
		}
		l := ctrl >> 5
		if l == 7 {
			if i >= len(in) {
				return nil, errRDBDamaged
			}
			l += int(in[i]) //nolint:gosec // i < len(in) checked above
			i++
		}
		if i >= len(in) {
			return nil, errRDBDamaged
		}
		ref := len(out) - (ctrl&0x1f)<<8 - int(in[i]) - 1
		i++
		l += 2
		if ref < 0 || len(out)+l > n {
			return nil, errRDBDamaged
		}
		for k := range l {
			out = append(out, out[ref+k])
		}
	}
	if len(out) != n {
		return nil, errRDBDamaged
	}
	return out, nil
}
