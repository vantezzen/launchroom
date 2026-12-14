// Package s3test is an in-memory, path-style S3 server for tests: buckets,
// objects with their headers and user metadata, ListObjectsV2 paging,
// multipart uploads and bucket policies. It checks that requests carry a
// SigV4 Authorization for its access key (not the signature itself).
package s3test

import (
	"crypto/md5" //nolint:gosec // S3 ETags are MD5
	"encoding/hex"
	"encoding/xml"
	"fmt"
	"io"
	"net/http"
	"net/url"
	"sort"
	"strconv"
	"strings"
	"sync"
)

// Object is a stored object.
type Object struct {
	Body   []byte
	ETag   string
	Header http.Header // Content-Type, Cache-Control, … and X-Amz-Meta-*
}

// Server is the fake. Use it as an http.Handler.
type Server struct {
	// Access is the access key requests must sign with ("" accepts anonymous requests).
	Access string
	// Prefix is a path the API lives under ("/s3").
	Prefix string

	mu       sync.Mutex
	buckets  map[string]map[string]*Object
	policies map[string]string
	uploads  map[string]map[int][]byte
	// Puts counts completed PUTs (and multipart completions) per bucket/key.
	Puts map[string]int
	// Deletes counts object deletions per bucket/key.
	Deletes map[string]int
	// FailGets makes GETs of these keys answer 500 that many times.
	FailGets map[string]int
	// Requests counts requests by method.
	Requests map[string]int
}

// New returns an empty server.
func New(access string) *Server {
	return &Server{Access: access, buckets: map[string]map[string]*Object{}, policies: map[string]string{}, uploads: map[string]map[int][]byte{},
		Puts: map[string]int{}, Deletes: map[string]int{}, FailGets: map[string]int{}, Requests: map[string]int{}}
}

// Put stores an object directly.
func (s *Server) Put(bucket, key string, body []byte, h http.Header) {
	s.mu.Lock()
	defer s.mu.Unlock()
	if s.buckets[bucket] == nil {
		s.buckets[bucket] = map[string]*Object{}
	}
	if h == nil {
		h = http.Header{}
	}
	s.buckets[bucket][key] = &Object{Body: body, ETag: etag(body), Header: h}
}

// Get returns a stored object.
func (s *Server) Get(bucket, key string) (*Object, bool) {
	s.mu.Lock()
	defer s.mu.Unlock()
	o, ok := s.buckets[bucket][key]
	return o, ok
}

// Delete removes an object directly.
func (s *Server) Delete(bucket, key string) {
	s.mu.Lock()
	defer s.mu.Unlock()
	delete(s.buckets[bucket], key)
}

// Keys lists a bucket's keys.
func (s *Server) Keys(bucket string) []string {
	s.mu.Lock()
	defer s.mu.Unlock()
	out := make([]string, 0, len(s.buckets[bucket]))
	for k := range s.buckets[bucket] {
		out = append(out, k)
	}
	sort.Strings(out)
	return out
}

// Policy returns a bucket's policy ("" for none).
func (s *Server) Policy(bucket string) string {
	s.mu.Lock()
	defer s.mu.Unlock()
	return s.policies[bucket]
}

// HasBucket reports whether bucket exists.
func (s *Server) HasBucket(bucket string) bool {
	s.mu.Lock()
	defer s.mu.Unlock()
	_, ok := s.buckets[bucket]
	return ok
}

// CreateBucket makes an empty bucket.
func (s *Server) CreateBucket(bucket string) {
	s.mu.Lock()
	defer s.mu.Unlock()
	if s.buckets[bucket] == nil {
		s.buckets[bucket] = map[string]*Object{}
	}
}

func etag(b []byte) string {
	sum := md5.Sum(b) //nolint:gosec // S3 ETags are MD5
	return hex.EncodeToString(sum[:])
}

func fail(w http.ResponseWriter, status int, code string) {
	w.Header().Set("Content-Type", "application/xml")
	w.WriteHeader(status)
	_, _ = fmt.Fprintf(w, `<?xml version="1.0" encoding="UTF-8"?><Error><Code>%s</Code><Message>x</Message></Error>`, code)
}

// ServeHTTP implements http.Handler.
func (s *Server) ServeHTTP(w http.ResponseWriter, r *http.Request) {
	s.mu.Lock()
	defer s.mu.Unlock()
	s.Requests[r.Method]++
	if s.Access != "" && !strings.HasPrefix(r.Header.Get("Authorization"), "AWS4-HMAC-SHA256 Credential="+s.Access+"/") {
		fail(w, http.StatusForbidden, "AccessDenied")
		return
	}
	p, ok := strings.CutPrefix(r.URL.Path, s.Prefix+"/")
	if !ok {
		fail(w, http.StatusNotFound, "NoSuchBucket")
		return
	}
	bucket, key, _ := strings.Cut(p, "/")
	q := r.URL.Query()
	if key == "" {
		s.bucket(w, r, bucket, q)
		return
	}
	objs, ok := s.buckets[bucket]
	if !ok {
		fail(w, http.StatusNotFound, "NoSuchBucket")
		return
	}
	id := bucket + "/" + key
	switch {
	case r.Method == http.MethodPost && q.Has("uploads"):
		up := strconv.Itoa(len(s.uploads) + 1)
		s.uploads[up] = map[int][]byte{}
		_, _ = fmt.Fprintf(w, `<InitiateMultipartUploadResult><UploadId>%s</UploadId></InitiateMultipartUploadResult>`, up)
		// Headers of a multipart upload apply to the completed object.
		s.uploads[up][0] = []byte(headerLine(r.Header))
	case r.Method == http.MethodPut && q.Has("partNumber"):
		parts, ok := s.uploads[q.Get("uploadId")]
		if !ok {
			fail(w, http.StatusNotFound, "NoSuchUpload")
			return
		}
		n, _ := strconv.Atoi(q.Get("partNumber"))
		b, _ := io.ReadAll(r.Body)
		parts[n] = b
		w.Header().Set("ETag", `"`+etag(b)+`"`)
	case r.Method == http.MethodPost && q.Has("uploadId"):
		parts, ok := s.uploads[q.Get("uploadId")]
		if !ok {
			fail(w, http.StatusNotFound, "NoSuchUpload")
			return
		}
		var body []byte
		for n := 1; n <= len(parts)-1; n++ {
			body = append(body, parts[n]...)
		}
		objs[key] = &Object{Body: body, ETag: etag(body) + "-" + strconv.Itoa(len(parts)-1), Header: parseHeaderLine(string(parts[0]))}
		delete(s.uploads, q.Get("uploadId"))
		s.Puts[id]++
		_, _ = fmt.Fprint(w, `<CompleteMultipartUploadResult></CompleteMultipartUploadResult>`)
	case r.Method == http.MethodDelete && q.Has("uploadId"):
		delete(s.uploads, q.Get("uploadId"))
		w.WriteHeader(http.StatusNoContent)
	case r.Method == http.MethodDelete:
		delete(objs, key)
		s.Deletes[id]++
		w.WriteHeader(http.StatusNoContent)
	case r.Method == http.MethodPut:
		b, _ := io.ReadAll(r.Body)
		objs[key] = &Object{Body: b, ETag: etag(b), Header: kept(r.Header)}
		s.Puts[id]++
		w.Header().Set("ETag", `"`+etag(b)+`"`)
	case r.Method == http.MethodHead || r.Method == http.MethodGet:
		o, ok := objs[key]
		if !ok {
			fail(w, http.StatusNotFound, "NoSuchKey")
			return
		}
		if r.Method == http.MethodGet && s.FailGets[key] > 0 {
			s.FailGets[key]--
			fail(w, http.StatusInternalServerError, "InternalError")
			return
		}
		for k, v := range o.Header {
			w.Header()[k] = v
		}
		w.Header().Set("ETag", `"`+o.ETag+`"`)
		w.Header().Set("Content-Length", strconv.Itoa(len(o.Body)))
		if r.Method == http.MethodGet {
			_, _ = w.Write(o.Body)
		}
	default:
		fail(w, http.StatusMethodNotAllowed, "MethodNotAllowed")
	}
}

func (s *Server) bucket(w http.ResponseWriter, r *http.Request, bucket string, q url.Values) {
	objs, exists := s.buckets[bucket]
	switch {
	case r.Method == http.MethodPut && q.Has("policy"):
		if !exists {
			fail(w, http.StatusNotFound, "NoSuchBucket")
			return
		}
		b, _ := io.ReadAll(r.Body)
		s.policies[bucket] = string(b)
		w.WriteHeader(http.StatusNoContent)
	case r.Method == http.MethodDelete && q.Has("policy"):
		if _, ok := s.policies[bucket]; !ok {
			fail(w, http.StatusNotFound, "NoSuchBucketPolicy")
			return
		}
		delete(s.policies, bucket)
		w.WriteHeader(http.StatusNoContent)
	case r.Method == http.MethodPut:
		if exists {
			fail(w, http.StatusConflict, "BucketAlreadyOwnedByYou")
			return
		}
		s.buckets[bucket] = map[string]*Object{}
	case r.Method == http.MethodHead:
		if !exists {
			w.WriteHeader(http.StatusNotFound)
		}
	case r.Method == http.MethodGet && q.Get("list-type") == "2":
		if !exists {
			fail(w, http.StatusNotFound, "NoSuchBucket")
			return
		}
		s.list(w, objs, q)
	default:
		fail(w, http.StatusMethodNotAllowed, "MethodNotAllowed")
	}
}

func (s *Server) list(w http.ResponseWriter, objs map[string]*Object, q url.Values) {
	keys := make([]string, 0, len(objs))
	for k := range objs {
		if strings.HasPrefix(k, q.Get("prefix")) {
			keys = append(keys, k)
		}
	}
	sort.Strings(keys)
	after := q.Get("continuation-token")
	maxKeys := 1000
	if m, err := strconv.Atoi(q.Get("max-keys")); err == nil && m > 0 && m < maxKeys {
		maxKeys = m
	}
	type content struct {
		Key  string `xml:"Key"`
		Size int    `xml:"Size"`
		ETag string `xml:"ETag"`
	}
	var out struct {
		XMLName               xml.Name  `xml:"ListBucketResult"`
		IsTruncated           bool      `xml:"IsTruncated"`
		NextContinuationToken string    `xml:"NextContinuationToken,omitempty"`
		Contents              []content `xml:"Contents"`
	}
	for _, k := range keys {
		if after != "" && k <= after {
			continue
		}
		if len(out.Contents) == maxKeys {
			out.IsTruncated = true
			out.NextContinuationToken = out.Contents[len(out.Contents)-1].Key
			break
		}
		out.Contents = append(out.Contents, content{Key: k, Size: len(objs[k].Body), ETag: `"` + objs[k].ETag + `"`})
	}
	b, _ := xml.Marshal(out)
	_, _ = w.Write(b)
}

func kept(h http.Header) http.Header {
	out := http.Header{}
	for k, v := range h {
		lk := strings.ToLower(k)
		if strings.HasPrefix(lk, "x-amz-meta-") || lk == "content-type" || lk == "cache-control" || lk == "content-disposition" || lk == "content-encoding" {
			out[k] = v
		}
	}
	return out
}

func headerLine(h http.Header) string {
	var parts []string
	for k, v := range kept(h) {
		parts = append(parts, url.QueryEscape(k)+"="+url.QueryEscape(v[0]))
	}
	return strings.Join(parts, "&")
}

func parseHeaderLine(s string) http.Header {
	out := http.Header{}
	q, _ := url.ParseQuery(s)
	for k, v := range q {
		out[k] = v
	}
	return out
}
