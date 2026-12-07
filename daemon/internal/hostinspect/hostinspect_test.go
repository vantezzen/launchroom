package hostinspect

import (
	"bytes"
	"context"
	"crypto/ecdh"
	"crypto/rand"
	"encoding/json"
	"errors"
	"log/slog"
	"slices"
	"strings"
	"testing"
	"time"

	"github.com/vantezzen/launchroom/daemon/internal/docker"
	"github.com/vantezzen/launchroom/daemon/internal/guard/guardapi"
	"github.com/vantezzen/launchroom/daemon/internal/identity"
	"github.com/vantezzen/launchroom/daemon/internal/sealed"
	"github.com/vantezzen/launchroom/daemon/internal/state"
)

var now = time.Date(2026, 12, 7, 10, 0, 0, 0, time.UTC)

type fake struct {
	sw         guardapi.HostInspectionStatus
	list       []guardapi.ForeignContainerSummary
	containers map[string]guardapi.ForeignContainer
	images     map[string]docker.ImageDefaults
	volumes    []guardapi.ForeignVolume
	networks   map[string]guardapi.ForeignNetwork
}

func (f *fake) HostInspection(context.Context) (guardapi.HostInspectionStatus, error) {
	return f.sw, nil
}
func (f *fake) ForeignContainers(context.Context) ([]guardapi.ForeignContainerSummary, error) {
	return f.list, nil
}

func (f *fake) ForeignContainer(_ context.Context, id string) (guardapi.ForeignContainer, error) {
	c, ok := f.containers[id]
	if !ok {
		return c, docker.ErrNotFound
	}
	return c, nil
}
func (f *fake) ForeignVolumes(context.Context) ([]guardapi.ForeignVolume, error) {
	return f.volumes, nil
}
func (f *fake) ForeignNetwork(_ context.Context, ref string) (guardapi.ForeignNetwork, error) {
	n, ok := f.networks[ref]
	if !ok {
		return n, errors.New("refused")
	}
	return n, nil
}

func (f *fake) ImageDefaults(_ context.Context, ref string) (docker.ImageDefaults, error) {
	d, ok := f.images[ref]
	if !ok {
		return d, docker.ErrNotFound
	}
	return d, nil
}

func (f *fake) VolumeSizes(context.Context) (map[string]int64, error) {
	return map[string]int64{"shop_db-data": 734003200}, nil
}

func (f *fake) DockerFacts(context.Context) (docker.EngineFacts, error) {
	return docker.EngineFacts{Version: "29.9.1", Swarm: "inactive"}, nil
}

const (
	webID = "1111111111111111111111111111111111111111111111111111111111111111"
	dbID  = "2222222222222222222222222222222222222222222222222222222222222222"
	webIm = "sha256:aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa"
	dbIm  = "sha256:bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb"
)

func shop() *fake {
	return &fake{
		sw: guardapi.HostInspectionStatus{Read: true, Until: now.Add(24 * time.Hour)},
		list: []guardapi.ForeignContainerSummary{
			{ID: webID, Names: []string{"/shop-web-1"}, State: "running", ImageID: webIm},
			{ID: dbID, Names: []string{"/shop-db-1"}, State: "running", ImageID: dbIm},
			{ID: strings.Repeat("3", 64), Names: []string{"/gone"}},
		},
		containers: map[string]guardapi.ForeignContainer{
			webID: {
				ID: webID, Name: "/shop-web-1", Created: "2026-11-01T10:00:00.123Z", Image: webIm,
				State: guardapi.ForeignContainerState{Status: "running", Running: true, StartedAt: "2026-11-01T10:00:01Z", FinishedAt: "0001-01-01T00:00:00Z"},
				Config: guardapi.ForeignConfig{
					Image: "ghcr.io/acme/shop:1.4",
					Env:   []string{"PATH=/usr/local/bin:/usr/bin", "NODE_ENV=production", "DATABASE_URL=postgres://shop:hunter2@db:5432/shop", "bad\x01name=x"},
					Cmd:   []string{"node", "server.js", "--secret=s3cr3t"}, ExposedPorts: map[string]struct{}{"3000/tcp": {}},
					Labels: map[string]string{
						"com.docker.compose.project": "shop", "com.docker.compose.service": "web",
						"com.docker.compose.depends_on":                 "db:service_started:false",
						"traefik.http.routers.web.rule":                 "Host(`shop.example.com`)",
						"traefik.http.middlewares.auth.basicauth.users": "admin:$apr1$hash",
						"app.api_token":                                 "tok_123",
					},
				},
				HostConfig: guardapi.ForeignHostConfig{NetworkMode: "shop_default", RestartPolicy: guardapi.ForeignRestartPolicy{Name: "unless-stopped"},
					PortBindings: map[string][]guardapi.ForeignPortBinding{"3000/tcp": {{HostIP: "127.0.0.1", HostPort: "3000"}}}},
				Mounts: []guardapi.ForeignMount{
					{Type: "bind", Source: "/var/run/docker.sock", Destination: "/var/run/docker.sock"},
					{Type: "bind", Source: "/srv/shop/uploads", Destination: "/app/uploads", RW: true},
				},
				Networks: map[string]guardapi.ForeignEndpoint{"shop_default": {IPAddress: "172.20.0.3", Aliases: []string{"web", "shop-web-1", webID[:12]}}},
			},
			dbID: {
				ID: dbID, Name: "/shop-db-1", Created: "2026-11-01T10:00:00Z", Image: dbIm,
				State: guardapi.ForeignContainerState{Status: "running", Running: true},
				Config: guardapi.ForeignConfig{
					Image: "postgres:16", Env: []string{"PGDATA=/var/lib/postgresql/data", "POSTGRES_PASSWORD=pgpass"},
					Cmd: []string{"postgres"}, Entrypoint: []string{"docker-entrypoint.sh"},
					Labels: map[string]string{"com.docker.compose.project": "shop", "com.docker.compose.service": "db"},
				},
				HostConfig: guardapi.ForeignHostConfig{NetworkMode: "shop_default", Privileged: true},
				Mounts:     []guardapi.ForeignMount{{Type: "volume", Name: "shop_db-data", Destination: "/var/lib/postgresql/data", RW: true}},
				Networks:   map[string]guardapi.ForeignEndpoint{"shop_default": {IPAddress: "172.20.0.2", Aliases: []string{"db"}}},
			},
		},
		images: map[string]docker.ImageDefaults{
			webIm: {Env: []string{"PATH=/usr/local/bin:/usr/bin", "NODE_ENV=development"}, Cmd: []string{"node", "index.js"}},
			dbIm:  {Env: []string{"PGDATA=/var/lib/postgresql/data"}, Cmd: []string{"postgres"}, Entrypoint: []string{"docker-entrypoint.sh"}, RepoDigests: []string{"postgres@sha256:" + strings.Repeat("c", 64)}},
		},
		volumes: []guardapi.ForeignVolume{
			{Name: "shop_db-data", Driver: "local", Labels: map[string]string{"com.docker.compose.project": "shop"}},
			{Name: "bound", Driver: "local", BindsHostPath: true},
		},
		networks: map[string]guardapi.ForeignNetwork{"shop_default": {Name: "shop_default", Driver: "bridge", Scope: "local", Subnets: []string{"172.20.0.0/16"}, Labels: map[string]string{"com.docker.compose.project": "shop"}}},
	}
}

func key(t *testing.T) (*ecdh.PrivateKey, state.X25519Key) {
	t.Helper()
	priv, err := ecdh.X25519().GenerateKey(rand.Reader)
	if err != nil {
		t.Fatal(err)
	}
	return priv, state.X25519Key(identity.FormatSealingKey(priv.PublicKey()))
}

func TestInspectProjectsAndSeals(t *testing.T) {
	priv, pub := key(t)
	var logs bytes.Buffer
	res, err := Inspect(t.Context(), Options{Docker: shop(), Now: func() time.Time { return now }, Log: slog.New(slog.NewJSONHandler(&logs, nil))}, &state.HostInspectionSpec{SealTo: pub})
	if err != nil {
		t.Fatal(err)
	}
	c := state.TaskCompletion{TypeMeta: state.TypeMeta{APIVersion: state.APIVersion, Kind: state.KindTaskCompletion}, Attempt: 1, Outcome: state.OutcomeSucceeded,
		TaskResults: state.TaskResults{HostInspection: res}}
	if err := c.Validate(); err != nil {
		t.Fatalf("result does not validate: %v", err)
	}
	raw, _ := json.Marshal(res)
	for _, secret := range []string{"hunter2", "pgpass", "s3cr3t", "$apr1$hash", "tok_123", "production"} {
		if strings.Contains(string(raw), secret) {
			t.Errorf("clear result carries %q", secret)
		}
		if strings.Contains(logs.String(), secret) {
			t.Errorf("log carries %q", secret)
		}
	}
	for _, name := range []string{"shop-web-1", "shop_db-data", "DATABASE_URL"} {
		if strings.Contains(logs.String(), name) {
			t.Errorf("log carries %q (counts only)", name)
		}
	}
	if len(res.Containers) != 2 || !res.Truncated { // "bad\x01name" is left out
		t.Fatalf("containers %d truncated %v", len(res.Containers), res.Truncated)
	}
	db, web := res.Containers[0], res.Containers[1]
	if db.Name != "shop-db-1" || web.Name != "shop-web-1" {
		t.Fatalf("order: %s %s", db.Name, web.Name)
	}
	if !slices.Equal(web.EnvKeys, []string{"DATABASE_URL", "NODE_ENV"}) || !slices.Equal(db.EnvKeys, []string{"POSTGRES_PASSWORD"}) {
		t.Fatalf("env keys: %v %v", web.EnvKeys, db.EnvKeys)
	}
	if web.Compose == nil || web.Compose.Project != "shop" || web.Compose.Service != "web" || !slices.Equal(web.Compose.DependsOn, []string{"db"}) {
		t.Fatalf("compose: %+v", web.Compose)
	}
	if web.Labels["traefik.http.routers.web.rule"] == "" || !slices.Equal(web.SealedLabels, []string{"app.api_token", "traefik.http.middlewares.auth.basicauth.users"}) {
		t.Fatalf("labels: %v sealed %v", web.Labels, web.SealedLabels)
	}
	if !web.CustomCommand || db.CustomCommand {
		t.Fatalf("custom command: web %v db %v", web.CustomCommand, db.CustomCommand)
	}
	if !slices.Equal(web.Flags, []state.ForeignFlag{state.FlagSocketMount}) || !slices.Equal(db.Flags, []state.ForeignFlag{state.FlagPrivileged}) {
		t.Fatalf("flags: %v %v", web.Flags, db.Flags)
	}
	if len(web.Ports) != 1 || web.Ports[0].HostPort != 3000 || web.Ports[0].HostIP != "127.0.0.1" {
		t.Fatalf("ports: %+v", web.Ports)
	}
	if len(web.Networks) != 1 || web.Networks[0].IPv4 != "172.20.0.3" || slices.Contains(web.Networks[0].Aliases, webID[:12]) {
		t.Fatalf("networks: %+v", web.Networks)
	}
	if len(db.ImageDigests) != 1 || len(web.ImageDigests) != 0 || web.StartedAt == nil || web.FinishedAt != nil {
		t.Fatalf("image digests / times: %v %v %v %v", db.ImageDigests, web.ImageDigests, web.StartedAt, web.FinishedAt)
	}
	if len(res.Volumes) != 2 || res.Volumes[1].Name != "shop_db-data" || res.Volumes[1].SizeBytes != 734003200 ||
		!slices.Equal(res.Volumes[1].UsedBy, []string{"shop-db-1"}) || res.Volumes[0].SizeBytes != -1 || !res.Volumes[0].BindsHostPath {
		t.Fatalf("volumes: %+v", res.Volumes)
	}
	if len(res.Networks) != 1 || !slices.Equal(res.Networks[0].Subnets, []string{"172.20.0.0/16"}) || res.Networks[0].Project != "shop" {
		t.Fatalf("networks: %+v", res.Networks)
	}

	// The sealed values open only with the task's key.
	plain, err := sealed.Open(res.Sealed, priv)
	if err != nil {
		t.Fatal(err)
	}
	var vals state.HostInspectionValues
	if err := json.Unmarshal(plain, &vals); err != nil {
		t.Fatal(err)
	}
	w := vals[webID]
	if w.Env["DATABASE_URL"] != "postgres://shop:hunter2@db:5432/shop" || w.Env["NODE_ENV"] != "production" || w.Env["PATH"] != "" ||
		w.Labels["app.api_token"] != "tok_123" || !slices.Equal(w.Cmd, []string{"node", "server.js", "--secret=s3cr3t"}) {
		t.Fatalf("web values: %+v", w)
	}
	if d := vals[dbID]; d.Env["POSTGRES_PASSWORD"] != "pgpass" || d.Cmd != nil || d.Entrypoint != nil {
		t.Fatalf("db values: %+v", d)
	}
	other, _ := key(t)
	if _, err := sealed.Open(res.Sealed, other); err == nil {
		t.Fatal("sealed values open with another key")
	}
}

func TestInspectRefusesWithoutTheSwitch(t *testing.T) {
	_, pub := key(t)
	for name, sw := range map[string]guardapi.HostInspectionStatus{
		"off":     {},
		"expired": {Read: true, Until: now},
	} {
		f := shop()
		f.sw = sw
		if _, err := Inspect(t.Context(), Options{Docker: f, Now: func() time.Time { return now }}, &state.HostInspectionSpec{SealTo: pub}); !errors.Is(err, docker.ErrHostInspectionOff) {
			t.Errorf("%s: %v", name, err)
		}
	}
}

func TestSecretLabel(t *testing.T) {
	for k, want := range map[string]bool{
		"traefik.http.middlewares.a.basicauth.users": true, "app.DB_PASSWORD": true, "x.api-key": true, "x.key": true,
		"vault.token": true, "traefik.http.routers.web.rule": false, "com.docker.compose.project": false, "monkey.name": false,
		"keycloak.realm": false, "caddy": false, "VIRTUAL_HOST": false,
	} {
		if got := SecretLabel(k); got != want {
			t.Errorf("SecretLabel(%q) = %v", k, got)
		}
	}
}

func TestSealDropsWhatDoesNotFit(t *testing.T) {
	_, pub := key(t)
	p, _ := identity.ParseSealingKey(string(pub))
	vals := state.HostInspectionValues{}
	big := strings.Repeat("x", 30<<10)
	for i := range 40 {
		id := strings.Repeat(string(rune('a'+i%26)), 63) + string(rune('0'+i%10))
		env := map[string]string{}
		for j := range 1 {
			env["V"+string(rune('A'+j))] = big
		}
		vals[id] = state.ForeignContainerValues{Env: env}
	}
	box, trunc, err := seal(vals, p, rand.Reader)
	if err != nil || box.Validate() != nil {
		t.Fatalf("seal: %v", err)
	}
	if !trunc {
		t.Fatal("not marked truncated")
	}
}
