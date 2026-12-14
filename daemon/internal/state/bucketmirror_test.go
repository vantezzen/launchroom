package state

import (
	"strings"
	"testing"
	"time"
)

func TestBucketMirrorFixtures(t *testing.T) {
	var s NodeState
	if err := decodeFixture(t, "node-state.bucket-mirror.json", &s); err != nil {
		t.Fatal(err)
	}
	if err := s.Validate(); err != nil {
		t.Fatal(err)
	}
	m := s.BucketMirrors[0]
	if m.Workload != s.Workloads[0].ID || m.Interval.Std().Seconds() != 60 || m.Reclaim || m.ApprovedDeletes != 0 {
		t.Fatalf("mirror %+v", m)
	}
	var standby NodeState
	if err := decodeFixture(t, "node-state.bucket-standby.json", &standby); err != nil {
		t.Fatal(err)
	}
	if err := standby.Validate(); err != nil {
		t.Fatal(err)
	}
	if w := standby.Workloads[0]; len(w.Networks[0].Aliases) != 0 || w.PublishOnMesh == nil || w.PublishOnMesh.Port != 31004 {
		t.Fatalf("standby workload %+v", w)
	}
	var rep Report
	if err := decodeFixture(t, "report.bucket-mirrors.json", &rep); err != nil {
		t.Fatal(err)
	}
	if err := rep.Validate(); err != nil {
		t.Fatal(err)
	}
	if !rep.BucketMirrors[1].Guard || rep.BucketMirrors[1].PendingDeletes != 1240 || rep.BucketMirrors[2].State != BucketMirrorFailing || rep.BucketMirrors[2].Reclaimed != 3 {
		t.Fatalf("report %+v", rep.BucketMirrors)
	}
}

func TestBucketMirrorValidation(t *testing.T) {
	cases := map[string]struct {
		mut  func(s *NodeState)
		want string
	}{
		"draining workload": {func(s *NodeState) {
			s.Workloads[0].Role = RoleDraining
			at := time.Now()
			s.Workloads[0].DrainUntil = &at
		}, "bucketMirrors[0].workload"},
		"no buckets":        {func(s *NodeState) { s.Workloads[0].Buckets = nil }, "bucketMirrors[0].workload"},
		"bad target":        {func(s *NodeState) { s.BucketMirrors[0].Target = "copy:31004" }, "bucketMirrors[0].target"},
		"long interval":     {func(s *NodeState) { s.BucketMirrors[0].Interval = "2h" }, "bucketMirrors[0].interval"},
		"negative approval": {func(s *NodeState) { s.BucketMirrors[0].ApprovedDeletes = -1 }, "bucketMirrors[0].approvedDeletes"},
		"duplicate": {func(s *NodeState) {
			s.BucketMirrors = append(s.BucketMirrors, s.BucketMirrors[0])
		}, "bucketMirrors.id"},
	}
	for name, c := range cases {
		t.Run(name, func(t *testing.T) {
			var s NodeState
			if err := decodeFixture(t, "node-state.bucket-mirror.json", &s); err != nil {
				t.Fatal(err)
			}
			c.mut(&s)
			err := s.Validate()
			if err == nil || !strings.Contains(err.Error(), c.want) {
				t.Fatalf("Validate = %v, want %s", err, c.want)
			}
		})
	}
	var rep Report
	if err := decodeFixture(t, "report.bucket-mirrors.json", &rep); err != nil {
		t.Fatal(err)
	}
	rep.BucketMirrors[2].Error = ""
	rep.BucketMirrors[0].ObjectsBehind = -1
	err := rep.Validate()
	if err == nil || !strings.Contains(err.Error(), "bucketMirrors[2].error") || !strings.Contains(err.Error(), "bucketMirrors[0].objectsBehind") {
		t.Fatalf("report Validate = %v", err)
	}
}
