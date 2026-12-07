package config

import (
	"errors"
	"fmt"
	"log/slog"
	"os"
	"strings"
	"time"
)

// dockerd-guard's environment (from the install's .env through compose,
// never from launchroomd; docs/09 §6, D49).
const (
	// EnvGuardUpstream is the Docker socket the guard owns.
	EnvGuardUpstream = "LR_GUARD_UPSTREAM"
	// EnvGuardListen is the socket the guard serves launchroomd on.
	EnvGuardListen = "LR_GUARD_LISTEN"
	// EnvGuardAllowedRegistries lists extra workload registries ("host:port/,…").
	EnvGuardAllowedRegistries = "LR_GUARD_ALLOWED_REGISTRIES"
	// EnvGuardRootlessKitAPI is RootlessKit's API socket on rootless hosts (edge ports).
	EnvGuardRootlessKitAPI = "LR_GUARD_ROOTLESSKIT_API"
	// EnvHostInspection is the host switch for reading containers, volumes
	// and networks launchroom didn't create (D143, docs/09 R53): off (the
	// default), read, or read,volumes. Only the server's admin sets it, in
	// the install's .env; it holds until EnvHostInspectionUntil.
	EnvHostInspection = "LR_HOST_INSPECTION"
	// EnvHostInspectionUntil is when the switch ends (RFC 3339).
	EnvHostInspectionUntil = "LR_HOST_INSPECTION_UNTIL"

	DefaultGuardUpstream = "/var/run/docker.sock"
	DefaultGuardListen   = "/run/launchroom/docker.sock"
)

// Guard is dockerd-guard's configuration. It shares LR_SYSTEM_IMAGE_DIGESTS,
// LR_INTERACTIVE_SESSIONS and LR_LOG_LEVEL with launchroomd and parses them
// the same way.
type Guard struct {
	Upstream, Listen string
	// AllowedRegistries is LR_GUARD_ALLOWED_REGISTRIES as given (guard.PolicyFromEnv parses it).
	AllowedRegistries  string
	SystemImageDigests map[string][]string
	// InteractiveSessions is "on", "console", "data" or "off".
	InteractiveSessions string
	RootlessKitAPI      string
	LogLevel            slog.Level
	// HostInspection is the host switch; HostInspectionProblem says why a
	// set but unusable switch was turned off (logged, the guard still runs).
	HostInspection        HostInspection
	HostInspectionProblem string
}

// HostInspection is the host switch for foreign reads (D143).
type HostInspection struct {
	// Read allows the foreign-read allow-list; Volumes adds the foreign
	// volume reads of same-host data copies (docs/25).
	Read, Volumes bool
	// Until is when the switch ends (zero when off).
	Until time.Time
}

// MaxHostInspectionDays bounds how far ahead the switch may end.
const MaxHostInspectionDays = 30

// On reports whether the switch allows reading at now.
func (h HostInspection) On(now time.Time) bool {
	return h.Read && now.Before(h.Until)
}

// ParseHostInspection reads the switch. Anything unusable turns it off
// (fail closed) with the reason: an unknown mode, a missing or malformed
// expiry, one in the past or more than MaxHostInspectionDays ahead of now.
func ParseHostInspection(mode, until string, now time.Time) (HostInspection, string) {
	var h HostInspection
	switch strings.ToLower(strings.TrimSpace(mode)) {
	case "", "off":
		return HostInspection{}, ""
	case "read":
		h.Read = true
	case "read,volumes":
		h.Read, h.Volumes = true, true
	default:
		return HostInspection{}, fmt.Sprintf("%s must be off, read or read,volumes, got %q; host inspection stays off", EnvHostInspection, strings.TrimSpace(mode))
	}
	t, err := time.Parse(time.RFC3339, strings.TrimSpace(until))
	switch {
	case err != nil:
		return HostInspection{}, fmt.Sprintf("%s must be an RFC 3339 time; host inspection stays off", EnvHostInspectionUntil)
	case !now.Before(t):
		return HostInspection{}, fmt.Sprintf("%s has passed (%s); host inspection is off", EnvHostInspectionUntil, t.UTC().Format(time.RFC3339))
	case t.After(now.AddDate(0, 0, MaxHostInspectionDays).Add(time.Hour)):
		return HostInspection{}, fmt.Sprintf("%s is more than %d days ahead; host inspection stays off", EnvHostInspectionUntil, MaxHostInspectionDays)
	}
	h.Until = t.UTC()
	return h, ""
}

// LoadGuard reads dockerd-guard's environment.
func LoadGuard(env Lookup) (Guard, error) {
	get := func(k string) string {
		v, _ := env(k)
		return strings.TrimSpace(v)
	}
	g := Guard{
		Upstream: orDefault(get(EnvGuardUpstream), DefaultGuardUpstream), Listen: orDefault(get(EnvGuardListen), DefaultGuardListen),
		AllowedRegistries: get(EnvGuardAllowedRegistries), RootlessKitAPI: get(EnvGuardRootlessKitAPI),
	}
	var errs []error
	digests, err := parseSystemImageDigests(get(EnvSystemImageDigests))
	if err != nil {
		errs = append(errs, err)
	}
	g.SystemImageDigests = digests
	sessions, err := parseInteractiveSessions(get(EnvInteractiveSessions))
	if err != nil {
		errs = append(errs, err)
	}
	g.InteractiveSessions = sessions
	g.HostInspection, g.HostInspectionProblem = ParseHostInspection(get(EnvHostInspection), get(EnvHostInspectionUntil), time.Now())
	if err := g.LogLevel.UnmarshalText([]byte(orDefault(get(EnvLogLevel), "info"))); err != nil {
		errs = append(errs, fmt.Errorf("config: invalid log level %q", get(EnvLogLevel)))
	}
	return g, errors.Join(errs...)
}

// GuardListen is the guard's socket for its healthcheck (no validation:
// the healthcheck only dials it).
func GuardListen() string {
	return orDefault(strings.TrimSpace(os.Getenv(EnvGuardListen)), DefaultGuardListen)
}
