// Package docker is the daemon's thin layer over the Docker Engine API: the
// Engine client used by the reconciler (docs/10 §4), which only ever touches
// objects labelled launchroom.managed=true, and the pure conversion from a
// validated WorkloadSpec to the container-create configuration, with the
// policy floor applied before and after (docs/03 §8).
package docker

import (
	"errors"
	"fmt"
	"net/netip"
	"slices"
	"strconv"
	"strings"
	"time"

	"github.com/moby/moby/api/types/container"
	"github.com/moby/moby/api/types/network"

	"github.com/vantezzen/launchroom/daemon/internal/names"
	"github.com/vantezzen/launchroom/daemon/internal/policy"
	"github.com/vantezzen/launchroom/daemon/internal/secret"
	"github.com/vantezzen/launchroom/daemon/internal/state"
)

// WorkloadInput is everything needed to build one container. Env holds the
// decrypted environment; it never leaves memory except via the Engine API.
type WorkloadInput struct {
	ServerID state.ServerID
	Spec     state.WorkloadSpec
	Env      map[string]secret.Secret
	// Networks and Volumes resolve protocol ids to host-side names from the NodeState.
	Networks map[state.NetworkID]state.HostName
	Volumes  map[state.VolumeID]VolumeRef
	// Task makes the container the one-off container of a run_once task:
	// named and labelled for the task instead of a workload (Spec.ID is
	// unused), so the reconciler never treats it as one.
	Task state.TaskID
	// OwnInit: the image's entrypoint is its own init and must be PID 1
	// (ImageConfig.OwnInit). Without a command override the container then
	// runs without Docker's init, with a typed stop (SIGTERM, 10 s unless
	// the spec sets one) as the policy floor requires.
	OwnInit bool
	// MeshIP is this server's mesh address; required if Spec.PublishOnMesh is set.
	MeshIP netip.Addr
}

// ContainerCreate is the input of ContainerCreate in the Engine API.
type ContainerCreate struct {
	Name       string
	Config     *container.Config
	HostConfig *container.HostConfig
	Networking *network.NetworkingConfig
	// Files are written into the container after it is created and before
	// it starts (WorkloadSpec.files, see ConfigFilesTar).
	Files []state.ConfigFile
}

// BuildContainer converts a validated WorkloadSpec into container-create
// options with the hardened defaults. It enforces policy.Check on the input
// and policy.CheckContainer on the output and fails if either rejects.
func BuildContainer(in WorkloadInput, pc policy.Config) (*ContainerCreate, error) {
	spec := in.Spec
	if err := in.ServerID.Validate(); err != nil {
		return nil, err
	}
	name := names.WorkloadContainer(spec.ID)
	if in.Task != "" {
		if err := in.Task.Validate(); err != nil {
			return nil, err
		}
		name = names.RunOnceContainer(in.Task)
	} else if err := spec.ID.Validate(); err != nil {
		return nil, err
	}
	if err := policy.Check(spec, pc); err != nil {
		return nil, err
	}

	env, err := buildEnv(in.Env)
	if err != nil {
		return nil, err
	}

	cfg := &container.Config{
		Image:      string(spec.Image),
		Entrypoint: slices.Clone(spec.Command),
		Cmd:        slices.Clone(spec.Args),
		Env:        env,
		Labels: map[string]string{
			names.LabelManaged:     "true",
			names.LabelServer:      string(in.ServerID),
			names.LabelService:     string(spec.Service),
			names.LabelEnvironment: string(spec.Environment),
			names.LabelDeployment:  string(spec.Deployment),
		},
	}
	if in.Task != "" {
		cfg.Labels[names.LabelTask] = string(in.Task)
	} else {
		cfg.Labels[names.LabelWorkload] = string(spec.ID)
	}

	pids := int64(spec.Resources.Pids)
	memory := int64(spec.Resources.MemoryMB) * 1024 * 1024
	hc := policy.BaseHostConfig()
	hc.RestartPolicy = container.RestartPolicy{Name: container.RestartPolicyMode(spec.Restart)}
	hc.Init = ptr(true)
	hc.Resources = container.Resources{
		NanoCPUs:   int64(spec.Resources.CPUs * 1e9),
		Memory:     memory,
		MemorySwap: memory, // no swap beyond the memory limit
		PidsLimit:  &pids,
	}
	for _, c := range spec.Capabilities {
		hc.CapAdd = append(hc.CapAdd, string(c))
	}
	if st := spec.Stop; st != nil {
		// Set on the container, so Docker uses them on every stop (also
		// when the host restarts); the reconciler waits at least the
		// timeout (docker.Container.StopTimeout).
		cfg.StopSignal = string(st.Signal)
		cfg.StopTimeout = ptr(int(st.Timeout.Std() / time.Second))
		hc.Init = ptr(!st.NoInit)
	}

	if in.OwnInit && len(spec.Command) == 0 && in.Task == "" {
		hc.Init = ptr(false)
		if cfg.StopSignal == "" {
			cfg.StopSignal = string(state.SignalTerm)
			cfg.StopTimeout = ptr(10)
		}
	}

	// Runtime options (D130), bounded by policy.Check above.
	cfg.User = string(spec.User)
	if spec.ShmSizeMB > 0 {
		hc.ShmSize = int64(spec.ShmSizeMB) << 20
	}
	for _, t := range spec.Tmpfs {
		if hc.Tmpfs == nil {
			hc.Tmpfs = map[string]string{}
		}
		hc.Tmpfs[string(t.Target)] = policy.TmpfsOptions(t.SizeMB)
	}

	for _, m := range spec.Mounts {
		ref, ok := in.Volumes[m.Volume]
		if !ok {
			return nil, fmt.Errorf("docker: workload %s mounts unknown volume %s", spec.ID, m.Volume)
		}
		hc.Mounts = append(hc.Mounts, VolumeMount(ref.Name, ref.Storage, string(m.Target), m.ReadOnly))
		if ref.NoRestart {
			// launchroomd applies spec.restart itself (reconcile/restarts.go).
			hc.RestartPolicy = container.RestartPolicy{Name: container.RestartPolicyDisabled}
		}
	}

	if spec.Port != nil {
		port, ok := network.PortFrom(uint16(*spec.Port), network.TCP) //nolint:gosec // validated range 1-65535
		if !ok {
			return nil, fmt.Errorf("docker: invalid port %d", *spec.Port)
		}
		cfg.ExposedPorts = network.PortSet{port: {}}
		if spec.PublishOnMesh != nil {
			if !in.MeshIP.IsValid() || in.MeshIP.IsUnspecified() {
				return nil, fmt.Errorf("docker: workload %s publishes on the mesh but this server has no mesh IP", spec.ID)
			}
			hc.PortBindings = network.PortMap{port: {{
				HostIP:   in.MeshIP,
				HostPort: strconv.Itoa(int(spec.PublishOnMesh.Port)),
			}}}
			// Extra private ports (D137): published on the mesh IP only, like the main one.
			for _, x := range spec.PublishOnMesh.Extra {
				extra, ok := network.PortFrom(uint16(x.Target), network.TCP) //nolint:gosec // validated range 1-65535
				if !ok {
					return nil, fmt.Errorf("docker: invalid port %d", x.Target)
				}
				cfg.ExposedPorts[extra] = struct{}{}
				hc.PortBindings[extra] = []network.PortBinding{{HostIP: in.MeshIP, HostPort: strconv.Itoa(int(x.Port))}}
			}
		}
	}

	nc := &network.NetworkingConfig{EndpointsConfig: map[string]*network.EndpointSettings{}}
	for i, att := range spec.Networks {
		name, ok := in.Networks[att.Network]
		if !ok {
			return nil, fmt.Errorf("docker: workload %s attaches unknown network %s", spec.ID, att.Network)
		}
		if i == 0 {
			hc.NetworkMode = container.NetworkMode(name)
		}
		aliases := make([]string, len(att.Aliases))
		for j, a := range att.Aliases {
			aliases[j] = string(a)
		}
		nc.EndpointsConfig[string(name)] = &network.EndpointSettings{Aliases: aliases}
	}
	if hc.NetworkMode == "" {
		return nil, fmt.Errorf("docker: workload %s has no network", spec.ID)
	}

	if err := policy.CheckContainer(cfg, hc, pc); err != nil {
		return nil, fmt.Errorf("docker: generated config violates the policy floor (bug): %w", err)
	}
	return &ContainerCreate{Name: name, Config: cfg, HostConfig: hc, Networking: nc, Files: slices.Clone(spec.Files)}, nil
}

// buildEnv renders KEY=value pairs sorted by key, rejecting keys that are not
// portable identifiers and values containing NUL bytes.
func buildEnv(env map[string]secret.Secret) ([]string, error) {
	keys := make([]string, 0, len(env))
	for k := range env {
		keys = append(keys, k)
	}
	slices.Sort(keys)
	out := make([]string, 0, len(keys))
	var errs []error
	for _, k := range keys {
		if !state.IsEnvName(k) {
			errs = append(errs, fmt.Errorf("docker: invalid env key %q", k))
			continue
		}
		v := env[k].Reveal()
		if strings.ContainsRune(v, 0) {
			errs = append(errs, fmt.Errorf("docker: env %s contains a NUL byte", k))
			continue
		}
		out = append(out, k+"="+v)
	}
	if err := errors.Join(errs...); err != nil {
		return nil, err
	}
	return out, nil
}

func ptr[T any](v T) *T { return &v }
