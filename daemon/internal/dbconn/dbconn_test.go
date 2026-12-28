package dbconn

import (
	"context"
	"io"
	"slices"
	"strings"
	"sync"
	"testing"
	"time"

	"github.com/vantezzen/launchroom/daemon/internal/docker"
	"github.com/vantezzen/launchroom/daemon/internal/names"
	"github.com/vantezzen/launchroom/daemon/internal/secret"
	"github.com/vantezzen/launchroom/daemon/internal/state"
)

const (
	pg  = state.WorkloadID("wl_01J9Z8X7W6V5T4S3R2Q1P0N9M1")
	my  = state.WorkloadID("wl_01J9Z8X7W6V5T4S3R2Q1P0N9M2")
	app = state.WorkloadID("wl_01J9Z8X7W6V5T4S3R2Q1P0N9M3")
	dig = "@sha256:77f585114c32fbca283dc835b0596f4e52b51b4c6662d7810b2f4084f60a1873"
)

type fake struct {
	mu     sync.Mutex
	asked  []string
	answer func(id string, argv []string) (stdout, stderr string, code int)
}

func (f *fake) ListContainers(context.Context, map[string]string) ([]docker.Container, error) {
	var out []docker.Container
	for _, w := range []state.WorkloadID{pg, my, app} {
		out = append(out, docker.Container{ID: string(w), State: "running", Labels: map[string]string{names.LabelManaged: "true", names.LabelWorkload: string(w)}})
	}
	return out, nil
}

func (f *fake) ExecStream(_ context.Context, id string, o docker.ExecOptions) (docker.ExecResult, error) {
	if strings.Contains(strings.Join(o.Argv, " "), "s3cret") {
		panic("password in argv")
	}
	f.mu.Lock()
	f.asked = append(f.asked, id)
	f.mu.Unlock()
	out, stderr, code := f.answer(id, o.Argv)
	_, _ = io.WriteString(o.Stdout, out)
	return docker.ExecResult{ExitCode: code, Stderr: stderr}, nil
}

func port(p state.Port) *state.Port { return &p }

func TestReadings(t *testing.T) {
	got := map[state.WorkloadID][2]int64{}
	var mu sync.Mutex
	f := &fake{}
	r := New(Options{Docker: f,
		State: func() *state.NodeState {
			return &state.NodeState{Workloads: []state.WorkloadSpec{
				{ID: pg, Image: "docker.io/library/postgres" + dig, Port: port(5432)},
				{ID: my, Image: "docker.io/library/mysql" + dig, Port: port(3306)},
				{ID: app, Image: "docker.io/library/postgres" + dig}, // a command in the same image
			}}
		},
		Env: func(state.WorkloadID) (map[string]secret.Secret, error) {
			return map[string]secret.Secret{"POSTGRES_PASSWORD": "s3cret", "MYSQL_USER": "app", "MYSQL_DATABASE": "app", "MYSQL_PASSWORD": "s3cret", "MYSQL_ROOT_PASSWORD": "s3cret-root"}, nil
		},
		Record: func(w state.WorkloadID, used, limit int64) {
			mu.Lock()
			defer mu.Unlock()
			got[w] = [2]int64{used, limit}
		},
	})
	full := false
	f.answer = func(id string, argv []string) (string, string, int) {
		switch {
		case argv[0] == "pg_controldata":
			return "wal_level setting:  replica\nmax_connections setting:              60\n", "", 0
		case full && id == string(pg):
			return "", "psql: error: FATAL:  sorry, too many clients already", 2
		case full:
			return "", "ERROR 1040 (HY000): Too many connections", 1
		case id == string(pg):
			return "12 100\n", "", 0
		}
		return "151\nThreads_connected\t5\n", "", 0
	}
	r.Read(t.Context())
	if got[pg] != [2]int64{12, 100} || got[my] != [2]int64{4, 151} || len(got) != 2 || slices.Contains(f.asked, string(app)) {
		t.Fatalf("%v %v", got, f.asked)
	}
	full = true
	r.Read(t.Context())
	if got[pg] != [2]int64{100, 100} || got[my] != [2]int64{151, 151} {
		t.Fatalf("full with a known limit: %v", got)
	}
	// Full before it was ever read: Postgres' control file knows the limit.
	clear(got)
	r = New(r.o)
	r.Read(t.Context())
	if got[pg] != [2]int64{60, 60} || len(got) != 1 {
		t.Fatalf("full without a known limit: %v", got)
	}
}

func TestReadsInTheMiddleOfEveryMinute(t *testing.T) {
	at := time.Date(2026, 12, 28, 18, 0, 0, 0, time.UTC)
	for offset, want := range map[time.Duration]time.Duration{
		0:                        30 * time.Second,
		29 * time.Second:         time.Second,
		30 * time.Second:         time.Minute, // just read
		38 * time.Second:         52 * time.Second,
		59900 * time.Millisecond: 30100 * time.Millisecond,
	} {
		if got := untilNext(at.Add(offset)); got != want {
			t.Errorf("at +%s: %s, want %s", offset, got, want)
		}
	}
}
