package state

import (
	"strings"
	"testing"
)

func TestSecurityPatchFixturesDecode(t *testing.T) {
	lease, err := Decode[TaskLease]([]byte(readFixture(t, "task-lease.build-security.json")))
	if err != nil {
		t.Fatal(err)
	}
	spec := lease.Tasks[0].Spec.(*BuildSpec)
	if len(spec.SecurityPatches) != 5 || !spec.SecurityPatches[3].Runtime() || spec.SecurityPatches[0].Runtime() {
		t.Fatalf("patches = %+v", spec.SecurityPatches)
	}
	done, err := Decode[TaskCompletion]([]byte(readFixture(t, "task-completion.build-security.json")))
	if err != nil {
		t.Fatal(err)
	}
	if got := done.Build.Summary.SecurityPatches; len(got) != 5 || got[0].To != "3.3.11" {
		t.Fatalf("results = %+v", got)
	}
	inv, err := Decode[TaskLease]([]byte(readFixture(t, "task-lease.inventory-patched.json")))
	if err != nil {
		t.Fatal(err)
	}
	if p := inv.Tasks[0].Spec.(*InventorySpec).Source.Patches; len(p) != 1 || p[0].To != "3.3.11" {
		t.Fatalf("inventory patches = %+v", p)
	}
}

func TestSecurityPatchValidation(t *testing.T) {
	cases := map[string]struct {
		p    SecurityPatch
		want string
	}{
		"ok npm":            {SecurityPatch{EcosystemNpm, "@babel/traverse", "7.22.5", "7.23.2"}, ""},
		"ok composer v":     {SecurityPatch{EcosystemPackagist, "laravel/framework", "v11.9.2", "11.31.0"}, ""},
		"ok runtime":        {SecurityPatch{EcosystemBinary, "node", "22.11.0", "22.11.1"}, ""},
		"ok zero line":      {SecurityPatch{EcosystemNpm, "x", "0.4.1", "0.4.3"}, ""},
		"other major":       {SecurityPatch{EcosystemNpm, "nanoid", "3.3.6", "5.0.9"}, "fixed"},
		"zero minor":        {SecurityPatch{EcosystemNpm, "x", "0.4.1", "0.5.0"}, "fixed"},
		"runtime minor":     {SecurityPatch{EcosystemBinary, "node", "22.11.0", "22.12.0"}, "fixed"},
		"not newer":         {SecurityPatch{EcosystemNpm, "nanoid", "3.3.8", "3.3.8"}, "fixed"},
		"composer name":     {SecurityPatch{EcosystemPackagist, "Laravel", "1.0.0", "1.0.1"}, "name"},
		"npm path":          {SecurityPatch{EcosystemNpm, "a/b", "1.0.0", "1.0.1"}, "name"},
		"shell":             {SecurityPatch{EcosystemNpm, "a;rm", "1.0.0", "1.0.1"}, "name"},
		"unknown runtime":   {SecurityPatch{EcosystemBinary, "nginx", "1.27.0", "1.27.1"}, "securityPatches[0]"},
		"os package":        {SecurityPatch{EcosystemDeb, "openssl", "3.0.1", "3.0.2"}, "securityPatches[0]"},
		"version garbage":   {SecurityPatch{EcosystemNpm, "x", "1.0.0 || 2", "1.0.1"}, "version"},
		"range not allowed": {SecurityPatch{EcosystemNpm, "x", "1.0.0", "^1.0.1"}, "fixed"},
	}
	for name, c := range cases {
		var e errs
		validateSecurityPatches(&e, "securityPatches", []SecurityPatch{c.p})
		err := e.err()
		switch {
		case c.want == "" && err != nil:
			t.Errorf("%s: %v", name, err)
		case c.want != "" && (err == nil || !strings.Contains(err.Error(), c.want)):
			t.Errorf("%s: err = %v, want a problem with %s", name, err, c.want)
		}
	}
	var e errs
	p := SecurityPatch{EcosystemNpm, "nanoid", "3.3.6", "3.3.8"}
	validateSecurityPatches(&e, "securityPatches", []SecurityPatch{p, p})
	if e.err() == nil {
		t.Fatal("duplicates must be refused")
	}
}

func TestPatchResultValidation(t *testing.T) {
	base := SecurityPatchResult{Ecosystem: EcosystemNpm, Name: "nanoid", Version: "3.3.6", Fixed: "3.3.8"}
	for name, c := range map[string]struct {
		mut func(*SecurityPatchResult)
		ok  bool
	}{
		"applied":           {func(r *SecurityPatchResult) { r.Status, r.To = PatchApplied, "3.3.8" }, true},
		"applied below":     {func(r *SecurityPatchResult) { r.Status, r.To = PatchApplied, "3.3.7" }, false},
		"applied w/o to":    {func(r *SecurityPatchResult) { r.Status = PatchApplied }, false},
		"applied w/ reason": {func(r *SecurityPatchResult) { r.Status, r.To, r.Reason = PatchApplied, "3.3.8", SkipNotFound }, false},
		"skipped": {func(r *SecurityPatchResult) {
			r.Status, r.Reason, r.Source = PatchSkipped, SkipNotVerified, "web/package-lock.json"
		}, true},
		"skipped w/o reason": {func(r *SecurityPatchResult) { r.Status = PatchSkipped }, false},
		"bad source":         {func(r *SecurityPatchResult) { r.Status, r.Reason, r.Source = PatchSkipped, SkipNotFound, "../x" }, false},
	} {
		r := base
		c.mut(&r)
		var e errs
		validatePatchResults(&e, "r", []SecurityPatchResult{r})
		if (e.err() == nil) != c.ok {
			t.Errorf("%s: %v", name, e.err())
		}
	}
}

func TestPatchVersionOrder(t *testing.T) {
	ordered := []PatchVersion{"1.2.3-alpha", "1.2.3-beta", "v1.2.3", "go1.2.4", "1.10.0", "2.0.0"}
	for i := 1; i < len(ordered); i++ {
		if ordered[i-1].Compare(ordered[i]) >= 0 {
			t.Errorf("%s should sort before %s", ordered[i-1], ordered[i])
		}
	}
	if PatchVersion("0.4.1").Line(false) != "0.4" || PatchVersion("3.3.6").Line(false) != "3" || PatchVersion("go1.22.3").Line(true) != "1.22" {
		t.Fatal("lines")
	}
}

func TestPlanSpecRefusesPatches(t *testing.T) {
	lease, err := Decode[TaskLease]([]byte(readFixture(t, "task-lease.build-security.json")))
	if err != nil {
		t.Fatal(err)
	}
	b := lease.Tasks[0].Spec.(*BuildSpec)
	plan := PlanSpec{BuildInputs: b.BuildInputs}
	if err := plan.Validate(); err == nil || !strings.Contains(err.Error(), "securityPatches") {
		t.Fatalf("plan with patches: %v", err)
	}
}
