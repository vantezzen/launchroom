package docker

import (
	"fmt"
	"net/http"
	"net/http/httptest"
	"strings"
	"sync/atomic"
	"testing"
	"time"
)

// A list with a container Docker is stuck on answers soon, says so, and asks
// about it only once until Docker answered.
func TestListWithASilentContainer(t *testing.T) {
	const labels = `{"launchroom.managed":"true","launchroom.server":"srv_X"}`
	const share, local = "lr-v_0123456789abcdef", "lr-v_fedcba9876543210"
	var asked atomic.Int32
	release := make(chan struct{})
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		w.Header().Set("Content-Type", "application/json")
		inspect := func(id string) {
			_, _ = fmt.Fprintf(w, `{"Id":%q,"Name":"/lr-%s","Config":{"Labels":%s},"State":{"Status":"running","Running":true,"Pid":7}}`, id, id, labels)
		}
		switch p := r.URL.Path; {
		case strings.HasSuffix(p, "/_ping"):
			w.Header().Set("Api-Version", "1.51")
			_, _ = w.Write([]byte("OK"))
		case strings.HasSuffix(p, "/containers/json"):
			_, _ = fmt.Fprintf(w, `[{"Id":"stuck","Names":["/lr-stuck"],"Labels":%s,"State":"created","Mounts":[{"Type":"volume","Name":%q}]},
				{"Id":"fine","Names":["/lr-fine"],"Labels":%s,"State":"running","Mounts":[{"Type":"volume","Name":%q}]}]`, labels, share, labels, local)
		case strings.HasSuffix(p, "/volumes"):
			_, _ = fmt.Fprintf(w, `{"Volumes":[{"Name":%q,"Labels":%s,"Options":{"type":"nfs","device":":/data","o":"addr=192.168.1.20,port=2049,vers=4.2,proto=tcp,hard,timeo=600,retrans=2,nosuid,nodev"}},{"Name":%q,"Labels":%s}]}`, share, labels, local, labels)
		case strings.HasSuffix(p, "/containers/fine/json"):
			inspect("fine")
		case strings.HasSuffix(p, "/containers/stuck/json"):
			asked.Add(1)
			<-release
			inspect("stuck")
		default:
			w.WriteHeader(http.StatusNotFound)
		}
	}))
	defer srv.Close()
	e, err := NewEngine(EngineOptions{ServerID: "srv_X", Host: "tcp://" + strings.TrimPrefix(srv.URL, "http://")})
	if err != nil {
		t.Fatal(err)
	}
	defer func() { _ = e.Close() }()
	list := func() (stuck, fine Container) {
		t.Helper()
		cs, err := e.ListContainers(t.Context(), nil)
		if err != nil || len(cs) != 2 {
			t.Fatalf("%+v %v", cs, err)
		}
		return cs[0], cs[1]
	}
	start := time.Now()
	stuck, fine := list()
	if d := time.Since(start); d > answerWithin+2*time.Second {
		t.Fatalf("took %s", d)
	}
	if !stuck.NoAnswer || !stuck.Remote || stuck.State != StateCreated || stuck.Name != "lr-stuck" || len(stuck.Volumes) != 1 {
		t.Fatalf("%+v", stuck)
	}
	if fine.NoAnswer || fine.Remote || fine.Pid != 7 {
		t.Fatalf("%+v", fine)
	}
	start = time.Now()
	if stuck, _ = list(); !stuck.NoAnswer || time.Since(start) > time.Second || asked.Load() != 1 {
		t.Fatalf("asked %d times, %s", asked.Load(), time.Since(start))
	}
	close(release)
	for range 100 {
		if stuck, _ = list(); !stuck.NoAnswer {
			break
		}
		time.Sleep(20 * time.Millisecond)
	}
	if stuck.NoAnswer || !stuck.Remote || !stuck.Running() {
		t.Fatalf("after the answer: %+v", stuck)
	}
}
