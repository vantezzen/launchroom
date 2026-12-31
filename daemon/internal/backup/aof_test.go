package backup

import "testing"

func TestDamagedAOF(t *testing.T) {
	for name, tc := range map[string]struct {
		lines []string
		file  string
		ok    bool
	}{
		"valkey 8": {[]string{"* DB loaded from base file appendonly.aof.15.base.rdb: 0.092 seconds",
			"7:M 31 Dec 2026 09:00:54.920 # Bad file format reading the append only file appendonly.aof.15.incr.aof: make a backup of your AOF file, then use ./valkey-check-aof --fix <filename.manifest>"}, "appendonly.aof.15.incr.aof", true},
		"redis 6":     {[]string{"# Bad file format reading the append only file: make a backup of your AOF file, then use ./redis-check-aof --fix <filename>"}, "appendonly.aof", true},
		"another end": {[]string{"# Unexpected end of file reading the append only file"}, "", false},
		"no lines":    {nil, "", false},
		"odd name":    {[]string{"# Bad file format reading the append only file ../../etc/passwd: make a backup"}, "", false},
	} {
		if file, ok := DamagedAOF(tc.lines); file != tc.file || ok != tc.ok {
			t.Errorf("%s: %q %v", name, file, ok)
		}
	}
}
