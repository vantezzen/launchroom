package backup

import (
	"archive/tar"
	"bufio"
	"bytes"
	"compress/gzip"
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"os"
	"path"
	"regexp"
	"strconv"
	"strings"
	"time"

	"github.com/vantezzen/launchroom/daemon/internal/dbengine"
	"github.com/vantezzen/launchroom/daemon/internal/docker"
	"github.com/vantezzen/launchroom/daemon/internal/secret"
	"github.com/vantezzen/launchroom/daemon/internal/state"
	"github.com/vantezzen/launchroom/daemon/internal/transfer"
)

// Meilisearch (D161, docs/14 §17). Backups and exports are Meilisearch
// dumps: POST /dumps writes a gzipped tar into the volume's dumps folder,
// launchroomd streams it out through the Engine API archive endpoint and
// removes it. A dump is version-portable (it loads into the same or any
// newer release), unlike a snapshot, which only the release that made it
// opens; every minor release changes the database format, so dumps are
// what restores, copies, moves and upgrades need.
//
// Meilisearch loads a dump only when it starts (--import-dump), and only
// into an empty database. So every load (a restore, an import, the copy of
// an upgrade) runs the same steps, meiliLoad:
//
//  1. the dump is laid into the running workload's volume
//     (/meili_data/.launchroom/load-<random>.dump);
//  2. launchroomd holds the workload stopped (Options.HoldStopped: the
//     reconciler keeps the container stopped until released);
//  3. a throwaway of the workload's own image, without network, imports
//     the dump into a new database folder next to the current one, on the
//     same volume, and answers /health once the import finished;
//  4. its indexes and documents are counted, it is stopped, and a second
//     throwaway swaps the folders (the current one moved aside, the new one
//     in its place) and removes the working folder;
//  5. the workload starts again on the new folder, and its counts are
//     compared with the throwaway's.
//
// A failure before the swap leaves the current database untouched. The
// workload's own API keys are not part of the data: Meilisearch derives
// them from the master key, which stays the workload's, and launchroomd
// creates launchroom's keys again after every start (WorkloadSpec.meilisearch).
//
// The API is reached with the image's curl inside the container (the
// throwaways have no network); the master key goes in curl's config on
// stdin, never argv.

// MeilisearchFile is the restic --stdin-filename of Meilisearch backups.
const MeilisearchFile = "meilisearch.dump"

const (
	meiliData = "/meili_data"
	// meiliWork is launchroom's working folder in the volume (dumps being
	// loaded, the new and the previous database during a load).
	meiliWork    = meiliData + "/.launchroom"
	meiliDumpDir = meiliData + "/dumps"
	meiliDBPath  = meiliData + "/data.ms"
	helperLoad   = "load"
	// meiliHealthy is how long a restarted workload may take to answer
	// after a load (it opens the database it was handed).
	meiliHealthy = 5 * time.Minute
	familyMeili  = "Meilisearch"
)

var (
	reDumpUID = regexp.MustCompile(`^[0-9]{8}-[0-9]{6,12}$`)
	// reMeiliKey: printable ASCII without quote and backslash (curl config).
	reMeiliKey = regexp.MustCompile(`^[\x21\x23-\x5b\x5d-\x7e]{16,256}$`)
)

// meiliKey is the workload's master key, checked before it goes into curl's config.
func meiliKey(env map[string]secret.Secret) (string, error) {
	l, err := dbengine.LoginOf(state.EngineMeilisearch, env)
	if err != nil {
		return "", err
	}
	if !reMeiliKey.MatchString(l.Password) {
		return "", errors.New("backup: MEILI_MASTER_KEY must be 16 to 256 printable characters without quotes or backslashes")
	}
	return l.Password, nil
}

// meiliCall sends one request to the Meilisearch inside container id
// (key "" sends none: the throwaways run without a master key).
func meiliCall(ctx context.Context, ex docker.Execer, id, key, method, apiPath string) (int, []byte, error) {
	var cfg strings.Builder
	cfg.WriteString("url = \"http://127.0.0.1:7700" + apiPath + "\"\n")
	cfg.WriteString("request = \"" + method + "\"\n")
	cfg.WriteString("silent\nshow-error\nmax-time = 120\n")
	cfg.WriteString("write-out = \"\\n%{http_code}\"\n")
	if key != "" {
		cfg.WriteString("header = \"Authorization: Bearer " + key + "\"\n")
	}
	var out bytes.Buffer
	res, err := ex.ExecStream(ctx, id, docker.ExecOptions{Argv: []string{"curl", "-K", "-"}, Stdin: strings.NewReader(cfg.String()), Stdout: &limitedWriter{w: &out, n: 8 << 20}})
	switch {
	case err != nil:
		return 0, nil, fmt.Errorf("backup: calling meilisearch: %w", err)
	case res.ExitCode != 0:
		return 0, nil, fmt.Errorf("backup: meilisearch did not answer (curl exit %d): %s", res.ExitCode, secret.NewMasker(key).Mask(firstLines(res.Stderr)))
	}
	body := out.Bytes()
	i := bytes.LastIndexByte(body, '\n')
	if i < 0 {
		return 0, nil, errors.New("backup: unexpected answer from meilisearch")
	}
	status, err := strconv.Atoi(strings.TrimSpace(string(body[i+1:])))
	if err != nil {
		return 0, nil, errors.New("backup: unexpected answer from meilisearch")
	}
	return status, body[:i], nil
}

// meiliFail is a Meilisearch error answer as text (code and message, never a key).
func meiliFail(what string, status int, body []byte) error {
	var e struct {
		Message string `json:"message"`
		Code    string `json:"code"`
	}
	_ = json.Unmarshal(body, &e)
	if e.Message != "" {
		return fmt.Errorf("backup: %s: meilisearch answered %d: %s", what, status, state.Clip(e.Message, 200))
	}
	return fmt.Errorf("backup: %s: meilisearch answered %d", what, status)
}

type meiliTaskState struct {
	Status  string `json:"status"`
	Details struct {
		DumpUID string `json:"dumpUid"`
	} `json:"details"`
	Error *struct {
		Message string `json:"message"`
	} `json:"error"`
}

// meiliCreateDump asks the running server for a dump, waits for it and
// returns the file's path inside the container.
func (e *Engine) meiliCreateDump(ctx context.Context, ex docker.Execer, id, key string) (string, error) {
	status, body, err := meiliCall(ctx, ex, id, key, "POST", "/dumps")
	if err != nil {
		return "", err
	}
	if status != 202 {
		return "", meiliFail("creating a dump", status, body)
	}
	var enq struct {
		TaskUID *int64 `json:"taskUid"`
	}
	if err := json.Unmarshal(body, &enq); err != nil || enq.TaskUID == nil || *enq.TaskUID < 0 {
		return "", errors.New("backup: meilisearch did not name the dump task")
	}
	task := "/tasks/" + strconv.FormatInt(*enq.TaskUID, 10)
	for {
		status, body, err := meiliCall(ctx, ex, id, key, "GET", task)
		if err != nil {
			return "", err
		}
		if status != 200 {
			return "", meiliFail("reading the dump task", status, body)
		}
		var t meiliTaskState
		if err := json.Unmarshal(body, &t); err != nil {
			return "", fmt.Errorf("backup: reading the dump task: %w", err)
		}
		switch t.Status {
		case "succeeded":
			if !reDumpUID.MatchString(t.Details.DumpUID) {
				return "", errors.New("backup: meilisearch named an unexpected dump file")
			}
			return meiliDumpDir + "/" + t.Details.DumpUID + ".dump", nil
		case "failed", "canceled":
			msg := t.Status
			if t.Error != nil {
				msg = state.Clip(t.Error.Message, 200)
			}
			return "", fmt.Errorf("backup: meilisearch could not create the dump: %s", msg)
		}
		select {
		case <-ctx.Done():
			return "", ctx.Err()
		case <-time.After(e.o.PollEvery):
		}
	}
}

// meiliDump writes a fresh dump of the running workload (container id) to w.
func (e *Engine) meiliDump(ctx context.Context, id string, env map[string]secret.Secret, w io.Writer) error {
	if e.o.Runtime == nil {
		return fmt.Errorf("backup: meilisearch dumps need the archive API: %w", ErrUnsupported)
	}
	key, err := meiliKey(env)
	if err != nil {
		return err
	}
	file, err := e.meiliCreateDump(ctx, e.o.Runtime, id, key)
	if err != nil {
		return err
	}
	defer e.removeIn(ctx, id, file)
	rc, err := e.o.Runtime.StreamFromContainer(ctx, id, file)
	if err != nil {
		return fmt.Errorf("backup: reading the meilisearch dump: %w", err)
	}
	defer func() { _ = rc.Close() }()
	return untarOne(rc, path.Base(file), w)
}

// removeIn deletes one file or folder launchroom made inside a container
// (fixed argv, a generated path under the volume).
func (e *Engine) removeIn(ctx context.Context, id, p string) {
	if !strings.HasPrefix(p, meiliData+"/") || strings.Contains(p, "..") {
		return
	}
	rctx, cancel := context.WithTimeout(context.WithoutCancel(ctx), time.Minute)
	defer cancel()
	_, _ = e.o.Runtime.ExecStream(rctx, id, docker.ExecOptions{Argv: []string{"rm", "-rf", p}})
}

// layFile copies size bytes from src into the container as dir/name (both
// relative to root), owned by root: Meilisearch runs as root without
// capabilities, so it can only write what root owns.
func layFile(ctx context.Context, rt docker.VolumeOps, id, root, dir, name string, src io.Reader, size int64) error {
	pr, pw := io.Pipe()
	go func() {
		tw := tar.NewWriter(pw)
		now := time.Now()
		err := tw.WriteHeader(&tar.Header{Typeflag: tar.TypeDir, Name: dir + "/", Mode: 0o700, ModTime: now})
		if err == nil {
			err = tw.WriteHeader(&tar.Header{Typeflag: tar.TypeReg, Name: dir + "/" + name, Mode: 0o600, Size: size, ModTime: now})
		}
		if err == nil {
			_, err = io.CopyN(tw, src, size)
		}
		if err == nil {
			err = tw.Close()
		}
		_ = pw.CloseWithError(err)
	}()
	if err := rt.StreamToContainer(ctx, id, root, pr); err != nil {
		_ = pr.CloseWithError(err)
		return fmt.Errorf("backup: copying the dump: %w", err)
	}
	return nil
}

// meiliStats are what a Meilisearch holds.
type meiliStats struct {
	indexes, documents, size int64
	version                  Version
}

func (s meiliStats) String() string {
	return fmt.Sprintf("%d indexes, %d documents", s.indexes, s.documents)
}

func (e *Engine) meiliStatsOf(ctx context.Context, ex docker.Execer, id, key string) (meiliStats, error) {
	status, body, err := meiliCall(ctx, ex, id, key, "GET", "/stats")
	if err != nil {
		return meiliStats{}, err
	}
	if status != 200 {
		return meiliStats{}, meiliFail("reading the stats", status, body)
	}
	var st struct {
		DatabaseSize int64 `json:"databaseSize"`
		Indexes      map[string]struct {
			NumberOfDocuments int64 `json:"numberOfDocuments"`
		} `json:"indexes"`
	}
	if err := json.Unmarshal(body, &st); err != nil {
		return meiliStats{}, fmt.Errorf("backup: reading the stats: %w", err)
	}
	out := meiliStats{indexes: int64(len(st.Indexes)), size: st.DatabaseSize}
	for _, ix := range st.Indexes {
		out.documents += ix.NumberOfDocuments
	}
	status, body, err = meiliCall(ctx, ex, id, key, "GET", "/version")
	if err == nil && status == 200 {
		var v struct {
			PkgVersion string `json:"pkgVersion"`
		}
		if json.Unmarshal(body, &v) == nil {
			out.version = ParseVersion(v.PkgVersion)
		}
	}
	return out, nil
}

// meiliWaitHealthy waits until the Meilisearch in container id answers
// /health (an import at start finishes before it listens).
func (e *Engine) meiliWaitHealthy(ctx context.Context, id string, within time.Duration, what string) error {
	var deadline time.Time
	if within > 0 {
		deadline = e.o.Now().Add(within)
	}
	for {
		if err := e.running(ctx, id, what); err != nil {
			return err
		}
		if status, _, err := meiliCall(ctx, e.o.Runtime, id, "", "GET", "/health"); err == nil && status == 200 {
			return nil
		}
		if !deadline.IsZero() && e.o.Now().After(deadline) {
			return fmt.Errorf("backup: %s did not answer within %s: %s", what, within, e.lastLogLines(ctx, id, 10))
		}
		select {
		case <-ctx.Done():
			return ctx.Err()
		case <-time.After(e.o.PollEvery):
		}
	}
}

// meiliStop stops a Meilisearch throwaway. Meilisearch exits at once on
// SIGINT with 130; its database is LMDB, consistent at any stop.
func (e *Engine) meiliStop(ctx context.Context, id string) error {
	sctx, cancel := context.WithTimeout(context.WithoutCancel(ctx), throwawayStopTimeout+time.Minute)
	defer cancel()
	if err := e.o.Runtime.StopContainer(sctx, id, throwawayStopTimeout); err != nil {
		return fmt.Errorf("backup: stopping the throwaway meilisearch: %w", err)
	}
	c, err := e.o.Runtime.InspectContainer(sctx, id)
	if err != nil {
		return err
	}
	if c.ExitCode != 0 && c.ExitCode != 130 {
		return fmt.Errorf("backup: the throwaway meilisearch exited with code %d: %s", c.ExitCode, e.lastLogLines(sctx, id, 5))
	}
	return nil
}

// meiliImportEnv starts a throwaway Meilisearch that imports dump into dbPath
// (no master key: it has no network, only exec reaches it).
func meiliImportEnv(dump, dbPath string) []string {
	return []string{
		"MEILI_DB_PATH=" + dbPath, "MEILI_IMPORT_DUMP=" + dump, "MEILI_HTTP_ADDR=127.0.0.1:7700",
		"MEILI_NO_ANALYTICS=true", "MEILI_DUMP_DIR=" + meiliWork + "/dumps", "MEILI_SNAPSHOT_DIR=" + meiliWork + "/snapshots",
	}
}

// meiliDBPathOf is the workload's database folder (MEILI_DB_PATH when it is
// a plain folder under the volume, else the default).
func meiliDBPathOf(env map[string]secret.Secret) string {
	if s := env["MEILI_DB_PATH"]; !s.IsZero() {
		p := s.Reveal()
		if path.Clean(p) == p && strings.HasPrefix(p, meiliData+"/") && !strings.HasPrefix(p, meiliWork) && reSafePath.MatchString(p) {
			return p
		}
	}
	return meiliDBPath
}

var reSafePath = regexp.MustCompile(`^/[A-Za-z0-9._/-]{1,200}$`)

// meiliLoaded is what a load found.
type meiliLoaded struct {
	stats    meiliStats
	verified bool
}

// meiliLoad replaces a Meilisearch workload's data with the dump in src
// (size bytes); see the steps at the top of this file.
func (e *Engine) meiliLoad(ctx context.Context, wl state.WorkloadID, src io.Reader, size int64, logf Logf) (meiliLoaded, error) {
	if e.o.Runtime == nil || e.o.HoldStopped == nil || e.o.Workload == nil {
		return meiliLoaded{}, fmt.Errorf("backup: loading meilisearch dumps: %w", ErrUnsupported)
	}
	env, err := e.workloadEnv(wl)
	if err != nil {
		return meiliLoaded{}, err
	}
	key, err := meiliKey(env)
	if err != nil {
		return meiliLoaded{}, err
	}
	rt, err := e.o.Workload(wl)
	if err != nil {
		return meiliLoaded{}, err
	}
	res := rt.Resources
	if res.MemoryMB == 0 {
		res = state.Resources{CPUs: 1, MemoryMB: 1024, Pids: 512}
	}
	if err := e.checkRuntime(ctx, rt.Image, res); err != nil {
		return meiliLoaded{}, err
	}
	c, err := docker.WorkloadContainer(ctx, e.o.Docker, wl)
	if err != nil {
		return meiliLoaded{}, err
	}
	if c == nil || !c.Running() {
		return meiliLoaded{}, fmt.Errorf("backup: workload %s has no running container on this server", wl)
	}
	if len(c.Volumes) != 1 {
		return meiliLoaded{}, fmt.Errorf("backup: workload %s has %d volumes; a meilisearch service has one", wl, len(c.Volumes))
	}
	vol, err := e.containerVolume(ctx, *c)
	if err != nil {
		return meiliLoaded{}, err
	}
	dbPath, tag := meiliDBPathOf(env), randomSuffix()
	dump, newDB, previous := meiliWork+"/load-"+tag+".dump", meiliWork+"/load-"+tag+"/data.ms", meiliWork+"/previous-"+tag
	e.sweepThrowaways(ctx, helperLoad)

	logf("Copying the dump (%s) into the volume", humanBytes(size))
	e.removeIn(ctx, c.ID, meiliWork)
	if err := layFile(ctx, e.o.Runtime, c.ID, meiliData, ".launchroom", "load-"+tag+".dump", src, size); err != nil {
		e.removeIn(ctx, c.ID, meiliWork)
		return meiliLoaded{}, err
	}

	logf("Stopping the search engine for the load")
	release, err := e.o.HoldStopped(ctx, wl)
	if err != nil {
		e.removeIn(ctx, c.ID, meiliWork)
		return meiliLoaded{}, fmt.Errorf("backup: stopping the workload: %w", err)
	}
	released := false
	releaseOnce := func() error {
		if released {
			return nil
		}
		released = true
		rctx, cancel := context.WithTimeout(context.WithoutCancel(ctx), 2*time.Minute)
		defer cancel()
		return release(rctx)
	}
	defer func() { _ = releaseOnce() }()

	stats, err := e.meiliImport(ctx, rt.Image, vol, dump, newDB, res, logf)
	if err != nil {
		e.meiliClean(ctx, rt.Image, vol)
		return meiliLoaded{}, err
	}
	if err := e.meiliSwap(ctx, rt.Image, vol, dbPath, newDB, previous); err != nil {
		e.meiliClean(ctx, rt.Image, vol)
		return meiliLoaded{}, err
	}

	logf("Starting the search engine again")
	if err := releaseOnce(); err != nil {
		return meiliLoaded{}, fmt.Errorf("backup: starting the workload again: %w", err)
	}
	out := meiliLoaded{stats: stats}
	c2, err := docker.WorkloadContainer(ctx, e.o.Docker, wl)
	if err != nil || c2 == nil {
		logf("The search engine starts with the next pass")
		return out, nil
	}
	if err := e.meiliWaitHealthy(ctx, c2.ID, meiliHealthy, "the search engine"); err != nil {
		return out, err
	}
	after, err := e.meiliStatsOf(ctx, e.o.Runtime, c2.ID, key)
	if err != nil {
		return out, err
	}
	if after.indexes != stats.indexes || after.documents != stats.documents {
		return out, fmt.Errorf("backup: the search engine holds %s after the load, the dump held %s", after, stats)
	}
	out.verified = true
	return out, nil
}

// meiliImport runs the import throwaway: Meilisearch imports dump into
// newDB at start and answers once it is done.
func (e *Engine) meiliImport(ctx context.Context, image state.ImageRef, vol docker.Volume, dump, newDB string, res state.Resources, logf Logf) (meiliStats, error) {
	id, err := e.createThrowaway(ctx, throwaway{
		purpose: helperLoad, image: image, volume: &vol, mountPath: meiliData, entrypoint: []string{"/bin/meilisearch"},
		env: meiliImportEnv(dump, newDB), resources: res, stopSignal: state.SignalInt, noCaps: true,
	})
	if err != nil {
		return meiliStats{}, err
	}
	defer e.removeQuietly(ctx, id)
	if err := e.o.Runtime.StartContainer(ctx, id); err != nil {
		return meiliStats{}, fmt.Errorf("backup: starting the throwaway meilisearch: %w", err)
	}
	logf("Importing the dump")
	if err := e.meiliWaitHealthy(ctx, id, 0, "the import"); err != nil {
		return meiliStats{}, err
	}
	stats, err := e.meiliStatsOf(ctx, e.o.Runtime, id, "")
	if err != nil {
		return meiliStats{}, err
	}
	logf("Imported %s", stats)
	return stats, e.meiliStop(ctx, id)
}

// meiliSwap puts the new database in place of the workload's (the current
// one is moved aside and removed with the working folder).
func (e *Engine) meiliSwap(ctx context.Context, image state.ImageRef, vol docker.Volume, dbPath, newDB, previous string) error {
	id, err := e.meiliShell(ctx, image, vol)
	if err != nil {
		return err
	}
	defer e.removeQuietly(ctx, id)
	run := func(argv ...string) (int, error) {
		_, res, err := e.execIn(ctx, id, nil, nil, argv...)
		if err != nil {
			return 0, err
		}
		return res.ExitCode, nil
	}
	hadDB := false
	if code, err := run("test", "-e", dbPath); err != nil {
		return err
	} else if code == 0 {
		hadDB = true
		if code, err := run("mv", dbPath, previous); err != nil || code != 0 {
			return fmt.Errorf("backup: moving the current database aside failed (exit %d, %w)", code, err)
		}
	}
	if code, err := run("mv", newDB, dbPath); err != nil || code != 0 {
		if hadDB {
			_, _ = run("mv", previous, dbPath)
		}
		return fmt.Errorf("backup: putting the loaded database in place failed (exit %d, %w)", code, err)
	}
	if code, err := run("rm", "-rf", meiliWork); err != nil || code != 0 {
		return fmt.Errorf("backup: removing the working folder failed (exit %d, %w)", code, err)
	}
	return nil
}

// meiliClean removes the working folder after a failed load.
func (e *Engine) meiliClean(ctx context.Context, image state.ImageRef, vol docker.Volume) {
	id, err := e.meiliShell(ctx, image, vol)
	if err != nil {
		return
	}
	defer e.removeQuietly(ctx, id)
	e.removeIn(ctx, id, meiliWork)
}

// meiliShell starts a throwaway of the image that only sleeps, with the
// volume mounted, for fixed file operations through exec.
func (e *Engine) meiliShell(ctx context.Context, image state.ImageRef, vol docker.Volume) (string, error) {
	id, err := e.createThrowaway(ctx, throwaway{
		purpose: helperLoad, image: image, volume: &vol, mountPath: meiliData, entrypoint: []string{"sleep"}, cmd: []string{"900"},
		resources: state.Resources{CPUs: 0.5, MemoryMB: 128, Pids: 64}, noCaps: true,
	})
	if err != nil {
		return "", err
	}
	if err := e.o.Runtime.StartContainer(ctx, id); err != nil {
		e.removeQuietly(ctx, id)
		return "", fmt.Errorf("backup: starting the helper: %w", err)
	}
	return id, nil
}

// ---- dump files ----

// meiliDumpMeta is a dump's metadata.json.
type meiliDumpMeta struct {
	DumpVersion string `json:"dumpVersion"`
	DBVersion   string `json:"dbVersion"`
}

// meiliDumpEntries are files only a Meilisearch dump has at its top level.
var meiliDumpEntries = map[string]bool{
	"metadata.json": true, "keys.jsonl": true, "instance_uid.uuid": true, "experimental-features.json": true,
	"network.json": true, "webhooks.json": true, "tasks/queue.jsonl": true, "batches/queue.jsonl": true,
}

// sniffMeiliTar recognises the start of a (gunzipped) Meilisearch dump and
// reads its version when metadata.json is within head.
func sniffMeiliTar(head []byte) (Sniffed, bool) {
	if len(head) < 512 || !bytes.Equal(head[257:262], []byte("ustar")) {
		return Sniffed{}, false
	}
	tr := tar.NewReader(bytes.NewReader(head))
	found := false
	s := Sniffed{Format: state.FormatMeilisearchDump, Family: familyMeili}
	for range 64 {
		hdr, err := tr.Next()
		if err != nil {
			break
		}
		name := strings.TrimPrefix(path.Clean(hdr.Name), "./")
		if meiliDumpEntries[name] || strings.HasPrefix(name, "indexes/") {
			found = true
		}
		if name == "metadata.json" && hdr.Size < 4096 {
			var m meiliDumpMeta
			if b, err := io.ReadAll(io.LimitReader(tr, 4096)); err == nil && json.Unmarshal(b, &m) == nil {
				s.Server = ParseVersion(m.DBVersion)
			}
		}
	}
	return s, found
}

// meiliDumpVersion reads a whole dump file for metadata.json (it is often
// the last entry).
func meiliDumpVersion(file string) (meiliDumpMeta, error) {
	f, err := os.Open(file) //nolint:gosec // generated path inside the data dir
	if err != nil {
		return meiliDumpMeta{}, err
	}
	defer func() { _ = f.Close() }()
	zr, err := gzip.NewReader(bufio.NewReaderSize(f, 64<<10))
	if err != nil {
		return meiliDumpMeta{}, errors.New("this Meilisearch dump isn't readable (not gzip)")
	}
	tr := tar.NewReader(zr)
	for {
		hdr, err := tr.Next()
		if errors.Is(err, io.EOF) {
			return meiliDumpMeta{}, errors.New("this Meilisearch dump has no metadata.json")
		}
		if err != nil {
			return meiliDumpMeta{}, fmt.Errorf("this Meilisearch dump isn't readable: %w", err)
		}
		if strings.TrimPrefix(path.Clean(hdr.Name), "./") != "metadata.json" {
			continue
		}
		var m meiliDumpMeta
		if err := json.NewDecoder(io.LimitReader(tr, 4096)).Decode(&m); err != nil || m.DumpVersion == "" {
			return meiliDumpMeta{}, errors.New("this Meilisearch dump's metadata.json isn't readable")
		}
		return m, nil
	}
}

// meiliCompatible refuses a dump of a newer Meilisearch release than the
// target's (each minor release is its own database format).
func meiliCompatible(dump, target Version, slug string) error {
	if !dump.Known() || !target.Known() {
		return nil
	}
	if dump.Major > target.Major || (dump.Major == target.Major && dump.Minor > target.Minor) {
		return fmt.Errorf("this dump comes from Meilisearch %s, but %s runs Meilisearch %d.%d. Pick %d.%d or newer for the search engine", dump, slug, target.Major, target.Minor, dump.Major, dump.Minor)
	}
	return nil
}

// ---- restore, verify, import ----

// restoreMeili loads a snapshot's dump into the workload (Restore's native
// path; id is unused: the load finds the container itself).
func (e *Engine) restoreMeili(wl state.WorkloadID, logf Logf) func(ctx context.Context, r *repo, snapID, id string, env map[string]secret.Secret) (int64, error) {
	return func(ctx context.Context, r *repo, snapID, _ string, _ map[string]secret.Secret) (int64, error) {
		size, err := r.fileSize(ctx, snapID, MeilisearchFile)
		if err != nil {
			return 0, err
		}
		err = r.streamFile(ctx, snapID, MeilisearchFile, func(src io.Reader) error {
			_, lerr := e.meiliLoad(ctx, wl, src, size, logf)
			return lerr
		})
		return size, err
	}
}

// verifyMeili imports the snapshot's dump into a throwaway Meilisearch on
// a fresh volume (its own --import-dump, no network) and counts what it holds.
func (e *Engine) verifyMeili(ctx context.Context, r *repo, spec *state.VerifyRestoreSpec, snap resticSnapshot, vol docker.Volume, v *verifier, logf Logf) error {
	size, err := r.fileSize(ctx, snap.ID, MeilisearchFile)
	if err != nil {
		return err
	}
	dump := meiliWork + "/verify.dump"
	id, err := e.createThrowaway(ctx, throwaway{
		purpose: helperVerify, image: spec.Image, volume: &vol, mountPath: meiliData, entrypoint: []string{"/bin/meilisearch"},
		env: meiliImportEnv(dump, meiliDBPath), resources: spec.Resources, stopSignal: state.SignalInt, noCaps: true,
	})
	if err != nil {
		return err
	}
	defer e.removeQuietly(ctx, id)
	logf("Starting a throwaway meilisearch to import snapshot %s", short(snap.ID))
	err = r.streamFile(ctx, snap.ID, MeilisearchFile, func(src io.Reader) error {
		return layFile(ctx, e.o.Runtime, id, meiliData, ".launchroom", "verify.dump", src, size)
	})
	v.res.Bytes = size
	if !v.check(state.VerifyCheckRestore, err, humanBytes(size)+" copied") {
		return nil
	}
	if err := e.o.Runtime.StartContainer(ctx, id); err != nil {
		return fmt.Errorf("backup: starting the throwaway meilisearch: %w", err)
	}
	if !v.check(state.VerifyCheckStart, e.meiliWaitHealthy(ctx, id, 0, "the import"), "a fresh meilisearch imported the dump") {
		return nil
	}
	stats, err := e.meiliStatsOf(ctx, e.o.Runtime, id, "")
	v.res.Tables, v.res.Rows = stats.indexes, stats.documents
	v.check(state.VerifyCheckQuery, err, stats.String())
	logf("Imported %s", stats)
	return nil
}

// importMeili runs a db_import into a Meilisearch (D161): an uploaded or
// remote dump file, or the dump of another Meilisearch workload on this
// server (a version upgrade, D148). Inspections count the target's
// indexes and documents.
func (e *Engine) importMeili(ctx context.Context, task state.TaskID, spec *state.DbImportSpec, remote *remoteURL, logf Logf, progress Progress) (*state.DataImportResult, error) {
	start := e.o.Now()
	env, err := e.workloadEnv(spec.Workload)
	if err != nil {
		return nil, err
	}
	key, err := meiliKey(env)
	if err != nil {
		return nil, err
	}
	id, err := e.container(ctx, spec.Workload)
	if err != nil {
		return nil, err
	}
	if e.o.Runtime == nil {
		return nil, fmt.Errorf("backup: meilisearch imports: %w", ErrUnsupported)
	}
	before, err := e.meiliStatsOf(ctx, e.o.Runtime, id, key)
	if err != nil {
		return nil, err
	}
	res := &state.DataImportResult{Mode: spec.Mode, Empty: before.indexes == 0, Tables: before.indexes, Rows: before.documents, SizeBytes: before.size, ServerVersion: before.version.String()}
	finish := func(l meiliLoaded) *state.DataImportResult {
		res.Empty, res.Tables, res.Rows, res.Verified = l.stats.indexes == 0, l.stats.indexes, l.stats.documents, l.verified
		res.DurationMs = e.o.Now().Sub(start).Milliseconds()
		return res
	}
	notEmpty := func() error {
		if before.indexes > 0 && !spec.Replace {
			return fmt.Errorf("this Meilisearch isn't empty (%d indexes). Choose Replace everything to import into it", before.indexes)
		}
		return nil
	}

	if spec.Mode == state.ImportInspect {
		if remote != nil {
			head, total, err := e.peekRemote(ctx, remote)
			if err != nil {
				return nil, err
			}
			sniffed, err := Sniff(bytes.NewReader(head))
			if err != nil {
				return nil, err
			}
			if sniffed.Format != state.FormatMeilisearchDump {
				return nil, errNotMeiliDump
			}
			if err := meiliCompatible(sniffed.Server, before.version, string(spec.Workload)); err != nil {
				return nil, err
			}
			res.Format, res.Compressed, res.SourceVersion, res.SourceBytes, res.ReadBytes = sniffed.Format, true, sniffed.SourceVersion(), total, int64(len(head))
		}
		res.DurationMs = e.o.Now().Sub(start).Milliseconds()
		return res, nil
	}
	if err := notEmpty(); err != nil {
		return nil, err
	}

	if spec.Source.Kind == state.SourceWorkload {
		return e.importMeiliWorkload(ctx, spec, before, res, finish, logf)
	}

	var file string
	switch {
	case remote != nil:
		logf("Downloading the file from %s", remote.display())
		tr := e.track(ctx, "import", logf)
		var size int64
		file, size, err = e.downloadRemote(ctx, task, remote, spec.Source.MaxBytes, tr)
		tr.stopTicker()
		defer transfer.Remove(e.o.TransferDir, task)
		if err != nil {
			return nil, err
		}
		res.SourceBytes = size
	default:
		if e.o.Transfers == nil || spec.Source.File == nil {
			return nil, fmt.Errorf("backup: imports: %w", ErrUnsupported)
		}
		ref := *spec.Source.File
		logf("Fetching the file (%s)", transfer.HumanBytes(ref.SizeBytes))
		file, err = transfer.Fetch(ctx, e.o.Transfers, ref, task, transfer.Options{Dir: e.o.TransferDir, Free: e.o.Free}, func(done, total int64) {
			progress(fmt.Sprintf("Fetching %s of %s", transfer.HumanBytes(done), transfer.HumanBytes(total)))
		})
		if err != nil {
			return nil, err
		}
		defer transfer.Remove(e.o.TransferDir, task)
	}
	sniffed, err := SniffFile(file)
	if err != nil {
		return nil, err
	}
	if sniffed.Format != state.FormatMeilisearchDump {
		return nil, errNotMeiliDump
	}
	meta, err := meiliDumpVersion(file)
	if err != nil {
		return nil, err
	}
	dumpVersion := ParseVersion(meta.DBVersion)
	if err := meiliCompatible(dumpVersion, before.version, string(spec.Workload)); err != nil {
		return nil, err
	}
	res.Format, res.Compressed, res.SourceVersion = state.FormatMeilisearchDump, true, strings.TrimSpace(familyMeili+" "+dumpVersion.String())
	f, err := os.Open(file) //nolint:gosec // generated path inside the data dir
	if err != nil {
		return nil, err
	}
	defer func() { _ = f.Close() }()
	fi, err := f.Stat()
	if err != nil {
		return nil, err
	}
	res.ReadBytes = fi.Size()
	progress("Loading the dump")
	loaded, err := e.meiliLoad(ctx, spec.Workload, f, fi.Size(), logf)
	if err != nil {
		return nil, err
	}
	return finish(loaded), nil
}

var errNotMeiliDump = errors.New("this isn't a Meilisearch dump. Supported: a Meilisearch dump (.dump), as POST /dumps or the Cloud console writes it")

// importMeiliWorkload copies another Meilisearch workload of this server
// into the target through a fresh dump (a version upgrade, D148): the
// source keeps running and is never changed.
func (e *Engine) importMeiliWorkload(ctx context.Context, spec *state.DbImportSpec, before meiliStats, res *state.DataImportResult, finish func(meiliLoaded) *state.DataImportResult, logf Logf) (*state.DataImportResult, error) {
	src := spec.Source.Workload
	srcEnv, err := e.workloadEnv(src)
	if err != nil {
		return nil, err
	}
	srcKey, err := meiliKey(srcEnv)
	if err != nil {
		return nil, err
	}
	srcID, err := e.container(ctx, src)
	if err != nil {
		return nil, err
	}
	have, err := e.meiliStatsOf(ctx, e.o.Runtime, srcID, srcKey)
	if err != nil {
		return nil, err
	}
	if err := meiliCompatible(have.version, before.version, string(spec.Workload)); err != nil {
		return nil, err
	}
	res.SourceVersion = strings.TrimSpace(familyMeili + " " + have.version.String())
	logf("Creating a dump of the current version (%s)", have)
	file, err := e.meiliCreateDump(ctx, e.o.Runtime, srcID, srcKey)
	if err != nil {
		return nil, err
	}
	defer e.removeIn(ctx, srcID, file)
	rc, err := e.o.Runtime.StreamFromContainer(ctx, srcID, file)
	if err != nil {
		return nil, fmt.Errorf("backup: reading the meilisearch dump: %w", err)
	}
	defer func() { _ = rc.Close() }()
	tr := tar.NewReader(rc)
	hdr, err := tr.Next()
	if err != nil || hdr.Typeflag != tar.TypeReg || path.Clean(hdr.Name) != path.Base(file) {
		return nil, errors.New("backup: the meilisearch dump file is missing")
	}
	res.ReadBytes, res.Format, res.Compressed, res.Databases = hdr.Size, state.FormatMeilisearchDump, true, 1
	loaded, err := e.meiliLoad(ctx, spec.Workload, tr, hdr.Size, logf)
	if err != nil {
		return nil, err
	}
	if loaded.stats.indexes != have.indexes || loaded.stats.documents != have.documents {
		return nil, fmt.Errorf("backup: the new version holds %s, the current one %s", loaded.stats, have)
	}
	return finish(loaded), nil
}
