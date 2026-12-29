//go:build integration

package integration

import (
	"archive/zip"
	"bytes"
	"compress/flate"
	"fmt"
	"image"
	"image/png"
	"math/rand/v2"
	"mime/multipart"
	"net/http"
	"net/textproto"
	"testing"
	"time"

	"github.com/vantezzen/launchroom/daemon/internal/state"
)

// nextActionID is a server action id as Next.js sends it (Next-Action header).
const nextActionID = "7f3a1c0b9e8d4c2a1b0f9e8d7c6b5a4f3e2d1c0b9a"

// TestWafAllowsBrowserBodies (docs/22 §6.3, OD15): a route in Block lets
// through what stock browsers and frameworks send as text/plain or browser
// reports (Next.js server actions called from client code, sendBeacon, CSP
// and Reporting API reports), and still inspects a server action's
// arguments as JSON.
func TestWafAllowsBrowserBodies(t *testing.T) {
	w := setupWafEdge(t)
	ns, wl := w.wafState(t, 1, &state.RouteWaf{Mode: state.WafModeBlock}, nil)
	converge(t, w.env, ns, func() bool {
		_, _, ing := w.rec.Snapshot()
		return status(w.rec, wl).Phase == state.PhaseHealthy && ing != nil && ing.State == state.IngressApplied
	})
	c := edgeClient(false)
	w.waitServing(t, c, testHost)
	url := "https://" + testHost + "/"
	action := map[string]string{
		"Content-Type": "text/plain;charset=UTF-8", "Next-Action": nextActionID, "Accept": "text/x-component",
		"Origin": "https://" + testHost,
	}
	for _, tc := range []struct {
		name string
		body string
		hdr  map[string]string
		want int
	}{
		{"server action", `["hello",{"count":1}]`, action, 200},
		{"sendBeacon text/plain", "hello", map[string]string{"Content-Type": "text/plain;charset=UTF-8"}, 200},
		{"csp report", `{"csp-report":{"document-uri":"https://www.example.com/","violated-directive":"script-src"}}`, map[string]string{"Content-Type": "application/csp-report"}, 200},
		{"reporting api", `[{"type":"csp-violation","url":"https://www.example.com/","body":{"blockedURL":"inline"}}]`, map[string]string{"Content-Type": "application/reports+json"}, 200},
		{"server action with sql injection", `["1' OR 1=1--"]`, action, 403},
		{"json with sql injection", `["1' OR 1=1--"]`, map[string]string{"Content-Type": "application/json"}, 403},
		{"unlisted type", "hello", map[string]string{"Content-Type": "application/x-launchroom-test"}, 403},
	} {
		code, body, err := wafDo(t, c, http.MethodPost, url, []byte(tc.body), tc.hdr)
		if err != nil || code != tc.want {
			t.Errorf("%s: %d (want %d) %v %.120q", tc.name, code, tc.want, err, body)
			continue
		}
		t.Logf("%s: %d", tc.name, code)
	}
	if t.Failed() {
		// Which rules blocked (the firewall's records).
		time.Sleep(2 * time.Second)
		w.offset.Add(int64(state.WafWindow + 2*time.Minute))
		w.col.Roll()
		for _, s := range w.col.Pending() {
			for _, ev := range s.Events {
				t.Logf("blocked %s %s: rules %v targets %v", ev.Method, ev.Path, ev.Rules, ev.Targets)
			}
		}
	}
}

// TestWafAllowsRestApis (docs/22 §6.3): a route in Block lets through the
// methods REST APIs use (PUT, PATCH, DELETE) and raw uploads sent as
// application/octet-stream, binary bytes included, while it still refuses
// an injection in a PUT's JSON body, a Java deserialisation payload in a raw
// upload and methods outside the list.
func TestWafAllowsRestApis(t *testing.T) {
	w := setupWafEdge(t)
	ns, wl := w.wafState(t, 1, &state.RouteWaf{Mode: state.WafModeBlock}, nil)
	converge(t, w.env, ns, func() bool {
		_, _, ing := w.rec.Snapshot()
		return status(w.rec, wl).Phase == state.PhaseHealthy && ing != nil && ing.State == state.IngressApplied
	})
	c := edgeClient(false)
	w.waitServing(t, c, testHost)
	url := "https://" + testHost + "/v1/orders/0b6e2c1a-4f0d-4a8e-9c71-2d5b9f3e6a10/upload"
	jsonHdr := map[string]string{"Content-Type": "application/json"}
	raw := map[string]string{"Content-Type": "application/octet-stream"}
	// A PNG header and NUL bytes: form parsing would flag them (rule 920270).
	binary := append([]byte("\x89PNG\r\n\x1a\n\x00\x00\x00\rIHDR\x00\x00\x01\x00"), bytes.Repeat([]byte{0, 0xff, '&', '=', 0x7f, '\''}, 512)...)
	for _, tc := range []struct {
		name   string
		method string
		body   []byte
		hdr    map[string]string
		want   int
	}{
		{"put json", http.MethodPut, []byte(`{"status":"paid","items":[{"sku":"A-1","qty":2}]}`), jsonHdr, 200},
		{"patch json", http.MethodPatch, []byte(`{"status":"shipped"}`), jsonHdr, 200},
		{"delete", http.MethodDelete, nil, nil, 200},
		{"put octet-stream", http.MethodPut, binary, raw, 200},
		{"put octet-stream, mixed case", http.MethodPut, []byte("plain bytes"), map[string]string{"Content-Type": "Application/Octet-Stream"}, 200},
		{"put json with sql injection", http.MethodPut, []byte(`{"note":"1' OR 1=1--"}`), jsonHdr, 403},
		{"put octet-stream with java payload", http.MethodPut, []byte("\xac\xed\x00\x05sr\x00java.lang.Runtime"), raw, 403},
		{"trace", "TRACE", nil, nil, 403},
	} {
		code, body, err := wafDo(t, c, tc.method, url, tc.body, tc.hdr)
		if err != nil || code != tc.want {
			t.Errorf("%s: %d (want %d) %v %.120q", tc.name, code, tc.want, err, body)
			continue
		}
		t.Logf("%s: %d", tc.name, code)
	}
	if t.Failed() {
		time.Sleep(2 * time.Second)
		w.offset.Add(int64(state.WafWindow + 2*time.Minute))
		w.col.Roll()
		for _, s := range w.col.Pending() {
			for _, ev := range s.Events {
				t.Logf("blocked %s %s: rules %v targets %v", ev.Method, ev.Path, ev.Rules, ev.Targets)
			}
		}
	}
}

// TestWafBinaryUploads (D138, docs/22 §6.3): a route in Block hands binary
// bodies to the rules whole instead of parsing them as form data, so PNG,
// PDF and ZIP uploads (PUT with their type or with none, POST, multipart)
// pass, while form, multipart and JSON fields with an attack are still
// refused. An application/octet-stream body with attack text passes (as
// before D138): only the raw-body rules read it. The sign-in cases show
// why rule 934190 refused Kibana's sign-in in dev only: it matches the
// scheme-less text "localhost/" in any field (Kibana sends its own address
// as currentURL), never an sslip.io address or a real domain.
func TestWafBinaryUploads(t *testing.T) {
	w := setupWafEdge(t)
	ns, wl := w.wafState(t, 1, &state.RouteWaf{Mode: state.WafModeBlock, UninspectedBodies: []state.WafBodyPath{"/api/*/envelope/"}}, nil)
	converge(t, w.env, ns, func() bool {
		_, _, ing := w.rec.Snapshot()
		return status(w.rec, wl).Phase == state.PhaseHealthy && ing != nil && ing.State == state.IngressApplied
	})
	c := edgeClient(false)
	w.waitServing(t, c, testHost)
	url := "https://" + testHost + "/remote.php/dav/files/admin/upload"
	pngFile, pdfFile, zipFile := uploadFixtures(t)
	ct := func(v string) map[string]string { return map[string]string{"Content-Type": v} }
	mpPNG, mpPNGType := multipartBody(t, map[string]string{"title": "Holiday photo"}, "photo.png", "image/png", pngFile)
	mpSQL, mpSQLType := multipartBody(t, map[string]string{"title": "1' OR 1=1--"}, "photo.png", "image/png", pngFile)
	signIn := func(current string) []byte {
		return []byte(`{"providerType":"basic","providerName":"basic","currentURL":"` + current +
			`","params":{"username":"elastic","password":"Xk4-pQ8vR2mT7wZa"}}`)
	}
	for _, tc := range []struct {
		name   string
		method string
		body   []byte
		hdr    map[string]string
		want   int
	}{
		{"put png", http.MethodPut, pngFile, ct("image/png"), 200},
		{"put pdf", http.MethodPut, pdfFile, ct("application/pdf"), 200},
		{"put zip", http.MethodPut, zipFile, ct("application/zip"), 200},
		{"put zip, mixed case", http.MethodPut, zipFile, ct("Application/ZIP"), 200},
		{"put png without a type", http.MethodPut, pngFile, nil, 200},
		{"put pdf without a type", http.MethodPut, pdfFile, nil, 200},
		{"post png", http.MethodPost, pngFile, ct("image/png"), 200},
		{"multipart png", http.MethodPost, mpPNG, ct(mpPNGType), 200},
		{"multipart field with sql injection", http.MethodPost, mpSQL, ct(mpSQLType), 403},
		{"json with xss", http.MethodPost, []byte(`{"comment":"<script>alert(document.cookie)</script>"}`), ct("application/json"), 403},
		{"urlencoded sql injection", http.MethodPost, []byte("q=1'+OR+1=1--"), ct("application/x-www-form-urlencoded"), 403},
		{"octet-stream with attack text", http.MethodPut, []byte("<script>alert(1)</script> 1' OR 1=1--"), ct("application/octet-stream"), 200},
		{"png with java payload", http.MethodPut, []byte("\xac\xed\x00\x05sr\x00java.lang.Runtime"), ct("image/png"), 403},
		{"svg with script", http.MethodPut, []byte(`<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>`), ct("image/svg+xml"), 403},
		{"git push", http.MethodPost, pngFile, ct("application/x-git-receive-pack-request"), 200},
		{"compressed git fetch", http.MethodPost, zipFile, map[string]string{"Content-Type": "application/x-git-upload-pack-request", "Content-Encoding": "gzip"}, 200},
		{"git fetch with a proxy header", http.MethodPost, pngFile, map[string]string{"Content-Type": "application/x-git-upload-pack-request", "Proxy": "http://x"}, 403},
		{"compressed json", http.MethodPost, zipFile, map[string]string{"Content-Type": "application/json", "Content-Encoding": "gzip"}, 403},
		{"json:api", http.MethodPost, []byte(`{"data":{"type":"articles"}}`), ct("application/vnd.api+json"), 200},
		{"json:api with sql injection", http.MethodPost, []byte(`{"q":"1' OR 1=1--"}`), ct("application/vnd.api+json"), 403},
		{"sign-in from a .localhost address", http.MethodPost, signIn("https://kibana-prod-x7.localhost/login?next=%2F"), ct("application/json"), 403},
		{"sign-in from an sslip.io address", http.MethodPost, signIn("https://kibana-prod-x7.203-0-113-5.sslip.io/login?next=%2F"), ct("application/json"), 200},
		{"sign-in from a domain", http.MethodPost, signIn("https://kibana.example.com/login?next=%2F"), ct("application/json"), 200},
	} {
		code, body, err := wafDo(t, c, tc.method, url, tc.body, tc.hdr)
		if err != nil || code != tc.want {
			t.Errorf("%s: %d (want %d) %v %.120q", tc.name, code, tc.want, err, body)
			continue
		}
		t.Logf("%s: %d", tc.name, code)
	}
	// git's addresses below name.git/ are no published .git folder.
	for path, want := range map[string]int{
		"/lab/app.git/info/refs?service=git-upload-pack": 200, "/.git/config": 403, "/app/.git/info/refs": 403, "/app.git/config": 403,
	} {
		if code, body, err := wafDo(t, c, http.MethodGet, "https://"+testHost+path, nil, nil); err != nil || code != want {
			t.Errorf("GET %s: %d (want %d) %v %.120q", path, code, want, err, body)
		}
	}
	// Error reports quote code and queries: accepted at the address the
	// route leaves uninspected, refused anywhere else.
	report := []byte(`{"dsn":"https://k@errors.example.com/1"}` + "\n" + `{"type":"event"}` + "\n" +
		`{"exception":"el.innerHTML = '<script>eval(x)</script>'","query":"SELECT * FROM users WHERE id = 1 OR 1=1 UNION SELECT 1"}`)
	for _, tc := range []struct {
		name, path string
		body       []byte
		hdr        map[string]string
		want       int
	}{
		{"browser report", "/api/1/envelope/?sentry_key=k", report, ct("text/plain;charset=UTF-8"), 200},
		{"server report", "/api/1/envelope/", report, ct("application/x-sentry-envelope"), 200},
		{"compressed report", "/api/1/envelope/", zipFile, map[string]string{"Content-Type": "application/x-sentry-envelope", "Content-Encoding": "gzip"}, 200},
		{"report elsewhere", "/api/1/other/", report, ct("text/plain;charset=UTF-8"), 403},
		{"attack in a report's query", "/api/1/envelope/?q=1%27%20OR%201=1--", report, ct("text/plain;charset=UTF-8"), 403},
	} {
		if code, body, err := wafDo(t, c, http.MethodPost, "https://"+testHost+tc.path, tc.body, tc.hdr); err != nil || code != tc.want {
			t.Errorf("%s: %d (want %d) %v %.120q", tc.name, code, tc.want, err, body)
		}
	}
	// Two Content-Type headers never count as binary: CRS's own content
	// type rule (920420) checks each.
	req, err := http.NewRequestWithContext(t.Context(), http.MethodPut, url, bytes.NewReader(pngFile)) //nolint:gosec // G704: tests call their own local endpoints
	if err != nil {
		t.Fatal(err)
	}
	req.Header.Add("Content-Type", "image/png")
	req.Header.Add("Content-Type", "application/x-launchroom-test")
	if resp, err := c.Do(req); err != nil || resp.StatusCode != 403 { //nolint:gosec // G704: tests call their own local endpoints
		t.Errorf("two content types: %v %v (want 403)", resp, err)
	} else {
		_ = resp.Body.Close()
	}
	if t.Failed() {
		time.Sleep(2 * time.Second)
		w.offset.Add(int64(state.WafWindow + 2*time.Minute))
		w.col.Roll()
		for _, s := range w.col.Pending() {
			for _, ev := range s.Events {
				t.Logf("blocked %s %s: rules %v targets %v", ev.Method, ev.Path, ev.Rules, ev.Targets)
			}
		}
	}
}

// uploadFixtures returns a PNG, a PDF and a ZIP whose bytes are random but
// the same on every run (a fixed seed), each larger than the 32 KiB the
// firewall inspects.
func uploadFixtures(t *testing.T) (pngData, pdfData, zipData []byte) {
	t.Helper()
	src := rand.NewChaCha8([32]byte{'l', 'a', 'u', 'n', 'c', 'h', 'r', 'o', 'o', 'm'})
	noise := func(n int) []byte {
		b := make([]byte, n)
		_, _ = src.Read(b)
		return b
	}
	img := image.NewNRGBA(image.Rect(0, 0, 128, 128))
	copy(img.Pix, noise(len(img.Pix)))
	var p bytes.Buffer
	if err := png.Encode(&p, img); err != nil {
		t.Fatal(err)
	}
	var z bytes.Buffer
	zw := zip.NewWriter(&z)
	for _, f := range []struct {
		name   string
		method uint16
		data   []byte
	}{{"report.bin", zip.Store, noise(24 << 10)}, {"data.bin", zip.Deflate, noise(24 << 10)}, {"readme.txt", zip.Deflate, []byte("Quarterly numbers, see report.bin.\n")}} {
		fw, err := zw.CreateHeader(&zip.FileHeader{Name: f.name, Method: f.method})
		if err != nil {
			t.Fatal(err)
		}
		if _, err := fw.Write(f.data); err != nil {
			t.Fatal(err)
		}
	}
	if err := zw.Close(); err != nil {
		t.Fatal(err)
	}
	// A PDF with one page and a compressed content stream (FlateDecode),
	// laid out like a PDF writer's output.
	var stream bytes.Buffer
	fw, _ := flate.NewWriter(&stream, flate.BestCompression)
	_, _ = fw.Write(noise(48 << 10))
	_ = fw.Close()
	var d bytes.Buffer
	d.WriteString("%PDF-1.7\n%\xe2\xe3\xcf\xd3\n")
	d.WriteString("1 0 obj\n<< /Type /Catalog /Pages 2 0 R >>\nendobj\n")
	d.WriteString("2 0 obj\n<< /Type /Pages /Kids [3 0 R] /Count 1 >>\nendobj\n")
	d.WriteString("3 0 obj\n<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Contents 4 0 R >>\nendobj\n")
	fmt.Fprintf(&d, "4 0 obj\n<< /Length %d /Filter /FlateDecode >>\nstream\n", stream.Len())
	d.Write(stream.Bytes())
	d.WriteString("\nendstream\nendobj\ntrailer\n<< /Root 1 0 R >>\n%%EOF\n")
	return p.Bytes(), d.Bytes(), z.Bytes()
}

// multipartBody is a form with the given fields and one file part.
func multipartBody(t *testing.T, fields map[string]string, file, fileType string, data []byte) ([]byte, string) {
	t.Helper()
	var b bytes.Buffer
	mw := multipart.NewWriter(&b)
	for k, v := range fields {
		if err := mw.WriteField(k, v); err != nil {
			t.Fatal(err)
		}
	}
	h := textproto.MIMEHeader{}
	h.Set("Content-Disposition", `form-data; name="file"; filename="`+file+`"`)
	h.Set("Content-Type", fileType)
	pw, err := mw.CreatePart(h)
	if err != nil {
		t.Fatal(err)
	}
	if _, err := pw.Write(data); err != nil {
		t.Fatal(err)
	}
	if err := mw.Close(); err != nil {
		t.Fatal(err)
	}
	return b.Bytes(), mw.FormDataContentType()
}
