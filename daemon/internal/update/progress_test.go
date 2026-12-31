package update

import (
	"log/slog"
	"os"
	"path/filepath"
	"testing"
	"time"
)

func TestGuardedSupervisorKeepsAnInterruptedRunsBackup(t *testing.T) {
	k := newTestKey(t)
	tarball := makeTarball(t, bundleFiles("1.2.0"))
	p := guardedInstall(t, k, "1.2.0", tarball, k.sign(t, tarball))
	s := &Supervisor{Version: "1.0.0"}
	backup, err := s.prepareGuarded(t.Context(), p)
	if err != nil {
		t.Fatal(err)
	}
	mustWrite(t, filepath.Join(backup, ".env"), "OLD=1\n")
	if err := (&progress{StartedAt: time.Now(), Ready: true, Dumped: true}).write(backup); err != nil {
		t.Fatal(err)
	}

	if _, err := s.prepareGuarded(t.Context(), p); err != nil {
		t.Fatalf("second run: %v", err)
	}
	if b, err := os.ReadFile(filepath.Join(backup, ".env")); err != nil || string(b) != "OLD=1\n" {
		t.Fatalf("the previous version's files are gone: %q %v", b, err)
	}
	if pr, err := readProgress(backup); err != nil || pr == nil || !pr.Ready || !pr.Dumped {
		t.Fatalf("progress %+v %v", pr, err)
	}
	if _, err := os.Stat(filepath.Join(p.BundleDir, "install", "server.sh")); err != nil {
		t.Fatal(err)
	}
}

// The outcome is recorded before the database copy is deleted: a run that
// is interrupted in between reports it and touches nothing again.
func TestInterruptedAfterTheOutcome(t *testing.T) {
	p, _, _ := pinnedInstall(t)
	backup := filepath.Join(p.stateDir(), dirBackup)
	if err := os.MkdirAll(backup, 0o700); err != nil {
		t.Fatal(err)
	}
	want := Status{Outcome: OutcomeRolledBack, Reason: "no"}
	if err := (&progress{Ready: true, Dumped: true, Failure: "no", Status: &want}).write(backup); err != nil {
		t.Fatal(err)
	}
	s := &Supervisor{Now: time.Now, Log: slog.New(slog.DiscardHandler)} // no Docker: any step would panic
	if got := s.run(t.Context(), p); got != want {
		t.Fatalf("got %+v", got)
	}
}

func TestSupervisorGone(t *testing.T) {
	g := supervisorGone{grace: time.Minute}
	at := time.Date(2026, 12, 31, 12, 0, 0, 0, time.UTC)
	for _, c := range []struct {
		after   time.Duration
		running bool
		want    bool
	}{{0, false, false}, {30 * time.Second, false, false}, {50 * time.Second, true, false}, {70 * time.Second, false, false}, {2 * time.Minute, false, false}, {131 * time.Second, false, true}} {
		if got := g.check(c.running, at.Add(c.after)); got != c.want {
			t.Errorf("after %s: %v", c.after, got)
		}
	}
}
