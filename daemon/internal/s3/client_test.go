package s3_test

import (
	"bytes"
	"context"
	"errors"
	"fmt"
	"io"
	"net/http"
	"net/http/httptest"
	"strings"
	"testing"

	"github.com/vantezzen/launchroom/daemon/internal/s3"
	"github.com/vantezzen/launchroom/daemon/internal/s3/s3test"
	"github.com/vantezzen/launchroom/daemon/internal/secret"
)

func newClient(t *testing.T, srv *s3test.Server, path string) *s3.Client {
	t.Helper()
	hs := httptest.NewServer(srv)
	t.Cleanup(hs.Close)
	c, err := s3.New(s3.Config{Endpoint: hs.URL, Path: path, Access: "AKID", Secret: secret.Secret("very-secret-key"), Transport: hs.Client().Transport})
	if err != nil {
		t.Fatal(err)
	}
	return c
}

func TestListPaging(t *testing.T) {
	srv := s3test.New("AKID")
	srv.Prefix = "/storage/v1/s3"
	for i := range 25 {
		srv.Put("b", fmt.Sprintf("img/%02d", i), []byte("x"), nil)
	}
	srv.Put("b", "other", []byte("y"), nil)
	c := newClient(t, srv, "/storage/v1/s3")
	var keys []string
	token, pages := "", 0
	for {
		p, err := c.ListObjects(context.Background(), "b", "img/", token, 10)
		if err != nil {
			t.Fatal(err)
		}
		pages++
		for _, o := range p.Objects {
			keys = append(keys, o.Key)
			if o.Size != 1 || o.ETag == "" || strings.Contains(o.ETag, `"`) {
				t.Fatalf("object %+v", o)
			}
		}
		if p.Next == "" {
			break
		}
		token = p.Next
	}
	if len(keys) != 25 || pages != 3 {
		t.Fatalf("%d keys in %d pages", len(keys), pages)
	}
}

func TestObjectsAndMetadata(t *testing.T) {
	srv := s3test.New("AKID")
	srv.CreateBucket("b")
	c := newClient(t, srv, "")
	ctx := context.Background()
	in := s3.Info{ContentType: "image/png", CacheControl: "max-age=60", Meta: map[string]string{"lr-source-etag": "abc"}}
	key := "a dir/ü+x?.png"
	if _, err := c.PutObject(ctx, "b", key, bytes.NewReader([]byte("hello")), 5, in); err != nil {
		t.Fatal(err)
	}
	h, err := c.HeadObject(ctx, "b", key)
	if err != nil {
		t.Fatal(err)
	}
	if h.Size != 5 || h.ContentType != "image/png" || h.CacheControl != "max-age=60" || h.Meta["lr-source-etag"] != "abc" {
		t.Fatalf("head %+v", h)
	}
	body, _, err := c.GetObject(ctx, "b", key)
	if err != nil {
		t.Fatal(err)
	}
	b, _ := io.ReadAll(body)
	_ = body.Close()
	if string(b) != "hello" {
		t.Fatalf("body %q", b)
	}
	if _, err := c.HeadObject(ctx, "b", "missing"); !s3.IsNotFound(err) {
		t.Fatalf("missing object: %v", err)
	}
}

func TestMultipart(t *testing.T) {
	srv := s3test.New("AKID")
	srv.CreateBucket("b")
	c := newClient(t, srv, "")
	ctx := context.Background()
	id, err := c.CreateMultipart(ctx, "b", "big", s3.Info{ContentType: "video/mp4"})
	if err != nil {
		t.Fatal(err)
	}
	var parts []s3.Part
	for n, chunk := range []string{"aaa", "bbb", "c"} {
		etag, err := c.UploadPart(ctx, "b", "big", id, n+1, strings.NewReader(chunk), int64(len(chunk)))
		if err != nil {
			t.Fatal(err)
		}
		parts = append(parts, s3.Part{Number: n + 1, ETag: etag})
	}
	if err := c.CompleteMultipart(ctx, "b", "big", id, parts); err != nil {
		t.Fatal(err)
	}
	o, ok := srv.Get("b", "big")
	if !ok || string(o.Body) != "aaabbbc" || o.Header.Get("Content-Type") != "video/mp4" {
		t.Fatalf("object %+v", o)
	}
}

func TestBucketsAndPolicy(t *testing.T) {
	srv := s3test.New("AKID")
	c := newClient(t, srv, "")
	ctx := context.Background()
	if err := c.HeadBucket(ctx, "files"); !s3.IsNotFound(err) {
		t.Fatalf("head missing bucket: %v", err)
	}
	for range 2 {
		if err := c.CreateBucket(ctx, "files", "us-east-1"); err != nil {
			t.Fatal(err)
		}
	}
	if err := c.PutBucketPolicy(ctx, "files", []byte(`{"x":1}`)); err != nil || srv.Policy("files") != `{"x":1}` {
		t.Fatalf("policy: %v %q", err, srv.Policy("files"))
	}
	for range 2 {
		if err := c.DeleteBucketPolicy(ctx, "files"); err != nil {
			t.Fatal(err)
		}
	}
}

func TestErrorsHoldNoSecrets(t *testing.T) {
	srv := s3test.New("OTHER")
	c := newClient(t, srv, "")
	_, err := c.ListObjects(context.Background(), "b", "", "", 0)
	var e *s3.Error
	if !errors.As(err, &e) || e.Status != http.StatusForbidden || e.Code != "AccessDenied" {
		t.Fatalf("err %v", err)
	}
	if strings.Contains(err.Error(), "very-secret-key") || strings.Contains(err.Error(), "Signature") {
		t.Fatalf("error leaks: %v", err)
	}
	if s3.Transient(err) {
		t.Fatal("403 is not transient")
	}
}

func TestAnonymousAndRedirects(t *testing.T) {
	hs := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		if r.Header.Get("Authorization") != "" {
			t.Errorf("anonymous request signed")
		}
		http.Redirect(w, r, "http://169.254.169.254/", http.StatusFound)
	}))
	defer hs.Close()
	c, err := s3.New(s3.Config{Endpoint: hs.URL, Transport: hs.Client().Transport})
	if err != nil {
		t.Fatal(err)
	}
	if _, err := c.HeadObject(context.Background(), "b", "k"); err == nil {
		t.Fatal("redirect followed")
	}
	if _, err := s3.New(s3.Config{Endpoint: "https://x.example/path", Transport: http.DefaultTransport}); err == nil {
		t.Fatal("endpoint with a path accepted")
	}
	if _, err := s3.New(s3.Config{Endpoint: "https://x.example", Access: "a", Transport: http.DefaultTransport}); err == nil {
		t.Fatal("access key without secret accepted")
	}
}
