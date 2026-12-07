package state

// ---- Side-by-side installs (D141, docs/05 §4.2) ----
//
// A server that still runs another platform's proxy on 80/443 installs in
// standby: its edge Caddy listens only on loopback ports, gets certificates
// only by DNS-01, and launchroomd reports whether 80 and 443 are free. The
// user stops the old proxy in the old platform and switches; launchroom never
// stops, scales or reconfigures another proxy.

// FeatureIngressStandby announces system.caddy.ingress, Report.ingress.mode,
// Report.ingress.standby and Report.host.runtime.swarm (D141).
const FeatureIngressStandby DaemonFeature = "ingressStandby"

// IngressMode is where the edge Caddy listens.
type IngressMode string

// Ingress modes.
const (
	// IngressStandby: loopback ports only (LR_INGRESS_STANDBY_PORTS, default
	// 127.0.0.1:18080 and 127.0.0.1:18443), certificates only by DNS-01.
	IngressStandby IngressMode = "standby"
	// IngressPublic: 80 and 443 on every address (the default).
	IngressPublic IngressMode = "public"
)

var ingressModes = []string{string(IngressStandby), string(IngressPublic)}

// ProtocolSchema implements SchemaDescriber.
func (IngressMode) ProtocolSchema() ScalarSchema { return enumSchema(ingressModes) }

// Validate checks the value.
func (v IngressMode) Validate() error { return checkEnum("ingress mode", string(v), ingressModes) }

// CaddySpec is the edge Caddy system container and where it listens.
type CaddySpec struct {
	SystemContainer
	// Ingress is "standby" while another program serves 80/443 on this
	// server (D141). Omitted: public.
	Ingress IngressMode `json:"ingress,omitzero" lr:"feature=ingressStandby"`
}

// Standby reports whether Caddy should listen on loopback only.
func (c CaddySpec) Standby() bool { return c.Enabled && c.Ingress == IngressStandby }

// IngressStandbyStatus is Report.ingress.standby: sent while the applied
// config is the standby one (D141).
type IngressStandbyStatus struct {
	// HTTPPort and HTTPSPort are the loopback ports Caddy listens on.
	HTTPPort  Port `json:"httpPort"`
	HTTPSPort Port `json:"httpsPort"`
	// Ports are the host's ports 80 and 443: free, or the program that holds them.
	Ports []PublicPortStatus `json:"ports" jsonschema:"maxItems=2"`
}

// PublicPortStatus is one of the host's public web ports.
type PublicPortStatus struct {
	Port Port `json:"port"`
	// Free is true when nothing listens on the port, on any address.
	Free bool `json:"free"`
	// Process is the program that listens on it (/proc/<pid>/comm), if found:
	// docker-proxy for a container's published port.
	Process string `json:"process,omitzero" jsonschema:"maxLength=64"`
}

func (s *IngressStandbyStatus) validate(e *errs, p string) {
	e.check(p+".httpPort", s.HTTPPort)
	e.check(p+".httpsPort", s.HTTPSPort)
	checkCount(e, p+".ports", len(s.Ports), 0, 2)
	for i, port := range s.Ports {
		q := idx(p+".ports", i)
		e.check(q+".port", port.Port)
		checkText(e, q+".process", port.Process, maxIngressProcess)
		if hasControl(port.Process) {
			e.addf(q+".process", "contains control characters")
		}
		if port.Free && port.Process != "" {
			e.addf(q+".process", "is only set for a port in use")
		}
	}
}
