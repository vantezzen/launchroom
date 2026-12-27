package state

import (
	"strings"
	"testing"
	"time"
)

func TestStorageFixtures(t *testing.T) {
	var s NodeState
	if err := decodeFixture(t, "node-state.storages.json", &s); err != nil {
		t.Fatal(err)
	}
	if err := s.Validate(); err != nil {
		t.Fatal(err)
	}
	if s.Volumes[0].Storage != s.Storages[0].ID || !s.DeleteVolumes[1].Copy || s.DeleteVolumes[1].ID != s.Volumes[0].ID {
		t.Fatalf("volumes %+v, deletions %+v", s.Volumes, s.DeleteVolumes)
	}
	var r Report
	if err := decodeFixture(t, "report.storage.json", &r); err != nil {
		t.Fatal(err)
	}
	if err := r.Validate(); err != nil {
		t.Fatal(err)
	}
	if r.Storage.Storages[0].State != StorageMissing || r.Workloads[0].Failure.Code != FailureStorageMissing || r.Storage.Found[2].Blocked != BlockTemporary {
		t.Fatalf("report %+v", r.Storage)
	}
}

func TestStorageStateValidation(t *testing.T) {
	cases := map[string]struct {
		mut  func(s *NodeState)
		want string
	}{
		"duplicate id":       {func(s *NodeState) { s.Storages[1].ID = s.Storages[0].ID }, "storages.id"},
		"same disk twice":    {func(s *NodeState) { s.Storages[1] = s.Storages[0]; s.Storages[1].ID = "sto_01J9Z8X7W6V5T4S3R2Q1P0N9S7" }, "storages.uuid"},
		"no marker identity": {func(s *NodeState) { s.Storages[0].Installation = "" }, "storages[0].installation"},
		"uppercase uuid":     {func(s *NodeState) { s.Storages[0].UUID = "3F0C2B1E-7A54-4C1D-9E2F-8B6A5D4C3B2A" }, "storages[0].uuid"},
		"option in uuid":     {func(s *NodeState) { s.Storages[0].UUID += ",exec" }, "storages[0].uuid"},
		"disk with nfs":      {func(s *NodeState) { s.Storages[0].Filesystem = "nfs4" }, "storages[0].filesystem"},
		"mount with uuid":    {func(s *NodeState) { s.Storages[1].UUID = s.Storages[0].UUID }, "storages[1].uuid"},
		"unknown in volume":  {func(s *NodeState) { s.Storages = s.Storages[1:] }, "volumes[0].storage"},
		"unknown in deletion": {func(s *NodeState) {
			s.Storages = s.Storages[:1]
		}, "deleteVolumes[1].storage"},
		"declared volume without copy": {func(s *NodeState) { s.DeleteVolumes[0].Copy = false }, "deleteVolumes[0]"},
		"copy named twice":             {func(s *NodeState) { s.DeleteVolumes[1].Name = s.DeleteVolumes[0].Name }, "deleteVolumes.name"},
		"too many": {func(s *NodeState) {
			for range MaxStorages {
				s.Storages = append(s.Storages, s.Storages[0])
			}
		}, "storages"},
	}
	for name, c := range cases {
		t.Run(name, func(t *testing.T) {
			var s NodeState
			if err := decodeFixture(t, "node-state.storages.json", &s); err != nil {
				t.Fatal(err)
			}
			c.mut(&s)
			if err := s.Validate(); err == nil || !strings.Contains(err.Error(), c.want) {
				t.Fatalf("want %q, got %v", c.want, err)
			}
		})
	}
}

func TestHostMountPath(t *testing.T) {
	for _, ok := range []HostMountPath{"/mnt/ssd", "/data", "/srv/nas-1", "/media/disk", "/variety", "/homes"} {
		if err := ok.Validate(); err != nil {
			t.Errorf("%s: %v", ok, err)
		}
	}
	for _, bad := range []HostMountPath{
		"", "/", "mnt", "/mnt/", "/mnt/../etc", "/mnt/./x", "/mnt//x", "/mnt/a b", "/mnt/a,exec", "/mnt/a\n", "/var", "/var/lib/docker", "/etc", "/home/me",
		"/proc/1", "/root", "/run/x", "/sys", "/usr/local", "/boot/efi", "/dev/shm", HostMountPath("/" + strings.Repeat("a", 255)),
	} {
		if bad.Validate() == nil {
			t.Errorf("%q accepted", bad)
		}
	}
}

func TestStorageTaskValidation(t *testing.T) {
	disk := StorageSpec{ID: "sto_01J9Z8X7W6V5T4S3R2Q1P0N9S1", Installation: "ins_01J9Z8X7W6V5T4S3R2Q1P0N9M0", Kind: StorageDisk, Filesystem: FilesystemExt4, UUID: "3f0c2b1e-7a54-4c1d-9e2f-8b6a5d4c3b2a"}
	share := StorageSpec{ID: disk.ID, Installation: disk.Installation, Kind: StorageMount, Filesystem: "nfs4", MountPoint: "/mnt/nas"}
	xfs := disk
	xfs.Filesystem = "xfs"
	dev := &StorageDevice{Device: "8:16", SizeBytes: 1 << 30}
	ref := &StorageMarkerRef{Storage: disk.ID, Installation: disk.Installation}
	from, copyOf, foreign := *ref, *ref, *ref
	from.Server, copyOf.Storage, foreign.Installation = "srv_01J9Z8X7W6V5T4S3R2Q1P0N9MK", "sto_01J9Z8X7W6V5T4S3R2Q1P0N9S2", "ins_01J9Z8X7W6V5T4S3R2Q1P0N9M1"
	copySpec := func(mut func(*VolumeCopySpec)) *VolumeCopySpec {
		s := &VolumeCopySpec{Volume: "vol_01J9Z8X7W6V5T4S3R2Q1P0N9N1", Service: "svc_01J9Z8X7W6V5T4S3R2Q1P0N9N3", Environment: "env_01J9Z8X7W6V5T4S3R2Q1P0N9N4",
			Source: VolumeLocation{Name: "lr-v_a"}, Target: VolumeLocation{Name: "lr-v_b", Storage: disk.ID}, Pass: CopyLive}
		mut(s)
		return s
	}
	cases := map[string]struct {
		spec TaskSpec
		want string
	}{
		"format":                         {&StorageSetupSpec{Storage: disk, Action: StorageFormat, Disk: dev}, ""},
		"create share":                   {&StorageSetupSpec{Storage: share, Action: StorageCreate}, ""},
		"adopt":                          {&StorageSetupSpec{Storage: xfs, Action: StorageAdopt, Expect: ref}, ""},
		"format without disk":            {&StorageSetupSpec{Storage: disk, Action: StorageFormat}, "disk"},
		"format a share":                 {&StorageSetupSpec{Storage: share, Action: StorageFormat, Disk: dev}, "storage"},
		"format xfs":                     {&StorageSetupSpec{Storage: xfs, Action: StorageFormat, Disk: dev}, "storage"},
		"create with disk":               {&StorageSetupSpec{Storage: disk, Action: StorageCreate, Disk: dev}, "disk"},
		"take over":                      {&StorageSetupSpec{Storage: xfs, Action: StorageTakeOver, Expect: &from}, ""},
		"take over a share":              {&StorageSetupSpec{Storage: share, Action: StorageTakeOver, Expect: ref}, "storage"},
		"take over blindly":              {&StorageSetupSpec{Storage: disk, Action: StorageTakeOver}, "expect"},
		"take over another one":          {&StorageSetupSpec{Storage: disk, Action: StorageTakeOver, Expect: &copyOf}, "expect.storage"},
		"take over another launchroom's": {&StorageSetupSpec{Storage: disk, Action: StorageTakeOver, Expect: &foreign}, "expect.installation"},
		"fork":                           {&StorageSetupSpec{Storage: disk, Action: StorageFork, Expect: &copyOf}, ""},
		"fork a share":                   {&StorageSetupSpec{Storage: share, Action: StorageFork, Expect: &copyOf}, "storage"},
		"fork onto itself":               {&StorageSetupSpec{Storage: disk, Action: StorageFork, Expect: ref}, "expect.storage"},
		"fork with a server":             {&StorageSetupSpec{Storage: disk, Action: StorageFork, Expect: &StorageMarkerRef{Storage: copyOf.Storage, Installation: disk.Installation, Server: from.Server}}, "expect.server"},
		"adopt without marker":           {&StorageSetupSpec{Storage: disk, Action: StorageAdopt}, "expect"},
		"device path":                    {&StorageSetupSpec{Storage: disk, Action: StorageFormat, Disk: &StorageDevice{Device: "/dev/sdb", SizeBytes: 1}}, "disk.device"},
		"serial with newline":            {&StorageSetupSpec{Storage: disk, Action: StorageFormat, Disk: &StorageDevice{Device: "8:16", SizeBytes: 1, Serial: "a\nb"}}, "disk.serial"},
		"copy":                           {copySpec(func(*VolumeCopySpec) {}), ""},
		"copy back":                      {copySpec(func(s *VolumeCopySpec) { s.Source, s.Target = s.Target, s.Source; s.Pass = CopyFinal }), ""},
		"copy onto itself":               {copySpec(func(s *VolumeCopySpec) { s.Target.Name = s.Source.Name }), "target.name"},
		"copy in the same disk":          {copySpec(func(s *VolumeCopySpec) { s.Target.Storage = "" }), "target.storage"},
		"unknown pass":                   {copySpec(func(s *VolumeCopySpec) { s.Pass = "quick" }), "pass"},
		"test of a storage":              {&ServerTestSpec{Storage: disk.ID}, ""},
		"test of nonsense":               {&ServerTestSpec{Storage: "/mnt/ssd"}, "storage"},
	}
	for name, c := range cases {
		t.Run(name, func(t *testing.T) {
			err := c.spec.Validate()
			if c.want == "" {
				if err != nil {
					t.Fatal(err)
				}
				return
			}
			if err == nil || !strings.Contains(err.Error(), c.want) {
				t.Fatalf("want %q, got %v", c.want, err)
			}
		})
	}
}

// Refusals reach the dashboard with failed tasks, and only a final pass
// that wasn't refused can be verified.
func TestStorageResults(t *testing.T) {
	r := TaskResults{StorageSetup: &StorageSetupResult{Action: StorageFormat, Refusal: SetupNotBlank}, VolumeCopy: &VolumeCopyResult{Pass: CopyLive, Refusal: CopyNoSpace}}
	if out := r.ForOutcome(OutcomeFailed); out.StorageSetup == nil || out.VolumeCopy == nil {
		t.Fatalf("%+v", out)
	}
	for name, c := range map[string]VolumeCopyResult{
		"live":    {Pass: CopyLive, Verified: true},
		"refused": {Pass: CopyFinal, Verified: true, Refusal: CopySourceChanged},
	} {
		tc := &TaskCompletion{TypeMeta: NewTypeMeta(KindTaskCompletion), Attempt: 1, Outcome: OutcomeSucceeded, TaskResults: TaskResults{VolumeCopy: &c}}
		if err := tc.Validate(); err == nil || !strings.Contains(err.Error(), "volumeCopy.verified") {
			t.Errorf("%s: %v", name, err)
		}
	}
}

// An old copy shares its volume's id: sizes are told apart by name.
func TestDiskBreakdownCopies(t *testing.T) {
	vol := VolumeID("vol_01J9Z8X7W6V5T4S3R2Q1P0N9N1")
	d := DiskBreakdown{MeasuredAt: time.Now(), Volumes: []VolumeUsage{{ID: vol, SizeMB: 1}, {ID: vol, SizeMB: 1, Name: "lr-v_old"}}}
	var e errs
	d.validate(&e, "disk")
	if err := e.err(); err != nil {
		t.Fatal(err)
	}
	d.Volumes[1].Name = ""
	d.validate(&e, "disk")
	if e.err() == nil {
		t.Fatal("the same volume twice was accepted")
	}
}

func TestClaimValidation(t *testing.T) {
	var s NodeState
	if err := decodeFixture(t, "node-state.claims.json", &s); err != nil {
		t.Fatal(err)
	}
	if c := s.Volumes[0].Claim; c.Mode != ClaimExclusive || c.Epoch != 3 || c.TakeoverFrom == "" || !c.Database || len(s.GoneServers) != 1 {
		t.Fatalf("claim %+v", c)
	}
	// Several servers may use an app's volume, never a database's or a Bucket's.
	s.Volumes[0].Claim = &VolumeClaim{Mode: ClaimShared, Epoch: 3}
	db := &s.Workloads[1]
	if db.Mounts[0].Volume != s.Volumes[0].ID {
		t.Fatal("the fixture changed")
	}
	if err := s.Validate(); err != nil {
		t.Fatalf("an app: %v", err)
	}
	app := *db
	for name, mut := range map[string]func(){
		"stop":        func() { db.Stop = &StopSpec{Signal: SignalInt, Timeout: "60s", NoInit: true} },
		"meilisearch": func() { db.Meilisearch = &MeilisearchSpec{} },
		"wal":         func() { db.WalArchive = &WalArchiveSpec{} },
		"buckets":     func() { db.Buckets = &BucketsSpec{} },
	} {
		mut()
		if err := s.Validate(); err == nil || !strings.Contains(err.Error(), "volumes[0].claim.mode") {
			t.Errorf("%s: %v", name, err)
		}
		*db = app
	}
	for image, engine := range map[string]bool{
		"docker.io/library/postgres": true, "127.0.0.1:5000/mirror/docker.io/library/mysql": true, "docker.io/pgvector/pgvector": true,
		"docker.io/versity/versitygw": true, "docker.io/me/postgres": false, "127.0.0.1:5000/apps/svc_x": false,
	} {
		if app.Image = ImageRef(image + "@sha256:a942b37ccfaf5a813b1432caa209a43b9d144e47ad0de1549c289c253e556cd5"); app.EngineImage() != engine {
			t.Errorf("%s: want %t", image, engine)
		}
	}
	s.Volumes[0].Claim = &VolumeClaim{Mode: ClaimExclusive, Epoch: 3, Database: true}
	c := s.Volumes[0].Claim
	for epoch, ok := range map[int64]bool{0: false, 1: true, MaxClaimEpoch: true, MaxClaimEpoch + 1: false} {
		if c.Epoch = epoch; (s.Validate() == nil) != ok {
			t.Errorf("epoch %d: want valid=%t", epoch, ok)
		}
	}

	file := func(mut func(*StorageServerFile)) *StorageServerFile {
		f := &StorageServerFile{Version: 1, Storage: "sto_01J9Z8X7W6V5T4S3R2Q1P0N9S2", Server: "srv_01J9Z8X7W6V5T4S3R2Q1P0N9MK",
			Volumes: []StorageMarkerVolume{{Volume: s.Volumes[0].ID, Name: s.Volumes[0].Name}},
			Claims:  []StorageFileClaim{{Volume: s.Volumes[0].ID, Name: s.Volumes[0].Name, Mode: ClaimExclusive, Epoch: 1}}}
		mut(f)
		return f
	}
	if err := file(func(*StorageServerFile) {}).Validate(); err != nil {
		t.Fatal(err)
	}
	for want, mut := range map[string]func(*StorageServerFile){
		"version":                func(f *StorageServerFile) { f.Version = 2 },
		"server":                 func(f *StorageServerFile) { f.Server = "" },
		"storage":                func(f *StorageServerFile) { f.Storage = "" },
		"volumes[0].name":        func(f *StorageServerFile) { f.Volumes[0].Name = "../x" },
		"claims[0].epoch":        func(f *StorageServerFile) { f.Claims[0].Epoch = 0 },
		"claims[0].mode":         func(f *StorageServerFile) { f.Claims[0].Mode = "" },
		"claims[0].takeoverFrom": func(f *StorageServerFile) { f.Claims[0].TakeoverFrom = f.Server },
		"claims.name":            func(f *StorageServerFile) { f.Claims = append(f.Claims, f.Claims[0]) },
	} {
		if err := file(mut).Validate(); err == nil || !strings.Contains(err.Error(), want) {
			t.Errorf("want %q, got %v", want, err)
		}
	}
}

func TestStreamValidation(t *testing.T) {
	const id, vol = TransferID("dtr_01J9Z8X7W6V5T4S3R2Q1P0N9R4"), VolumeID("vol_01J9Z8X7W6V5T4S3R2Q1P0N9N9")
	imp := func(mut func(*VolumeImportSpec)) TaskSpec {
		s := &VolumeImportSpec{Mode: ImportRun, Volume: vol, Replace: true, Stream: &TransferStreamRef{ID: id, ChunkBytes: 8 << 20}}
		mut(s)
		return s
	}
	target := TransferTarget{ID: id, ChunkBytes: 8 << 20, Stream: true}
	n, size := 2, int64(9<<20)
	for name, c := range map[string]struct {
		doc  interface{ Validate() error }
		want string
	}{
		"import":           {imp(func(*VolumeImportSpec) {}), ""},
		"without replace":  {imp(func(s *VolumeImportSpec) { s.Replace = false }), "replace"},
		"with a file":      {imp(func(s *VolumeImportSpec) { s.File = &TransferRef{} }), "file"},
		"with an owner":    {imp(func(s *VolumeImportSpec) { s.Owner = &FileOwner{} }), "stream"},
		"stripped":         {imp(func(s *VolumeImportSpec) { s.StripComponents = 1 }), "stream"},
		"too large":        {imp(func(s *VolumeImportSpec) { s.Stream.ExpectBytes = MaxTransferBytes + 1 }), "stream.expectBytes"},
		"small chunks":     {imp(func(s *VolumeImportSpec) { s.Stream.ChunkBytes = 1 }), "stream.chunkBytes"},
		"inspection":       {&VolumeImportSpec{Mode: ImportInspect, Volume: vol, Stream: &TransferStreamRef{}}, "mode"},
		"export":           {&VolumeExportSpec{Volume: vol, Transfer: target}, ""},
		"paused export":    {&VolumeExportSpec{Volume: vol, Consistency: ConsistencyPause, Transfer: target}, "transfer.stream"},
		"database":         {&DbExportSpec{Engine: EnginePostgres, Workload: "wl_01J9Z8X7W6V5T4S3R2Q1P0N9N7", Transfer: target}, "transfer.stream"},
		"acked above next": {&TransferStream{TypeMeta: NewTypeMeta(KindTransferStream), State: StreamOpen, Next: 1, Acked: 2}, "acked"},
		"open with totals": {&TransferStream{TypeMeta: NewTypeMeta(KindTransferStream), State: StreamOpen, Chunks: &n}, "chunks"},
		"complete without": {&TransferStream{TypeMeta: NewTypeMeta(KindTransferStream), State: StreamComplete, Next: 2}, "chunks"},
		"complete, more":   {&TransferStream{TypeMeta: NewTypeMeta(KindTransferStream), State: StreamComplete, Next: 3, Chunks: &n, SizeBytes: &size, SHA256: SHA256Hex(strings.Repeat("a", 64))}, "chunks"},
		"ack":              {&TransferAck{TypeMeta: NewTypeMeta(KindTransferAck), Attempt: 0}, "attempt"},
	} {
		t.Run(name, func(t *testing.T) {
			err := c.doc.Validate()
			if c.want == "" && err != nil || c.want != "" && (err == nil || !strings.Contains(err.Error(), c.want)) {
				t.Fatalf("want %q, got %v", c.want, err)
			}
		})
	}
}
