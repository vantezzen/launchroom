package backup

import (
	"bytes"
	"encoding/binary"
	"errors"
	"io"
	"os"
	"strings"
	"testing"

	"github.com/vantezzen/launchroom/daemon/internal/state"
)

// The fixtures in testdata/rdb were written by real servers (SAVE): the
// same keys of every type (strings, an integer, a 3000-byte compressed
// value, a TTL, lists, sets, an intset, sorted sets, hashes, a stream with
// a consumer group and a pending entry, 300-element collections, a key in
// database 3) by Redis 7.2.17, 7.4.11, 8.6.1 and Valkey 8.1.10;
// redis74hfe adds hashes with field expirations in a listpack, and
// redis74extra a 1000-field hash with field expirations, a function
// library, a long LZF-compressed key, integer-encoded keys and a key
// with an absolute expiry.

func readRDBFixture(t *testing.T, name string) ([]rdbEntry, *rdbReader) {
	t.Helper()
	data, err := os.ReadFile("testdata/rdb/" + name)
	if err != nil {
		t.Fatal(err)
	}
	r, _, err := newRDBReader(bytes.NewReader(data))
	if err != nil {
		t.Fatal(err)
	}
	if err := r.readAux(); err != nil {
		t.Fatal(err)
	}
	var out []rdbEntry
	for {
		e, err := r.next()
		if errors.Is(err, io.EOF) {
			return out, r
		}
		if err != nil {
			t.Fatalf("%s after %d keys: %v", name, len(out), err)
		}
		out = append(out, e)
	}
}

func TestRDBFixtures(t *testing.T) {
	cases := []struct {
		file    string
		version int
		family  string
		server  string
		keys    int
	}{
		{"redis72.rdb", 11, familyRedis, "7.2.17", 15},
		{"redis74.rdb", 12, familyRedis, "7.4.11", 15},
		{"valkey81.rdb", 11, familyValkey, "8.1.10", 15},
		{"redis74hfe.rdb", 12, familyRedis, "7.4.11", 17},
	}
	for _, c := range cases {
		t.Run(c.file, func(t *testing.T) {
			entries, r := readRDBFixture(t, c.file)
			if r.header.version != c.version || r.header.family != c.family || r.header.server.String() != c.server || len(entries) != c.keys {
				t.Fatalf("header %+v, %d keys", r.header, len(entries))
			}
			byKey := map[string]rdbEntry{}
			for _, e := range entries {
				byKey[string(e.key)] = e
			}
			if byKey["indb3"].db != 3 || byKey["s1"].db != 0 || byKey["ttl1"].expireAt == 0 || byKey["s1"].expireAt != 0 {
				t.Fatalf("databases or expiries: %+v", byKey)
			}
			for _, k := range []string{"big", "x1", "biglist", "bigset", "bigz", "bigh", "si1", "n1"} {
				if _, ok := byKey[k]; !ok {
					t.Fatalf("key %s missing", k)
				}
			}
		})
	}
}

// TestRDBNewerStreams: Redis 8.6 writes streams as RDB type 26, whose
// layout launchroom doesn't know; the file is refused naming the type.
func TestRDBNewerStreams(t *testing.T) {
	data, err := os.ReadFile("testdata/rdb/redis86.rdb")
	if err != nil {
		t.Fatal(err)
	}
	r, h, err := newRDBReader(bytes.NewReader(data))
	if err != nil || h.version != 13 {
		t.Fatal(h, err)
	}
	for {
		_, err := r.next()
		if errors.Is(err, io.EOF) {
			t.Fatal("read a type launchroom doesn't know")
		}
		if err != nil {
			if !strings.Contains(err.Error(), "RDB type 26") {
				t.Fatal(err)
			}
			return
		}
	}
}

func TestRDBFieldExpirationsAndFunctions(t *testing.T) {
	entries, r := readRDBFixture(t, "redis74extra.rdb")
	types := map[string]byte{}
	for _, e := range entries {
		types[string(e.key)] = e.typ
	}
	long := strings.Repeat("k", 200)
	if types["hdict"] != 24 || types["hsmall"] != 25 || len(r.functions) != 1 {
		t.Fatalf("types %v, functions %d", types, len(r.functions))
	}
	for _, k := range []string{long, "-42", "70000", "expsec"} {
		if _, ok := types[k]; !ok {
			t.Fatalf("key %q missing (%v)", k[:min(len(k), 10)], types)
		}
	}
	for _, e := range entries {
		if string(e.key) == "expsec" && e.expireAt != 4102444800000 {
			t.Fatalf("expsec expires at %d", e.expireAt)
		}
	}
	// Field expirations are Redis-only; Valkey refuses them, Redis 7.4 takes them.
	if err := (rdbTarget{version: 11, valkey: true}).accepts(24); err == nil || !strings.Contains(err.Error(), "Valkey doesn't have") {
		t.Fatalf("valkey accepts hash with field expirations: %v", err)
	}
	if err := (rdbTarget{version: 12}).accepts(25); err != nil {
		t.Fatal(err)
	}
	if err := (rdbTarget{version: 11}).accepts(25); err == nil || !strings.Contains(err.Error(), "RDB 12") {
		t.Fatalf("redis 7.2 accepts RDB 12 types: %v", err)
	}
}

func TestRDBDamaged(t *testing.T) {
	data, err := os.ReadFile("testdata/rdb/redis72.rdb")
	if err != nil {
		t.Fatal(err)
	}
	drain := func(b []byte) error {
		r, _, err := newRDBReader(bytes.NewReader(b))
		if err != nil {
			return err
		}
		for {
			if _, err := r.next(); err != nil {
				if errors.Is(err, io.EOF) {
					return nil
				}
				return err
			}
		}
	}
	if err := drain(data); err != nil {
		t.Fatal(err)
	}
	if err := drain(data[:len(data)-100]); !errors.Is(err, errRDBDamaged) {
		t.Fatalf("cut off: %v", err)
	}
	flipped := bytes.Clone(data)
	flipped[len(flipped)/2] ^= 0x01
	if err := drain(flipped); err == nil {
		t.Fatal("a flipped byte went unnoticed")
	}
	for _, bad := range []string{"", "REDIS", "REDIS00x1", "PGDMP", "REDIS0000"} {
		if _, _, err := newRDBReader(strings.NewReader(bad)); err == nil {
			t.Errorf("%q accepted", bad)
		}
	}
	// A module type is refused by name.
	mod := append([]byte("REDIS0011"), 0xfe, 0x00, 0x07, 0x01, 'k')
	if err := drain(mod); err == nil || !strings.Contains(err.Error(), "module") {
		t.Fatalf("module type: %v", err)
	}
}

func TestRedisCRC64(t *testing.T) {
	// The check value of CRC-64/Jones as Redis computes it (crc64.c's test).
	if got := redisCRC(0, []byte("123456789")); got != 0xe9c6d914c4b8d9ca {
		t.Fatalf("crc64 %x", got)
	}
}

func TestDumpPayloadMatchesServer(t *testing.T) {
	// DUMP of the string "hello" from Valkey 8.1: type 0, length 5, RDB 11, CRC.
	server := []byte{0x00, 0x05, 'h', 'e', 'l', 'l', 'o', 0x0b, 0x00, 0x0a, 0xff, 'b', 0x05, 0xe6, 0xfd, 0xc9, 0x83}
	got := dumpPayload(0, []byte{0x05, 'h', 'e', 'l', 'l', 'o'}, 11)
	if !bytes.Equal(got[:9], server[:9]) || binary.LittleEndian.Uint64(got[9:]) != redisCRC(0, got[:9]) {
		t.Fatalf("payload %x", got)
	}
	// A payload of a newer server is relabelled with the target's version.
	newer := dumpPayload(0, []byte{0x05, 'h', 'e', 'l', 'l', 'o'}, 12)
	re, err := restamp(newer, rdbTarget{version: 11, valkey: true})
	if err != nil || !bytes.Equal(re, got) {
		t.Fatalf("restamp %x %v", re, err)
	}
	if _, err := restamp(dumpPayload(25, []byte{1}, 12), rdbTarget{version: 11, valkey: true}); err == nil {
		t.Fatal("restamped a type valkey doesn't know")
	}
	if _, err := restamp([]byte{1, 2}, rdbTarget{version: 11}); err == nil {
		t.Fatal("short payload")
	}
}

func TestLZF(t *testing.T) {
	// "aaaaaaaaaa": one literal, then a back reference of 9 bytes.
	out, err := lzfDecompress([]byte{0x00, 'a', 0xe0, 0x00, 0x00}, 10)
	if err != nil || string(out) != "aaaaaaaaaa" {
		t.Fatalf("%q %v", out, err)
	}
	if _, err := lzfDecompress([]byte{0x20, 0x05}, 4); err == nil {
		t.Fatal("reference before the start accepted")
	}
}

func TestSniffRDB(t *testing.T) {
	data, err := os.ReadFile("testdata/rdb/valkey81.rdb")
	if err != nil {
		t.Fatal(err)
	}
	s, err := Sniff(bytes.NewReader(gz(t, data[:64])))
	if err != nil || s.Format != state.FormatRedisRDB || !s.Compressed || s.SourceVersion() != "Valkey 8.1.10 (RDB 11)" {
		t.Fatalf("%+v %v", s, err)
	}
	if _, err := checkCompatible(s, state.EnginePostgres, ParseVersion("17.6"), "app"); err == nil || !strings.Contains(err.Error(), "Redis RDB") {
		t.Fatalf("rdb into postgres: %v", err)
	}
	if _, err := checkCompatible(Sniffed{Format: state.FormatPostgresCustom}, state.EngineValkey, Version{}, "cache"); err == nil || !strings.Contains(err.Error(), "Valkey") {
		t.Fatalf("pg dump into valkey: %v", err)
	}
}
