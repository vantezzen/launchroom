package state

import (
	"testing"
)

func TestHibernationFixture(t *testing.T) {
	var s NodeState
	if err := decodeFixture(t, "node-state.hibernation.json", &s); err != nil {
		t.Fatal(err)
	}
	if s.Hibernation == nil || len(s.Hibernation.Groups) != 2 {
		t.Fatal("fixture lost the hibernation groups")
	}
	env, svc := s.Hibernation.Groups[0], s.Hibernation.Groups[1]
	if !env.Key.WholeEnvironment() || svc.Key.WholeEnvironment() || !env.WakeScreen || svc.WakeScreen {
		t.Fatalf("groups decoded wrong: %+v %+v", env, svc)
	}
	var r Report
	if err := decodeFixture(t, "report.hibernation.json", &r); err != nil {
		t.Fatal(err)
	}
	if r.Workloads[0].Phase != PhaseHibernating || r.Events[0].Reason != ReasonHibernated || len(r.HibernationEvents) != 3 {
		t.Fatal("report fixture lost the hibernation fields")
	}
}

func TestHibernationTaskSpec(t *testing.T) {
	for name, tc := range map[string]struct {
		spec HibernationTaskSpec
		ok   bool
	}{
		"wake":            {HibernationTaskSpec{Group: "sin_01J9Z8X7W6V5T4S3R2Q1P0N9Q6", Action: ActionWake}, true},
		"wake anyway":     {HibernationTaskSpec{Group: "env_01J9Z8X7W6V5T4S3R2Q1P0N9N4", Action: ActionWake, Force: true}, true},
		"hibernate":       {HibernationTaskSpec{Group: "env_01J9Z8X7W6V5T4S3R2Q1P0N9N4", Action: ActionHibernate}, true},
		"force hibernate": {HibernationTaskSpec{Group: "env_01J9Z8X7W6V5T4S3R2Q1P0N9N4", Action: ActionHibernate, Force: true}, false},
		"server key":      {HibernationTaskSpec{Group: "srv_01J9Z8X7W6V5T4S3R2Q1P0N9N4", Action: ActionWake}, false},
		"unknown action":  {HibernationTaskSpec{Group: "env_01J9Z8X7W6V5T4S3R2Q1P0N9N4", Action: "pause"}, false},
	} {
		t.Run(name, func(t *testing.T) {
			if err := tc.spec.Validate(); (err == nil) != tc.ok {
				t.Fatalf("Validate = %v, want ok=%v", err, tc.ok)
			}
		})
	}
}

func TestHibernationReportLimits(t *testing.T) {
	var r Report
	if err := decodeFixture(t, "report.hibernation.json", &r); err != nil {
		t.Fatal(err)
	}
	r.Hibernation = append(r.Hibernation, r.Hibernation[0])
	if r.Validate() == nil {
		t.Fatal("a group reported twice was accepted")
	}
	r.Hibernation = r.Hibernation[:2]
	r.HibernationEvents[0].Kind = "paused"
	if r.Validate() == nil {
		t.Fatal("an unknown event kind was accepted")
	}
}
