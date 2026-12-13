package state

import (
	"strings"
	"testing"
)

func validCopy() *ObjectCopySpec {
	return &ObjectCopySpec{
		Mode: ObjectCopy,
		Source: &ObjectSource{Kind: ObjectSourceS3, Endpoint: "https://storage.railway.app", Region: "auto", Bucket: "shop_Uploads", Prefix: "a/",
			Credentials: &Sealed{Sealed: "qbzMnvHxfZlIkASN+YWti1p59V6GK80ssZ2hGerDQuwfkoyX1SabEjn4JboJt+qfd5FL7cn8ndnYwTww3vnN8bXWHciaNdLJJLKMl2B2XalAOelBhMUPh93lRTLxJrSs"}},
		Target:   &ObjectTarget{Workload: "wl_01J9Z8X7W6V5T4S3R2Q1P0N9N8", Port: 7070, Region: "us-east-1", AccessKeyEnv: "ROOT_ACCESS_KEY", SecretKeyEnv: "ROOT_SECRET_KEY", Bucket: "uploads"},
		MaxBytes: 1 << 30,
	}
}

func TestObjectCopySpecValidation(t *testing.T) {
	if err := validCopy().Validate(); err != nil {
		t.Fatal(err)
	}
	cases := map[string]func(s *ObjectCopySpec){
		"no target":        func(s *ObjectCopySpec) { s.Target = nil },
		"no max bytes":     func(s *ObjectCopySpec) { s.MaxBytes = 0 },
		"endpoint path":    func(s *ObjectCopySpec) { s.Source.Endpoint = "https://x.example/s3" },
		"path with query":  func(s *ObjectCopySpec) { s.Source.Path = "/s3?x=1" },
		"bucket slash":     func(s *ObjectCopySpec) { s.Source.Bucket = "a/b" },
		"same key envs":    func(s *ObjectCopySpec) { s.Target.SecretKeyEnv = "ROOT_ACCESS_KEY" },
		"bad env":          func(s *ObjectCopySpec) { s.Target.AccessKeyEnv = "a-b" },
		"s3 with prefixes": func(s *ObjectCopySpec) { s.Source.Prefixes = []URLPrefix{"https://x.com/"} },
		"scan with source": func(s *ObjectCopySpec) { s.Mode = ObjectScan },
		"too many objects": func(s *ObjectCopySpec) { s.MaxObjects = MaxObjectCount + 1 },
		"urls without db": func(s *ObjectCopySpec) {
			s.Source = &ObjectSource{Kind: ObjectSourceURLs, Prefixes: []URLPrefix{"https://x.com/"}}
		},
		"urls with endpoint":  func(s *ObjectCopySpec) { s.Source.Kind = ObjectSourceURLs },
		"redis url db":        func(s *ObjectCopySpec) { s.Source = urlsSource(EngineRedis, "https://x.com/") },
		"prefix quote":        func(s *ObjectCopySpec) { s.Source = urlsSource(EnginePostgres, `https://x.com/a'b`) },
		"prefix without path": func(s *ObjectCopySpec) { s.Source = urlsSource(EnginePostgres, "https://x.com") },
		"ftp prefix":          func(s *ObjectCopySpec) { s.Source = urlsSource(EnginePostgres, "ftp://x.com/") },
	}
	for name, mutate := range cases {
		s := validCopy()
		mutate(s)
		if err := s.Validate(); err == nil {
			t.Errorf("%s: accepted", name)
		}
	}
	urls := validCopy()
	urls.Source = urlsSource(EngineMariaDB, "https://abc.public.blob.vercel-storage.com/")
	if err := urls.Validate(); err != nil {
		t.Fatalf("urls copy: %v", err)
	}
	scan := &ObjectCopySpec{Mode: ObjectScan, Scan: &URLScanSpec{Database: URLDatabase{Engine: EnginePostgres, Workload: "wl_01J9Z8X7W6V5T4S3R2Q1P0N9N7", Database: "shop"}, Prefixes: []URLPrefix{"https://a.com/"}}}
	if err := scan.Validate(); err != nil {
		t.Fatalf("scan: %v", err)
	}
	scan.Scan.Database.Database = "template1"
	if err := scan.Validate(); err == nil {
		t.Error("scan of a system database accepted")
	}
	scan.Scan.Database.Database = ""
	scan.Scan.Prefixes = []URLPrefix{"https://a.com/", "https://a.com/"}
	if err := scan.Validate(); err == nil {
		t.Error("duplicate prefixes accepted")
	}
}

func urlsSource(engine DatabaseEngine, prefix URLPrefix) *ObjectSource {
	return &ObjectSource{Kind: ObjectSourceURLs, Database: &URLDatabase{Engine: engine, Workload: "wl_01J9Z8X7W6V5T4S3R2Q1P0N9N7"}, Prefixes: []URLPrefix{prefix}}
}

func TestBucketsSpecValidation(t *testing.T) {
	ok := BucketsSpec{Port: 7070, AccessKeyEnv: "ROOT_ACCESS_KEY", SecretKeyEnv: "ROOT_SECRET_KEY", Region: "us-east-1", Buckets: []BucketSpec{{Name: "uploads"}, {Name: "assets", Public: true}}}
	var e errs
	ok.validate(&e, "buckets")
	if err := e.err(); err != nil {
		t.Fatal(err)
	}
	for name, mutate := range map[string]func(b *BucketsSpec){
		"none":       func(b *BucketsSpec) { b.Buckets = nil },
		"duplicate":  func(b *BucketsSpec) { b.Buckets[1].Name = "uploads" },
		"uppercase":  func(b *BucketsSpec) { b.Buckets[0].Name = "Uploads" },
		"too short":  func(b *BucketsSpec) { b.Buckets[0].Name = "ab" },
		"same envs":  func(b *BucketsSpec) { b.SecretKeyEnv = b.AccessKeyEnv },
		"no port":    func(b *BucketsSpec) { b.Port = 0 },
		"no region":  func(b *BucketsSpec) { b.Region = "" },
		"too many":   func(b *BucketsSpec) { b.Buckets = make([]BucketSpec, MaxWorkloadBuckets+1) },
		"bad policy": func(b *BucketsSpec) { b.Buckets[0].Name = `a"b` },
	} {
		b := ok
		b.Buckets = append([]BucketSpec(nil), ok.Buckets...)
		mutate(&b)
		var e errs
		b.validate(&e, "buckets")
		if e.err() == nil {
			t.Errorf("%s: accepted", name)
		}
	}
}

func TestObjectCopyResultValidation(t *testing.T) {
	r := &ObjectCopyResult{Mode: ObjectScan, Columns: []URLColumn{{Table: "public.users", Column: "avatar", Prefix: 0, Rows: 3}}}
	var e errs
	r.validate(&e)
	if err := e.err(); err != nil {
		t.Fatal(err)
	}
	r.SampleKeys = []string{"a\nb"}
	r.Columns[0].Prefix = 16
	e = errs{}
	r.validate(&e)
	if err := e.err(); err == nil || !strings.Contains(err.Error(), "sampleKeys") || !strings.Contains(err.Error(), "prefix") {
		t.Fatalf("invalid result: %v", err)
	}
}

const testSealed = "qbzMnvHxfZlIkASN+YWti1p59V6GK80ssZ2hGerDQuwfkoyX1SabEjn4JboJt+qfd5FL7cn8ndnYwTww3vnN8bXWHciaNdLJJLKMl2B2XalAOelBhMUPh93lRTLxJrSs"

// backingCopy moves a Bucket service's files to an external provider (D150).
func backingCopy() *ObjectCopySpec {
	return &ObjectCopySpec{
		Mode: ObjectCopy,
		Source: &ObjectSource{Kind: ObjectSourceWorkload, Workload: "wl_01J9Z8X7W6V5T4S3R2Q1P0N9N8", Port: 7070, Region: "us-east-1",
			AccessKeyEnv: "ROOT_ACCESS_KEY", SecretKeyEnv: "ROOT_SECRET_KEY", Bucket: "uploads"},
		Target: &ObjectTarget{Kind: ObjectTargetS3, Endpoint: "https://acc.r2.cloudflarestorage.com", Region: "auto", Bucket: "shop-uploads",
			Credentials: &Sealed{Sealed: testSealed}},
		MaxBytes: 1 << 30,
	}
}

func TestObjectCopyBackingValidation(t *testing.T) {
	if err := backingCopy().Validate(); err != nil {
		t.Fatal(err)
	}
	cases := map[string]func(s *ObjectCopySpec){
		"workload source endpoint":    func(s *ObjectCopySpec) { s.Source.Endpoint = "https://x.example" },
		"workload source credentials": func(s *ObjectCopySpec) { s.Source.Credentials = &Sealed{Sealed: testSealed} },
		"workload source no port":     func(s *ObjectCopySpec) { s.Source.Port = 0 },
		"workload source no region":   func(s *ObjectCopySpec) { s.Source.Region = "" },
		"workload source same envs":   func(s *ObjectCopySpec) { s.Source.SecretKeyEnv = "ROOT_ACCESS_KEY" },
		"workload source prefixes":    func(s *ObjectCopySpec) { s.Source.Prefixes = []URLPrefix{"https://x.com/"} },
		"s3 source with workload": func(s *ObjectCopySpec) {
			*s = *validCopy()
			s.Source.Workload = "wl_01J9Z8X7W6V5T4S3R2Q1P0N9N8"
		},
		"s3 target no credentials": func(s *ObjectCopySpec) { s.Target.Credentials = nil },
		"s3 target workload":       func(s *ObjectCopySpec) { s.Target.Workload = "wl_01J9Z8X7W6V5T4S3R2Q1P0N9N8" },
		"s3 target create bucket":  func(s *ObjectCopySpec) { s.Target.CreateBucket = true },
		"s3 target key env":        func(s *ObjectCopySpec) { s.Target.AccessKeyEnv = "ROOT_ACCESS_KEY" },
		"s3 target endpoint path":  func(s *ObjectCopySpec) { s.Target.Endpoint = "https://x.example/b" },
		"unknown target kind":      func(s *ObjectCopySpec) { s.Target.Kind = "ftp" },
		"workload target endpoint": func(s *ObjectCopySpec) {
			*s = *validCopy()
			s.Target.Endpoint = "https://x.example"
		},
	}
	for name, mutate := range cases {
		s := backingCopy()
		mutate(s)
		if err := s.Validate(); err == nil {
			t.Errorf("%s: accepted", name)
		}
	}
	explicit := validCopy()
	explicit.Target.Kind = ObjectTargetWorkload
	if err := explicit.Validate(); err != nil {
		t.Fatalf("explicit workload target: %v", err)
	}
}
