package state

import (
	"encoding/base64"
	"fmt"
	"net/url"
	"strings"
	"time"
)

// ---- screenshot: site previews (D166, docs/03 §13.10, docs/09 R63) ----
//
// A "screenshot" task takes a picture of a live deployment's home page: a
// browser in a throwaway container whose only way out is launchroomd's
// filtering proxy (public addresses on 80 and 443). The dashboard names one
// https URL on one of the deployment's domains; everything else (flags,
// budgets, the proxy rules) is launchroomd's own.

// FeatureScreenshot announces the screenshot task; launchroomd announces it
// only on rootful Linux hosts with launchroom's firewall enforced.
const FeatureScreenshot DaemonFeature = "screenshot"

// TaskScreenshot takes a site preview picture.
const TaskScreenshot TaskType = "screenshot"

// Limits of a screenshot.
const (
	// MaxScreenshotBytes bounds the WebP (its base64 stays at MaxSealedBytes).
	MaxScreenshotBytes = 768 << 10
	// MaxScreenshotWait bounds ScreenshotSpec.waitMs.
	MaxScreenshotWait   = 10000
	minScreenshotWait   = 1000
	maxScreenshotTitle  = 800
	maxScreenshotURL    = 2048
	maxScreenshotWidth  = 1920
	maxScreenshotHeight = 1200
	minScreenshotSide   = 320
)

// ScreenshotSpec asks for a picture of one page. Pinned to the server, one
// attempt.
type ScreenshotSpec struct {
	// URL is "https://<hostname>/": a domain of the deployment, no port,
	// user info, query or fragment.
	URL string `json:"url" jsonschema:"maxLength=262"`
	// Image is the browser image; its digest must be the pinned "browser"
	// component's (policy.BrowserImageDigest).
	Image    ImageRef           `json:"image"`
	Viewport ScreenshotViewport `json:"viewport"`
	// WaitMs is how long the page may take to go quiet after its load event.
	WaitMs int `json:"waitMs" jsonschema:"minimum=1000,maximum=10000"`
}

// ScreenshotViewport is the browser window in CSS pixels and the device
// scale factor (the picture is width×scale by height×scale).
type ScreenshotViewport struct {
	Width  int `json:"width" jsonschema:"minimum=320,maximum=1920"`
	Height int `json:"height" jsonschema:"minimum=320,maximum=1200"`
	Scale  int `json:"scale" jsonschema:"minimum=1,maximum=2"`
}

// TaskType implements TaskSpec.
func (*ScreenshotSpec) TaskType() TaskType { return TaskScreenshot }

// Validate implements TaskSpec.
func (s *ScreenshotSpec) Validate() error {
	var e errs
	if _, err := s.Host(); err != nil {
		e.add("url", err)
	}
	e.check("image", s.Image)
	if s.WaitMs < minScreenshotWait || s.WaitMs > MaxScreenshotWait {
		e.addf("waitMs", "must be between %d and %d", minScreenshotWait, MaxScreenshotWait)
	}
	v := s.Viewport
	if v.Width < minScreenshotSide || v.Width > maxScreenshotWidth {
		e.addf("viewport.width", "must be between %d and %d", minScreenshotSide, maxScreenshotWidth)
	}
	if v.Height < minScreenshotSide || v.Height > maxScreenshotHeight {
		e.addf("viewport.height", "must be between %d and %d", minScreenshotSide, maxScreenshotHeight)
	}
	if v.Scale != 1 && v.Scale != 2 {
		e.addf("viewport.scale", "must be 1 or 2")
	}
	return e.err()
}

// Host returns the URL's hostname after checking the URL's shape.
func (s *ScreenshotSpec) Host() (Hostname, error) {
	host, ok := strings.CutPrefix(s.URL, "https://")
	host, ok2 := strings.CutSuffix(host, "/")
	if !ok || !ok2 {
		return "", fmt.Errorf("must be https://<hostname>/")
	}
	h := Hostname(host)
	if err := h.Validate(); err != nil {
		return "", fmt.Errorf("must be https://<hostname>/: %w", err)
	}
	return h, nil
}

// ScreenshotOutcome is how a capture ended.
type ScreenshotOutcome string

// Outcomes.
const (
	ScreenshotCaptured ScreenshotOutcome = "captured"
	ScreenshotFailed   ScreenshotOutcome = "failed"
	ScreenshotSkipped  ScreenshotOutcome = "skipped"
)

var screenshotOutcomes = []string{string(ScreenshotCaptured), string(ScreenshotFailed), string(ScreenshotSkipped)}

// ProtocolSchema implements SchemaDescriber.
func (ScreenshotOutcome) ProtocolSchema() ScalarSchema { return enumSchema(screenshotOutcomes) }

// Validate checks the value.
func (v ScreenshotOutcome) Validate() error {
	return checkEnum("screenshot outcome", string(v), screenshotOutcomes)
}

// ScreenshotReason is why a capture failed or was skipped.
type ScreenshotReason string

// Reasons.
const (
	// ScreenshotSmall: the server has too little memory for a browser.
	ScreenshotSmall ScreenshotReason = "small"
	// ScreenshotBusy: too little memory available or the load is high.
	ScreenshotBusy ScreenshotReason = "busy"
	// ScreenshotDisk: too little free disk for the browser image.
	ScreenshotDisk ScreenshotReason = "disk"
	// ScreenshotUnreachable: DNS or the connection failed.
	ScreenshotUnreachable ScreenshotReason = "unreachable"
	// ScreenshotBlocked: the site resolved to an address that isn't public.
	ScreenshotBlocked ScreenshotReason = "blocked"
	// ScreenshotTLS: the browser refused the site's certificate.
	ScreenshotTLS ScreenshotReason = "tls"
	// ScreenshotHTTPStatus: the page answered with a status of 400 or more.
	ScreenshotHTTPStatus ScreenshotReason = "http_status"
	// ScreenshotTimeout: the page didn't load in time.
	ScreenshotTimeout ScreenshotReason = "timeout"
	// ScreenshotBrowser: the browser container failed.
	ScreenshotBrowser ScreenshotReason = "browser"
)

var screenshotReasons = []string{
	string(ScreenshotSmall), string(ScreenshotBusy), string(ScreenshotDisk), string(ScreenshotUnreachable),
	string(ScreenshotBlocked), string(ScreenshotTLS), string(ScreenshotHTTPStatus), string(ScreenshotTimeout),
	string(ScreenshotBrowser),
}

// ProtocolSchema implements SchemaDescriber.
func (ScreenshotReason) ProtocolSchema() ScalarSchema { return enumSchema(screenshotReasons) }

// Validate checks the value.
func (v ScreenshotReason) Validate() error {
	return checkEnum("screenshot reason", string(v), screenshotReasons)
}

// WebPImage is a WebP picture as base64 (standard, padded).
type WebPImage string

// ProtocolSchema implements SchemaDescriber.
func (WebPImage) ProtocolSchema() ScalarSchema { return strSchema(reBase64, MaxSealedBytes) }

// Validate checks the encoding, the size and the RIFF/WEBP header.
func (v WebPImage) Validate() error {
	if len(v) > MaxSealedBytes {
		return fmt.Errorf("must be at most %d base64 characters", MaxSealedBytes)
	}
	b, err := base64.StdEncoding.Strict().DecodeString(string(v))
	if err != nil {
		return fmt.Errorf("must be base64")
	}
	if len(b) < 20 || len(b) > MaxScreenshotBytes || string(b[0:4]) != "RIFF" || string(b[8:12]) != "WEBP" {
		return fmt.Errorf("must be a WebP image of at most %d bytes", MaxScreenshotBytes)
	}
	return nil
}

// ScreenshotResult is TaskCompletion.screenshot.
type ScreenshotResult struct {
	Outcome ScreenshotOutcome `json:"outcome"`
	Reason  ScreenshotReason  `json:"reason,omitzero"`
	// Status is the page's HTTP status (reason http_status).
	Status int       `json:"status,omitzero" jsonschema:"minimum=100,maximum=599"`
	Image  WebPImage `json:"image,omitzero"`
	// Width and Height are the picture's size in pixels.
	Width  int `json:"width,omitzero" jsonschema:"minimum=1,maximum=3840"`
	Height int `json:"height,omitzero" jsonschema:"minimum=1,maximum=2400"`
	// FinalURL is where the page ended up after redirects.
	FinalURL string `json:"finalUrl,omitzero" jsonschema:"maxLength=2048"`
	// Title is the page's title, plain text (at most 200 characters).
	Title      string    `json:"title,omitzero" jsonschema:"maxLength=800"`
	CapturedAt time.Time `json:"capturedAt"`
	DurationMs int64     `json:"durationMs" jsonschema:"minimum=0"`
}

func (r *ScreenshotResult) validate(e *errs) {
	const p = "screenshot"
	e.check(p+".outcome", r.Outcome)
	if r.Reason != "" {
		e.check(p+".reason", r.Reason)
	}
	switch r.Outcome {
	case ScreenshotCaptured:
		if r.Image == "" || r.Width <= 0 || r.Height <= 0 {
			e.addf(p+".image", "is required with width and height when captured")
		}
		if r.Reason != "" {
			e.addf(p+".reason", "must be empty when captured")
		}
	case ScreenshotFailed, ScreenshotSkipped:
		if r.Image != "" {
			e.addf(p+".image", "is only set when captured")
		}
		if r.Reason == "" {
			e.addf(p+".reason", "is required when the capture failed or was skipped")
		}
	}
	if r.Image != "" {
		e.check(p+".image", r.Image)
	}
	if r.Width > 3840 || r.Height > 2400 || r.Width < 0 || r.Height < 0 {
		e.addf(p+".width", "width must be 1–3840 and height 1–2400")
	}
	if r.Status != 0 && (r.Status < 100 || r.Status > 599) {
		e.addf(p+".status", "must be an HTTP status")
	}
	if (r.Reason == ScreenshotHTTPStatus) != (r.Status >= 400) {
		e.addf(p+".status", "is set (400 or more) exactly with reason http_status")
	}
	if r.FinalURL != "" {
		u, err := url.Parse(r.FinalURL)
		if len(r.FinalURL) > maxScreenshotURL || err != nil || (u.Scheme != "https" && u.Scheme != "http") || u.Host == "" || u.User != nil {
			e.addf(p+".finalUrl", "must be an http(s) URL without user info of at most %d bytes", maxScreenshotURL)
		}
		checkPlainText(e, p+".finalUrl", r.FinalURL, maxScreenshotURL)
	}
	if r.Title != "" {
		checkPlainText(e, p+".title", r.Title, maxScreenshotTitle)
	}
	if r.CapturedAt.IsZero() {
		e.addf(p+".capturedAt", "is required")
	}
	if r.DurationMs < 0 {
		e.addf(p+".durationMs", "must be >= 0")
	}
}
