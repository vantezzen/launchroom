package state

import (
	"encoding/json/v2"
	"regexp"
	"slices"
	"strings"
	"time"

	"github.com/vantezzen/launchroom/daemon/internal/secret"
)

// ---- Request-a-path crons (D139, daemon feature "cronRequest") ----

// FeatureCronRequest announces NodeState.cronRequests, the cron_request
// task and WorkloadEvent.request (D139).
const FeatureCronRequest DaemonFeature = "cronRequest"

// CronRequestMethod is the HTTP method of a cron request.
type CronRequestMethod string

// Cron request methods.
const (
	CronRequestGet  CronRequestMethod = "GET"
	CronRequestPost CronRequestMethod = "POST"
)

var cronRequestMethods = []string{string(CronRequestGet), string(CronRequestPost)}

// ProtocolSchema implements SchemaDescriber.
func (CronRequestMethod) ProtocolSchema() ScalarSchema { return enumSchema(cronRequestMethods) }

// Validate checks the value.
func (v CronRequestMethod) Validate() error {
	return checkEnum("cron request method", string(v), cronRequestMethods)
}

// Limits of cron requests.
const (
	// MaxCronRequestHeaders bounds the sealed headers of one cron request.
	MaxCronRequestHeaders = 16
	// MaxCronRequestHeaderValue bounds one header value in bytes.
	MaxCronRequestHeaderValue = 4096
	// MaxCronRequestError bounds CronRequestOutcome.error.
	MaxCronRequestError = 256
	// DefaultCronRequestTimeout applies when the schedule has no timeout.
	DefaultCronRequestTimeout = time.Hour
	// MaxCronRequestNowTimeout caps a Run now (task cron_request).
	MaxCronRequestNowTimeout = time.Hour
)

// CronRequestSpec is a cron service that requests a path on its parent app
// instead of running a command (D139): launchroomd sends the request at every
// due minute of the schedule, to the private address and port of a serving,
// ready workload of the target service in the same environment on this
// server, never through the edge and never to another host. There is no
// container; the id is the cron's placement workload id, so events,
// statuses and the run history use it like a scheduled workload's.
type CronRequestSpec struct {
	ID          WorkloadID    `json:"id"`
	Service     ServiceID     `json:"service"`
	Environment EnvironmentID `json:"environment"`
	Deployment  DeploymentID  `json:"deployment"`
	// Target is the parent app; it must differ from service.
	Target ServiceID         `json:"target"`
	Method CronRequestMethod `json:"method"`
	// Path is the request path with an optional query; never starts with "//".
	Path HTTPPath `json:"path"`
	// Host is sent as the Host header (the app's primary domain), with
	// X-Forwarded-Proto https and X-Forwarded-Host, as HealthSpec.host is.
	// Omitted: the container address.
	Host Hostname `json:"host,omitzero"`
	// Headers are fixed request headers sealed to this daemon's X25519 key:
	// the plaintext is CronRequestHeaders, bound to this server and id.
	// Omitted: none.
	Headers *Sealed `json:"headers,omitzero" jsonschema:"nullable"`
	// Schedule is when the request is sent; timeoutSeconds bounds one
	// request (omitted: 1 h).
	Schedule ScheduleSpec `json:"schedule"`
}

// Timeout is how long one scheduled request may take.
func (s *CronRequestSpec) Timeout() time.Duration {
	if s.Schedule.TimeoutSeconds > 0 {
		return time.Duration(s.Schedule.TimeoutSeconds) * time.Second
	}
	return DefaultCronRequestTimeout
}

func (s *CronRequestSpec) validate(e *errs, p string) {
	e.check(p+".id", s.ID)
	e.check(p+".service", s.Service)
	e.check(p+".environment", s.Environment)
	e.check(p+".deployment", s.Deployment)
	e.check(p+".target", s.Target)
	if s.Target == s.Service {
		e.addf(p+".target", "must differ from service")
	}
	e.check(p+".method", s.Method)
	e.check(p+".path", s.Path)
	if strings.HasPrefix(string(s.Path), "//") {
		e.addf(p+".path", "must not start with //")
	}
	if s.Host != "" {
		e.check(p+".host", s.Host)
	}
	if s.Headers != nil {
		e.check(p+".headers", *s.Headers)
	}
	s.Schedule.validate(e, p+".schedule")
}

// HTTPHeaderName is a request header name.
type HTTPHeaderName string

var reHTTPHeaderName = regexp.MustCompile(`^[A-Za-z0-9][A-Za-z0-9-]{0,63}$`)

// ProtocolSchema implements SchemaDescriber.
func (HTTPHeaderName) ProtocolSchema() ScalarSchema { return strSchema(reHTTPHeaderName, 64) }

// Validate checks the grammar and refuses the headers launchroomd sets or
// that change how the request is framed or forwarded.
func (v HTTPHeaderName) Validate() error {
	if err := checkPattern("header name", string(v), reHTTPHeaderName, 64); err != nil {
		return err
	}
	if slices.Contains(DeniedCronRequestHeaders, strings.ToLower(string(v))) {
		return errDenied(string(v))
	}
	return nil
}

type deniedHeaderError string

func (d deniedHeaderError) Error() string {
	return "header " + string(d) + " is set by launchroom or frames the request; it can't be sent"
}

func errDenied(name string) error { return deniedHeaderError(name) }

// DeniedCronRequestHeaders are the lowercase header names a cron request may
// not carry.
var DeniedCronRequestHeaders = []string{
	"host", "content-length", "transfer-encoding", "connection", "upgrade", "te", "trailer",
	"keep-alive", "proxy-authorization", "proxy-connection", "expect", "forwarded",
	"x-forwarded-for", "x-forwarded-host", "x-forwarded-proto",
}

// CronRequestHeaders is the plaintext inside CronRequestSpec.headers:
// libsodium crypto_box_seal of the UTF-8 JSON encoding of this object,
// addressed to the daemon's X25519 key. ServerID and WorkloadID bind it to
// one cron on one server, so it cannot be re-targeted.
type CronRequestHeaders struct {
	ServerID   ServerID   `json:"serverId"`
	WorkloadID WorkloadID `json:"workloadId"`
	// Headers maps header names to values.
	Headers map[string]secret.Secret `json:"headers"`
}

type cronRequestHeadersWire struct {
	ServerID   ServerID          `json:"serverId"`
	WorkloadID WorkloadID        `json:"workloadId"`
	Headers    map[string]string `json:"headers"`
}

// MarshalJSON reveals the values deliberately: it only produces the
// plaintext that is sealed immediately (tests, fixtures).
func (h CronRequestHeaders) MarshalJSON() ([]byte, error) {
	out := make(map[string]string, len(h.Headers))
	for k, v := range h.Headers {
		out[k] = v.Reveal()
	}
	return json.Marshal(cronRequestHeadersWire{ServerID: h.ServerID, WorkloadID: h.WorkloadID, Headers: out}, json.Deterministic(true))
}

// UnmarshalJSON strictly decodes the wire form.
func (h *CronRequestHeaders) UnmarshalJSON(data []byte) error {
	var wire cronRequestHeadersWire
	if err := json.Unmarshal(data, &wire, strictOptions()); err != nil {
		return err
	}
	out := make(map[string]secret.Secret, len(wire.Headers))
	for k, v := range wire.Headers {
		out[k] = secret.Secret(v)
	}
	*h = CronRequestHeaders{ServerID: wire.ServerID, WorkloadID: wire.WorkloadID, Headers: out}
	return nil
}

// Validate checks ids, names and values. Errors never contain values.
func (h *CronRequestHeaders) Validate() error {
	var e errs
	e.check("serverId", h.ServerID)
	e.check("workloadId", h.WorkloadID)
	if len(h.Headers) > MaxCronRequestHeaders {
		e.addf("headers", "has %d headers, at most %d allowed", len(h.Headers), MaxCronRequestHeaders)
	}
	names := make([]string, 0, len(h.Headers))
	for k := range h.Headers {
		names = append(names, k)
	}
	slices.Sort(names)
	lower := make([]string, 0, len(names))
	for _, k := range names {
		if err := HTTPHeaderName(k).Validate(); err != nil {
			e.add("headers", err)
			continue
		}
		lower = append(lower, strings.ToLower(k))
		v := h.Headers[k].Reveal()
		if len(v) > MaxCronRequestHeaderValue {
			e.addf("headers."+k, "value is longer than %d bytes", MaxCronRequestHeaderValue)
		}
		if strings.ContainsAny(v, "\r\n\x00") {
			e.addf("headers."+k, "value contains a line break or NUL byte")
		}
	}
	unique(&e, "headers", lower)
	return e.err()
}

// CronRequestOutcome is how one cron request went (WorkloadEvent.request
// and the cron_request task's result).
type CronRequestOutcome struct {
	// Status is the HTTP status of the answer; omitted when none came.
	Status int `json:"status,omitzero" jsonschema:"minimum=100,maximum=599"`
	// DurationMs is how long the request took.
	DurationMs int64 `json:"durationMs" jsonschema:"minimum=0"`
	// Body is the start of the answer as text (at most MaxProbeBody bytes;
	// the dashboard masks it like a log line).
	Body string `json:"body,omitzero" jsonschema:"maxLength=300"`
	// Error is a short, secret-free reason when no answer came or none
	// could be asked for ("connection refused", "no answer within 5m0s").
	Error string `json:"error,omitzero" jsonschema:"maxLength=256"`
}

// Succeeded reports whether the answer was 2xx.
func (o *CronRequestOutcome) Succeeded() bool { return o.Status >= 200 && o.Status <= 299 }

func (o *CronRequestOutcome) validate(e *errs, p string) {
	if o.Status != 0 && (o.Status < 100 || o.Status > 599) {
		e.addf(p+".status", "must be between 100 and 599")
	}
	if o.DurationMs < 0 {
		e.addf(p+".durationMs", "must be >= 0")
	}
	checkText(e, p+".body", o.Body, MaxProbeBody)
	checkText(e, p+".error", o.Error, MaxCronRequestError)
}

// TaskCronRequest runs a cron request now ("Run now", D139; daemon feature
// "cronRequest").
const TaskCronRequest TaskType = "cron_request"

// CronRequestTaskSpec asks launchroomd to send the request of a cron in its
// verified NodeState now. It fails when that cron isn't on this server or
// its previous run is still going; otherwise it succeeds with the outcome
// (also a failing answer). The schedule goes on unchanged; the run is not
// reported as events.
type CronRequestTaskSpec struct {
	Workload WorkloadID `json:"workload"`
}

// TaskType implements TaskSpec.
func (*CronRequestTaskSpec) TaskType() TaskType { return TaskCronRequest }

// Validate implements TaskSpec.
func (s *CronRequestTaskSpec) Validate() error {
	var e errs
	e.check("workload", s.Workload)
	return e.err()
}

// CronRequestResult is the result of a cron_request task.
type CronRequestResult struct {
	StartedAt time.Time `json:"startedAt"`
	// TimedOut: no answer within the cron's timeout (at most 1 h).
	TimedOut bool `json:"timedOut,omitzero"`
	CronRequestOutcome
}

func (r *CronRequestResult) validate(e *errs, p string) {
	if r.StartedAt.IsZero() {
		e.addf(p+".startedAt", "is required")
	}
	r.CronRequestOutcome.validate(e, p)
}
