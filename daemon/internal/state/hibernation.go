package state

import (
	"regexp"
	"time"
)

// ---- Hibernation (D115, docs/24) ----
//
// The dashboard declares which services may hibernate (NodeState.hibernation,
// daemon feature "hibernation"); launchroomd owns the runtime state of each
// group (awake, hibernating, asleep, waking) and acts on its own clock, also
// while the dashboard is unreachable, like cron schedules (D51). A group is
// a whole preview environment (key env_…) or one service of a lasting
// environment (key sin_…). Its members are the workloads of the listed
// services in the group's environment on this server. The edge's lr_wake
// handler holds requests for a group that isn't awake and asks launchroomd
// on loopback to wake it (docs/24 §6). launchroomd reports each group's
// state (Report.hibernation), what happened (Report.hibernationEvents) and
// the phase "hibernating" for member workloads whose container it stopped.

// FeatureHibernation announces NodeState.hibernation, the "hibernation"
// task, the workload phase "hibernating", the stopped-event reason
// "hibernated", Report.hibernation and Report.hibernationEvents (docs/24).
// Announced only while the running Caddy image carries the wake module
// (image label io.vantezzen.launchroom.wake=1) and the local
// LR_HIBERNATION is not "off".
const FeatureHibernation DaemonFeature = "hibernation"

// Bounds of NodeState.hibernation.
const (
	// MinHibernationIdle and MaxHibernationIdle bound HibernationGroup.idleAfter.
	MinHibernationIdle = 5 * time.Minute
	MaxHibernationIdle = 24 * time.Hour
	// MaxHibernationStage bounds HibernationMember.stage (0 wakes first).
	MaxHibernationStage = 3
	// MaxHibernationGroups bounds NodeState.hibernation.groups and Report.hibernation.
	MaxHibernationGroups = 256
	// MaxHibernationMembers bounds HibernationGroup.members.
	MaxHibernationMembers = 64
	// MaxHibernationEvents bounds Report.hibernationEvents.
	MaxHibernationEvents = 64
)

var reHibernationKey = regexp.MustCompile(`^(?:env|sin)_` + ulid + `$`)

// HibernationKey names a hibernation group: an environment id ("env_…",
// every member of a preview environment hibernates and wakes together) or a
// service instance id ("sin_…", one service of a lasting environment).
type HibernationKey string

// ProtocolSchema implements SchemaDescriber.
func (HibernationKey) ProtocolSchema() ScalarSchema { return strSchema(reHibernationKey, 0) }

// Validate checks the grammar.
func (v HibernationKey) Validate() error {
	return checkPattern("hibernation key", string(v), reHibernationKey, 0)
}

// WholeEnvironment reports whether the key names an environment group.
func (v HibernationKey) WholeEnvironment() bool { return len(v) > 4 && v[:4] == "env_" }

// HibernationSpec is NodeState.hibernation: the groups on this server that
// may hibernate.
type HibernationSpec struct {
	Groups []HibernationGroup `json:"groups" jsonschema:"maxItems=256"`
}

// HibernationGroup is one set of services that hibernate and wake together.
type HibernationGroup struct {
	// Key is the environment (env_…) or the service instance (sin_…).
	Key HibernationKey `json:"key"`
	// Environment of every member; equal to Key for environment groups.
	Environment EnvironmentID `json:"environment"`
	// Members are the services of the group with their wake stage. A
	// service instance group has exactly one member.
	Members []HibernationMember `json:"members" jsonschema:"minItems=1,maxItems=64"`
	// IdleAfter is how long the group stays awake without a request that
	// counts (docs/24 §7) before launchroomd stops it (5m to 24h).
	IdleAfter Duration `json:"idleAfter"`
	// WakeScreen serves top-level browser navigations a "waking up" page
	// instead of holding them (docs/24 §6.4). Omitted: every request waits.
	WakeScreen bool `json:"wakeScreen,omitzero"`
}

// HibernationMember is one service of a group.
type HibernationMember struct {
	Service ServiceID `json:"service"`
	// Stage orders a wake: every member of stage n is ready before stage
	// n+1 starts (databases 0). Stops run in the reverse order.
	Stage int `json:"stage" jsonschema:"minimum=0,maximum=3"`
}

func (h *HibernationSpec) validate(e *errs, p string, s *NodeState) {
	checkCount(e, p+".groups", len(h.Groups), 0, MaxHibernationGroups)
	keys := make([]HibernationKey, 0, len(h.Groups))
	type member struct {
		env EnvironmentID
		svc ServiceID
	}
	groupOf := map[member]HibernationKey{}
	for i := range h.Groups {
		g := &h.Groups[i]
		gp := idx(p+".groups", i)
		e.check(gp+".key", g.Key)
		e.check(gp+".environment", g.Environment)
		if g.Key.WholeEnvironment() && string(g.Key) != string(g.Environment) {
			e.addf(gp+".environment", "must equal the key of an environment group")
		}
		if g.Key.Validate() == nil && !g.Key.WholeEnvironment() && len(g.Members) != 1 {
			e.addf(gp+".members", "a service instance group has exactly one member")
		}
		e.check(gp+".idleAfter", g.IdleAfter)
		if d := g.IdleAfter.Std(); g.IdleAfter.Validate() == nil && (d < MinHibernationIdle || d > MaxHibernationIdle) {
			e.addf(gp+".idleAfter", "must be between %s and %s", MinHibernationIdle, MaxHibernationIdle)
		}
		checkCount(e, gp+".members", len(g.Members), 1, MaxHibernationMembers)
		for j, m := range g.Members {
			mp := idx(gp+".members", j)
			e.check(mp+".service", m.Service)
			if m.Stage < 0 || m.Stage > MaxHibernationStage {
				e.addf(mp+".stage", "must be between 0 and %d", MaxHibernationStage)
			}
			k := member{g.Environment, m.Service}
			if other, dup := groupOf[k]; dup {
				e.addf(mp+".service", "is already a member of group %s", other)
			}
			groupOf[k] = g.Key
		}
		keys = append(keys, g.Key)
	}
	unique(e, p+".groups.key", keys)

	// Members never publish on the mesh (nothing could wake them for a
	// consumer on another server), and a route that reaches a member only
	// reaches members of the same group on this server: the edge that
	// wakes them is the server they run on (docs/24 §4).
	byWorkload := map[WorkloadID]HibernationKey{}
	for i := range s.Workloads {
		w := &s.Workloads[i]
		key, ok := groupOf[member{w.Environment, w.Service}]
		if !ok {
			continue
		}
		byWorkload[w.ID] = key
		if w.PublishOnMesh != nil {
			e.addf(idx("workloads", i)+".publishOnMesh", "is not allowed on a member of hibernation group %s", key)
		}
	}
	for i, r := range s.Routes {
		var key HibernationKey
		members, others := 0, 0
		for _, u := range r.Upstreams {
			k, ok := byWorkload[u.Workload]
			switch {
			case u.Workload != "" && ok && (key == "" || key == k):
				key = k
				members++
			default:
				others++
			}
		}
		if members > 0 && others > 0 {
			e.addf(idx("routes", i)+".upstreams", "mixes members of hibernation group %s with other upstreams", key)
		}
	}
}

// HibernationState is the runtime state of a group on its server.
type HibernationState string

// Hibernation states.
const (
	// HibernationAwake: the members run (Partial: some still hibernate).
	HibernationAwake HibernationState = "awake"
	// HibernationStopping: launchroomd is stopping the members.
	HibernationStopping HibernationState = "hibernating"
	// HibernationAsleep: every member's container is stopped.
	HibernationAsleep HibernationState = "asleep"
	// HibernationWaking: launchroomd is starting the members, stage by stage.
	HibernationWaking HibernationState = "waking"
)

var hibernationStates = []string{string(HibernationAwake), string(HibernationStopping), string(HibernationAsleep), string(HibernationWaking)}

// ProtocolSchema implements SchemaDescriber.
func (HibernationState) ProtocolSchema() ScalarSchema { return enumSchema(hibernationStates) }

// Validate checks the value.
func (v HibernationState) Validate() error {
	return checkEnum("hibernation state", string(v), hibernationStates)
}

// HibernationHold says why an awake group does not hibernate on its own.
type HibernationHold string

// Hibernation holds.
const (
	// HoldNoRoute: no route on this server reaches the group, so nothing
	// could wake it again.
	HoldNoRoute HibernationHold = "no_route"
	// HoldEdge: the edge's applied config has no wake handler for one of
	// the group's routes (Caddy refused it, is restarting or unreachable).
	HoldEdge HibernationHold = "edge_unavailable"
	// HoldTask: a task uses a member (session, access, backup, command).
	HoldTask HibernationHold = "task"
	// HoldChanging: a member is being pulled, created or rolled out.
	HoldChanging HibernationHold = "changing"
)

var hibernationHolds = []string{string(HoldNoRoute), string(HoldEdge), string(HoldTask), string(HoldChanging)}

// ProtocolSchema implements SchemaDescriber.
func (HibernationHold) ProtocolSchema() ScalarSchema { return enumSchema(hibernationHolds) }

// Validate checks the value.
func (v HibernationHold) Validate() error {
	return checkEnum("hibernation hold", string(v), hibernationHolds)
}

// HibernationTrigger is what started a wake or a hibernation.
type HibernationTrigger string

// Hibernation triggers.
const (
	// TriggerIdle: no request counted for idleAfter (hibernated).
	TriggerIdle HibernationTrigger = "idle"
	// TriggerManual: the "hibernation" task (Wake now, Hibernate now).
	TriggerManual HibernationTrigger = "manual"
	// TriggerRequest: a request arrived at the edge (woke).
	TriggerRequest HibernationTrigger = "request"
	// TriggerChange: a member's container had to be created or recreated
	// (a deployment, a changed setting, a new member).
	TriggerChange HibernationTrigger = "change"
	// TriggerSchedule: a scheduled member was due; only the stages below
	// it woke (Partial).
	TriggerSchedule HibernationTrigger = "schedule"
	// TriggerTask: a task needed a member running (backup, session,
	// access, one-off command, inspection).
	TriggerTask HibernationTrigger = "task"
	// TriggerPolicy: the group left NodeState.hibernation (turned off).
	TriggerPolicy HibernationTrigger = "policy"
	// TriggerEdge: the edge lost its wake handler, so launchroomd woke
	// every group (fail open).
	TriggerEdge HibernationTrigger = "edge"
)

var hibernationTriggers = []string{
	string(TriggerIdle), string(TriggerManual), string(TriggerRequest), string(TriggerChange),
	string(TriggerSchedule), string(TriggerTask), string(TriggerPolicy), string(TriggerEdge),
}

// ProtocolSchema implements SchemaDescriber.
func (HibernationTrigger) ProtocolSchema() ScalarSchema { return enumSchema(hibernationTriggers) }

// Validate checks the value.
func (v HibernationTrigger) Validate() error {
	return checkEnum("hibernation trigger", string(v), hibernationTriggers)
}

// HibernationOutcome is how a wake ended.
type HibernationOutcome string

// Wake outcomes.
const (
	// WakeReady: every member woken was ready.
	WakeReady HibernationOutcome = "ready"
	// WakeRefused: not enough free memory (the members stay stopped).
	WakeRefused HibernationOutcome = "refused"
	// WakeFailed: a member didn't start or wasn't ready by the wake
	// deadline; the group counts as awake and the usual health rules apply.
	WakeFailed HibernationOutcome = "failed"
)

var hibernationOutcomes = []string{string(WakeReady), string(WakeRefused), string(WakeFailed)}

// ProtocolSchema implements SchemaDescriber.
func (HibernationOutcome) ProtocolSchema() ScalarSchema { return enumSchema(hibernationOutcomes) }

// Validate checks the value.
func (v HibernationOutcome) Validate() error {
	return checkEnum("wake outcome", string(v), hibernationOutcomes)
}

// HibernationGroupStatus is Report.hibernation[]: one group's state, in
// every report (a full snapshot, like workloads).
type HibernationGroupStatus struct {
	Key   HibernationKey   `json:"key"`
	State HibernationState `json:"state"`
	// Since is when the group entered State.
	Since time.Time `json:"since"`
	// Partial: awake, but some members still hibernate (a scheduled run
	// woke only the stages below it).
	Partial bool `json:"partial,omitzero"`
	// LastActivityAt is the last request that counted as activity (docs/24
	// §7); omitted when none is known.
	LastActivityAt *time.Time `json:"lastActivityAt,omitzero" jsonschema:"nullable"`
	// HibernatesAt is when an awake group hibernates without another
	// request; omitted while a hold applies or the group isn't awake.
	HibernatesAt *time.Time `json:"hibernatesAt,omitzero" jsonschema:"nullable"`
	// Hold says why an awake group doesn't hibernate on its own.
	Hold HibernationHold `json:"hold,omitzero"`
	// FreedMB is the memory the members used right before they were
	// stopped (asleep and hibernating only; 0 when unknown).
	FreedMB int `json:"freedMb,omitzero" jsonschema:"minimum=0"`
	// LastWake is the latest wake (omitted: none known).
	LastWake *HibernationWake `json:"lastWake,omitzero" jsonschema:"nullable"`
}

// HibernationWake describes one wake.
type HibernationWake struct {
	At      time.Time          `json:"at"`
	Trigger HibernationTrigger `json:"trigger"`
	// Outcome is omitted while the wake runs.
	Outcome HibernationOutcome `json:"outcome,omitzero"`
	// ReadyMs is the time from the wake's start to the last member ready.
	ReadyMs int `json:"readyMs,omitzero" jsonschema:"minimum=0"`
}

// HibernationEventKind is what happened to a group.
type HibernationEventKind string

// Hibernation event kinds.
const (
	EventHibernated  HibernationEventKind = "hibernated"   // every member was stopped (freedMb)
	EventWoke        HibernationEventKind = "woke"         // the members woken are ready (durationMs)
	EventWakeRefused HibernationEventKind = "wake_refused" // not enough free memory (message: the numbers)
	EventWakeFailed  HibernationEventKind = "wake_failed"  // a member didn't start or wasn't ready by the deadline
)

var hibernationEventKinds = []string{string(EventHibernated), string(EventWoke), string(EventWakeRefused), string(EventWakeFailed)}

// ProtocolSchema implements SchemaDescriber.
func (HibernationEventKind) ProtocolSchema() ScalarSchema { return enumSchema(hibernationEventKinds) }

// Validate checks the value.
func (v HibernationEventKind) Validate() error {
	return checkEnum("hibernation event kind", string(v), hibernationEventKinds)
}

// HibernationEvent is Report.hibernationEvents[]: buffered and repeated
// until a report carrying it was accepted, like workload events; Seq is
// unique per launchroomd (Unix µs).
type HibernationEvent struct {
	Seq     uint64               `json:"seq" jsonschema:"minimum=1"`
	Group   HibernationKey       `json:"group"`
	At      time.Time            `json:"at"`
	Kind    HibernationEventKind `json:"kind"`
	Trigger HibernationTrigger   `json:"trigger"`
	// DurationMs: woke, from the wake's start to ready; hibernated, the
	// time the stops took; wake_failed, until it was given up.
	DurationMs int `json:"durationMs,omitzero" jsonschema:"minimum=0"`
	// FreedMB: hibernated, the memory the members used before the stop.
	FreedMB int `json:"freedMb,omitzero" jsonschema:"minimum=0"`
	// NeedMB and AvailableMB: wake_refused, the memory the wake needed and
	// what the server had available.
	NeedMB      int `json:"needMb,omitzero" jsonschema:"minimum=0"`
	AvailableMB int `json:"availableMb,omitzero" jsonschema:"minimum=0"`
	// Workload is the member that failed (wake_failed).
	Workload WorkloadID `json:"workload,omitzero"`
	// Message is a short, secret-free detail (wake_failed).
	Message string `json:"message,omitzero" jsonschema:"maxLength=1024"`
}

func (st *HibernationGroupStatus) validate(e *errs, p string) {
	e.check(p+".key", st.Key)
	e.check(p+".state", st.State)
	if st.Since.IsZero() {
		e.addf(p+".since", "is required")
	}
	if st.Hold != "" {
		e.check(p+".hold", st.Hold)
	}
	if st.FreedMB < 0 {
		e.addf(p+".freedMb", "must be >= 0")
	}
	if w := st.LastWake; w != nil {
		if w.At.IsZero() {
			e.addf(p+".lastWake.at", "is required")
		}
		e.check(p+".lastWake.trigger", w.Trigger)
		if w.Outcome != "" {
			e.check(p+".lastWake.outcome", w.Outcome)
		}
		if w.ReadyMs < 0 {
			e.addf(p+".lastWake.readyMs", "must be >= 0")
		}
	}
}

func (ev *HibernationEvent) validate(e *errs, p string) {
	if ev.Seq < 1 {
		e.addf(p+".seq", "must be >= 1")
	}
	e.check(p+".group", ev.Group)
	if ev.At.IsZero() {
		e.addf(p+".at", "is required")
	}
	e.check(p+".kind", ev.Kind)
	e.check(p+".trigger", ev.Trigger)
	if ev.DurationMs < 0 || ev.FreedMB < 0 || ev.NeedMB < 0 || ev.AvailableMB < 0 {
		e.addf(p, "numbers must be >= 0")
	}
	if ev.Workload != "" {
		e.check(p+".workload", ev.Workload)
	}
	checkText(e, p+".message", ev.Message, 1024)
}

// ---- The "hibernation" task: Wake now and Hibernate now ----

// HibernationAction is what the hibernation task asks for.
type HibernationAction string

// Hibernation actions.
const (
	ActionWake      HibernationAction = "wake"
	ActionHibernate HibernationAction = "hibernate"
)

var hibernationActions = []string{string(ActionWake), string(ActionHibernate)}

// ProtocolSchema implements SchemaDescriber.
func (HibernationAction) ProtocolSchema() ScalarSchema { return enumSchema(hibernationActions) }

// Validate checks the value.
func (v HibernationAction) Validate() error {
	return checkEnum("hibernation action", string(v), hibernationActions)
}

// HibernationTaskSpec wakes a group or hibernates it now (daemon feature
// "hibernation"). The group must be in the server's verified NodeState. The
// task succeeds once launchroomd accepted the action; the outcome shows in
// Report.hibernation and Report.hibernationEvents. A wake of a group that is
// awake and a hibernation of one that is asleep succeed without a change.
type HibernationTaskSpec struct {
	Group  HibernationKey    `json:"group"`
	Action HibernationAction `json:"action"`
	// Force wakes even when the memory check would refuse (wake only;
	// "Wake anyway" after a refusal).
	Force bool `json:"force,omitzero"`
}

// TaskType implements TaskSpec.
func (*HibernationTaskSpec) TaskType() TaskType { return TaskHibernation }

// Validate implements TaskSpec.
func (s *HibernationTaskSpec) Validate() error {
	var e errs
	e.check("group", s.Group)
	e.check("action", s.Action)
	if s.Force && s.Action != ActionWake {
		e.addf("force", "is only allowed with action wake")
	}
	return e.err()
}

// ---- Build facts: schedulers inside the app's process ----

// MaxSchedulerFacts bounds BuildSummary.schedulers.
const MaxSchedulerFacts = 16

var reSchedulerLibrary = regexp.MustCompile(`^@?[A-Za-z0-9][A-Za-z0-9._+/-]{0,127}$`)

// SchedulerLibrary is a dependency or annotation name as an ecosystem
// writes it: "node-cron", "@nestjs/schedule", "github.com/robfig/cron",
// "spatie/laravel-cronless-schedule", "@Scheduled".
type SchedulerLibrary string

// ProtocolSchema implements SchemaDescriber.
func (SchedulerLibrary) ProtocolSchema() ScalarSchema { return strSchema(reSchedulerLibrary, 0) }

// Validate checks the grammar.
func (v SchedulerLibrary) Validate() error {
	return checkPattern("scheduler library", string(v), reSchedulerLibrary, 0)
}

// SchedulerFact is a library that runs scheduled or repeating jobs inside
// the app's own process (node-cron, APScheduler, sidekiq-cron, Spring
// @Scheduled, …): such jobs don't run while the app hibernates (docs/24
// §3.3). Library is the package or annotation name as the build found it;
// Source is the manifest or file that named it, relative to the app
// directory.
type SchedulerFact struct {
	Library SchedulerLibrary `json:"library"`
	Source  RelPath          `json:"source,omitzero"`
}

func (f *SchedulerFact) validate(e *errs, p string) {
	e.check(p+".library", f.Library)
	if f.Source != "" {
		e.check(p+".source", f.Source)
	}
}
